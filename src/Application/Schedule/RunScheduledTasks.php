<?php
declare(strict_types=1);

namespace JobSearch\Application\Schedule;

use JobSearch\Infrastructure\Cache\CacheFactory;
use JobSearch\Infrastructure\Job\JobBusy;

/**
 * Один тик планировщика: due-задачи через `php bin/hh.php <command>`.
 * Долгие sync — nohup + JobBusy; apply-offer (TG) бежит даже при занятом sync.
 * При pending_go sync не стартуем — сначала дожимаем отклики.
 */
final class RunScheduledTasks
{
    /** Команды, которые можно гонять из schedule (белый список). */
    private const ALLOWED = [
        'chats',
        'vacancies',
        'vacancies-full',
        'resume-views',
        'leave-rejections',
        'leave-old',
        'refresh',
        'apply-offer',
    ];

    public function __construct(
        private readonly string $root,
        private readonly ScheduleConfig $config,
        private readonly ScheduleStore $store,
        private readonly JobBusy $busy,
        private readonly string $phpBinary = PHP_BINARY,
    ) {}

    /**
     * @return list<array{id: string, ran: bool, skipped: string, ok: bool|null, message: string}>
     */
    public function tick(bool $forceAll = false): array
    {
        $now = time();
        $state = $this->store->read();
        $browserBusy = $this->busy->isBusy();
        $pendingGo = $this->hasPendingApplyGo();
        $results = [];

        foreach ($this->config->tasks() as $task) {
            if (!$task['enabled']) {
                $results[] = [
                    'id' => $task['id'],
                    'ran' => false,
                    'skipped' => 'disabled',
                    'ok' => null,
                    'message' => '',
                ];
                continue;
            }
            $prev = $state['tasks'][$task['id']] ?? null;
            $lastAt = is_array($prev) ? (strtotime((string) ($prev['last_run_at'] ?? '')) ?: 0) : 0;
            $due = $forceAll || $lastAt === 0 || ($now - $lastAt) >= $task['every_seconds'];
            if (!$due) {
                $results[] = [
                    'id' => $task['id'],
                    'ran' => false,
                    'skipped' => 'not_due',
                    'ok' => null,
                    'message' => '',
                ];
                continue;
            }
            if (!in_array($task['command'], self::ALLOWED, true)) {
                $results[] = [
                    'id' => $task['id'],
                    'ran' => false,
                    'skipped' => 'forbidden',
                    'ok' => false,
                    'message' => 'Команда не в белом списке: ' . $task['command'],
                ];
                continue;
            }

            // apply-offer: TG до go — можно при занятом sync; Playwright-команды — нет.
            $background = JobBusy::scheduleSpawnsInBackground($task['command']);
            if ($pendingGo && $background) {
                $results[] = [
                    'id' => $task['id'],
                    'ran' => false,
                    'skipped' => 'pending_go',
                    'ok' => null,
                    'message' => 'Ждём слот под TG go — sync отложен.',
                ];
                continue;
            }
            if ($browserBusy && $background) {
                $results[] = [
                    'id' => $task['id'],
                    'ran' => false,
                    'skipped' => 'job_busy',
                    'ok' => null,
                    'message' => 'HH-job занят — пропуск.',
                ];
                continue;
            }

            $run = $background
                ? $this->runBackground($task['command'])
                : $this->runForeground($task['command']);
            if (!empty($run['skipped'])) {
                $results[] = [
                    'id' => $task['id'],
                    'ran' => false,
                    'skipped' => (string) $run['skipped'],
                    'ok' => null,
                    'message' => (string) ($run['message'] ?? ''),
                ];
                continue;
            }

            $this->store->recordTask($task['id'], (bool) $run['ok'], (string) $run['message']);
            $results[] = [
                'id' => $task['id'],
                'ran' => true,
                'skipped' => '',
                'ok' => $run['ok'],
                'message' => $run['message'],
            ];
            // Одна задача за тик — не гоняем Playwright пачкой.
            break;
        }

        return $results;
    }

    /**
     * Короткий sync exec (apply-offer).
     *
     * @return array{ok: bool, message: string, skipped?: string}
     */
    private function runForeground(string $command): array
    {
        $php = $this->phpBinary !== '' ? $this->phpBinary : 'php';
        $cmd = escapeshellarg($php) . ' ' . escapeshellarg($this->root . '/bin/hh.php')
            . ' ' . escapeshellarg($command);
        $output = [];
        $code = 0;
        exec($cmd . ' 2>&1', $output, $code);
        $text = trim(implode("\n", $output));
        $message = $text;
        $decoded = json_decode($text, true);
        if (is_array($decoded)) {
            $message = trim((string) ($decoded['message'] ?? $text));
        }
        if ($message === '') {
            $message = $code === 0 ? 'ok' : 'exit ' . $code;
        }

        return ['ok' => $code === 0, 'message' => $message];
    }

    /**
     * Долгий Playwright: flock mark running → nohup (демон не ждёт конец).
     *
     * @return array{ok: bool, message: string, skipped?: string}
     */
    private function runBackground(string $command): array
    {
        $slot = JobBusy::slotForCommand($command);
        $job = str_replace('-', '_', $command);
        if (!$this->busy->tryMarkRunning($job, $slot, [
            'message' => 'Schedule: ' . $command . '…',
            'source' => 'schedule',
        ])) {
            return [
                'ok' => false,
                'skipped' => 'job_busy',
                'message' => 'HH-job занят — пропуск.',
            ];
        }

        $php = $this->phpBinary !== '' ? $this->phpBinary : 'php';
        $logFile = $this->busy->jobLogPath();
        $cmd = escapeshellarg($php) . ' ' . escapeshellarg($this->root . '/bin/hh.php')
            . ' ' . escapeshellarg($command);
        // echo $! — сразу реальный pid, иначе QUEUED_GRACE истекает и пускается второй Playwright.
        $full = 'nohup ' . $cmd . ' >> ' . escapeshellarg($logFile) . ' 2>&1 & echo $!';
        $out = [];
        exec($full, $out);
        $pid = (int) trim((string) ($out[0] ?? ''));
        if ($pid > 0) {
            $this->busy->bindPid($pid, [
                'job' => $job,
                'slot' => $slot,
                'message' => 'Schedule: ' . $command . ' (pid ' . $pid . ')…',
                'source' => 'schedule',
            ]);
        }

        return ['ok' => true, 'message' => 'Запущено в фоне: ' . $command];
    }

    /** TG go уже принят — не занимать Playwright sync'ом. */
    private function hasPendingApplyGo(): bool
    {
        try {
            $entry = CacheFactory::fromProjectRoot($this->root)->get('apply_offer_state');
        } catch (\Throwable) {
            return false;
        }
        if ($entry === null || !is_array($entry->payload)) {
            return false;
        }

        return !empty($entry->payload['pending_go']);
    }
}
