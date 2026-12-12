<?php

declare(strict_types=1);

namespace JobSearch\Infrastructure\Job;

use JobSearch\Infrastructure\Cache\Cache;
use JobSearch\Infrastructure\Cache\CacheFactory;

/**
 * Межпроцессный busy для HH-job: flock (атомарность статуса) + PostgresCache.
 * Один Playwright-слот на всё; slot=sync|apply — только метка для UI/логов.
 *
 * Живой pid всегда держит слот (STALE не освобождает, пока процесс существует).
 * Background-spawn обязан сразу записать pid ($!), иначе после QUEUED_GRACE слот «висит» пустым.
 */
final class JobBusy
{
    public const SLOT_SYNC = 'sync';
    public const SLOT_APPLY = 'apply';
    public const STATUS_KEY = 'job_status';

    /** running без pid (очередь до nohup $!) — короткий reserve. */
    private const QUEUED_GRACE_SEC = 90;

    /** @var list<string> */
    private const PLAYWRIGHT_CLI_MARKERS = [
        'vacancies',
        'vacancies-full',
        'apply',
        'apply-consider',
        'apply-errors',
        'apply-offer',
        'chats',
        'resume-views',
        'leave-rejections',
        'leave-old',
        'refresh',
        'rehydrate-bot-wall',
        'job-set-city',
        'resume-pdf',
    ];

    public function __construct(
        private readonly Cache $cache,
        private readonly string $lockPath,
        private readonly string $projectRoot,
    ) {}

    /** Сборка из корня проекта: кеш PG + lock в data/locks. */
    public static function fromProjectRoot(string $root): self
    {
        $root = rtrim($root, '/');
        $lockDir = $root . '/data/locks';
        if (!is_dir($lockDir) && !mkdir($lockDir, 0700, true) && !is_dir($lockDir)) {
            throw new \RuntimeException('Не создать каталог locks: ' . $lockDir);
        }

        return new self(CacheFactory::fromProjectRoot($root), $lockDir . '/job_busy.lock', $root);
    }

    public function lockPath(): string
    {
        return $this->lockPath;
    }

    /** Каталог операционного кеша (job.log и legacy job.status.json). */
    public function cacheDir(): string
    {
        return $this->projectRoot . '/data/cache';
    }

    /** @deprecated путь файла; статус в PostgresCache. Нужен для job.log рядом. */
    public function statusPath(): string
    {
        return $this->cacheDir() . '/job.status.json';
    }

    public function jobLogPath(): string
    {
        return $this->cacheDir() . '/job.log';
    }

    /**
     * Живой running (pid / свежий queued / orphan Playwright CLI).
     */
    public function isBusy(): bool
    {
        return $this->withLock(function (): bool {
            return $this->isBusyUnlocked();
        });
    }

    /**
     * Атомарно: если свободно — записать running и вернуть true.
     *
     * @param array<string, mixed> $extra
     */
    public function tryMarkRunning(string $job, string $slot, array $extra = []): bool
    {
        return $this->withLock(function () use ($job, $slot, $extra): bool {
            if ($this->isBusyUnlocked()) {
                return false;
            }
            $payload = array_merge([
                'state' => 'running',
                'step' => 'queued',
                'job' => $job,
                'slot' => $slot,
                'ok' => null,
                'message' => 'Задание в очереди…',
                'pid' => null,
            ], $extra);
            $this->writeUnlocked($payload);

            return true;
        });
    }

    /**
     * TG go важнее sync: убить vacancies/chats/… и освободить Playwright-слот.
     * Чужой apply не трогаем.
     *
     * @return array{preempted: bool, job: string, pid: int, message: string}
     */
    public function preemptSyncForApply(string $reason = 'TG go — приоритет отклика'): array
    {
        return $this->withLock(function () use ($reason): array {
            if (!$this->isBusyUnlocked()) {
                return ['preempted' => false, 'job' => '', 'pid' => 0, 'message' => 'Слот свободен.'];
            }
            $cur = $this->readUnlocked();
            $job = strtolower(str_replace('_', '-', (string) ($cur['job'] ?? '')));
            $slot = strtolower(trim((string) ($cur['slot'] ?? self::SLOT_SYNC)));
            $pid = (int) ($cur['pid'] ?? 0);
            if ($slot === self::SLOT_APPLY || str_starts_with($job, 'apply')) {
                return [
                    'preempted' => false,
                    'job' => $job,
                    'pid' => $pid,
                    'message' => 'Слот занят другим apply — не вытесняю.',
                ];
            }
            // SIGTERM вне долгого wait: flock не держим на sleep — kill + idle, caller подождёт.
            if ($pid > 0 && $this->isPidAlive($pid) && function_exists('posix_kill')) {
                @posix_kill($pid, SIGTERM);
            }
            $this->writeUnlocked([
                'state' => 'idle',
                'step' => 'preempted',
                'job' => '',
                'slot' => '',
                'ok' => null,
                'pid' => null,
                'message' => trim($reason) !== '' ? trim($reason) : 'Sync вытеснен под apply.',
                'source' => 'preempt_sync',
                'preempted_job' => $job,
                'preempted_pid' => $pid > 0 ? $pid : null,
            ]);

            return [
                'preempted' => true,
                'job' => $job,
                'pid' => $pid,
                'message' => sprintf('Вытеснил sync «%s» (pid %d).', $job !== '' ? $job : '?', $pid),
            ];
        });
    }

    /**
     * После nohup: зафиксировать реальный pid ребёнка (echo $!).
     *
     * @param array<string, mixed> $extra
     */
    public function bindPid(int $pid, array $extra = []): void
    {
        if ($pid <= 0) {
            return;
        }
        $this->withLock(function () use ($pid, $extra): void {
            $cur = $this->readUnlocked();
            $payload = array_merge($cur, $extra, [
                'state' => 'running',
                'pid' => $pid,
            ]);
            $this->writeUnlocked($payload);
        });
    }

    /** @param array<string, mixed> $data */
    public function write(array $data): void
    {
        $this->withLock(function () use ($data): void {
            $this->writeUnlocked($data);
        });
    }

    /** @return array<string, mixed> */
    public function read(): array
    {
        return $this->withLock(function (): array {
            return $this->readUnlocked();
        });
    }

    public static function slotForCommand(string $commandOrKind): string
    {
        $k = strtolower(trim(str_replace('_', '-', $commandOrKind)));

        return match ($k) {
            'apply', 'apply-consider', 'apply-errors', 'apply-offer' => self::SLOT_APPLY,
            default => self::SLOT_SYNC,
        };
    }

    /**
     * Команды schedule, которые уходят в nohup (долгий Playwright).
     */
    public static function scheduleSpawnsInBackground(string $command): bool
    {
        return in_array($command, [
            'chats',
            'vacancies',
            'vacancies-full',
            'resume-views',
            'leave-rejections',
            'leave-old',
            'refresh',
        ], true);
    }

    /**
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    private function withLock(callable $fn): mixed
    {
        $dir = dirname($this->lockPath);
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException('Не создать каталог job lock: ' . $dir);
        }
        $fh = fopen($this->lockPath, 'c+');
        if ($fh === false) {
            throw new \RuntimeException('Не открыть job lock: ' . $this->lockPath);
        }
        if (!flock($fh, LOCK_EX)) {
            fclose($fh);
            throw new \RuntimeException('Не взять job lock: ' . $this->lockPath);
        }
        try {
            return $fn();
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    private function isBusyUnlocked(): bool
    {
        $self = getmypid() ?: 0;
        $data = $this->readUnlocked();
        $state = strtolower(trim((string) ($data['state'] ?? '')));
        $updated = (int) ($data['updated_at'] ?? 0);
        $pid = (int) ($data['pid'] ?? 0);
        $age = $updated > 0 ? time() - $updated : PHP_INT_MAX;

        if ($state === 'running') {
            if ($pid > 0) {
                if ($pid === $self) {
                    // Свой же процесс — не блокируем (heartbeat/write изнутри job).
                    return false;
                }
                if ($this->isPidAlive($pid)) {
                    return true;
                }
                // Pid мёртв — слот свободен, даже если state ещё running.
                return false;
            }

            // Нет pid: короткий reserve на старт nohup.
            if ($age < self::QUEUED_GRACE_SEC) {
                return true;
            }
            // running без pid и grace истёк — подхватим живой CLI, если он есть.
            $orphan = $this->findLivePlaywrightJobPid($self);
            if ($orphan !== null) {
                $this->writeUnlocked([
                    'state' => 'running',
                    'step' => (string) ($data['step'] ?? 'orphan'),
                    'job' => (string) ($data['job'] ?? 'unknown'),
                    'slot' => (string) ($data['slot'] ?? self::SLOT_SYNC),
                    'ok' => null,
                    'message' => 'Обнаружен живой HH Playwright-процесс (pid '
                        . $orphan . '); слот занят.',
                    'pid' => $orphan,
                    'source' => (string) ($data['source'] ?? 'orphan_scan'),
                ]);

                return true;
            }

            return false;
        }

        // idle/done: не сканируем orphan — иначе vacancies после отпускания слота
        // (owner reconcile без Playwright) снова займёт busy и заблокирует apply.
        return false;
    }

    private function isPidAlive(int $pid): bool
    {
        if ($pid <= 0) {
            return false;
        }
        if (function_exists('posix_kill')) {
            return @posix_kill($pid, 0);
        }

        return is_dir('/proc/' . $pid);
    }

    /**
     * Живой `php …/bin/hh.php <playwright-команда>` кроме self.
     * Страховка, если статус сбросили, а процесс остался.
     */
    private function findLivePlaywrightJobPid(int $exceptPid): ?int
    {
        $rootNeedle = $this->projectRoot . '/bin/hh.php';
        $dh = @opendir('/proc');
        if ($dh === false) {
            return null;
        }
        while (($entry = readdir($dh)) !== false) {
            if (!ctype_digit($entry)) {
                continue;
            }
            $pid = (int) $entry;
            if ($pid <= 1 || $pid === $exceptPid) {
                continue;
            }
            $cmdline = @file_get_contents('/proc/' . $pid . '/cmdline');
            if ($cmdline === false || $cmdline === '') {
                continue;
            }
            $line = str_replace("\0", ' ', $cmdline);
            if (!str_contains($line, $rootNeedle) && !str_contains($line, 'bin/hh.php')) {
                continue;
            }
            if (!$this->cmdlineLooksLikePlaywrightJob($line)) {
                continue;
            }
            // schedule-демон — не Playwright-job.
            if (preg_match('/\bhh\.php\s+schedule(?:-once|-status|-stop)?\b/', $line)) {
                continue;
            }
            closedir($dh);

            return $pid;
        }
        closedir($dh);

        return null;
    }

    private function cmdlineLooksLikePlaywrightJob(string $cmdline): bool
    {
        foreach (self::PLAYWRIGHT_CLI_MARKERS as $marker) {
            if (preg_match('/\bhh\.php\s+' . preg_quote($marker, '/') . '\b/', $cmdline)) {
                return true;
            }
            // UI kind с подчёркиванием: apply_consider → всё равно CLI apply-consider.
            $alt = str_replace('-', '_', $marker);
            if ($alt !== $marker && preg_match('/\bhh\.php\s+' . preg_quote($alt, '/') . '\b/', $cmdline)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, mixed> */
    private function readUnlocked(): array
    {
        try {
            $entry = $this->cache->get(self::STATUS_KEY);
        } catch (\Throwable) {
            $entry = null;
        }
        if ($entry === null || !is_array($entry->payload)) {
            return [
                'state' => 'idle',
                'ok' => null,
                'message' => 'Нет активного задания.',
            ];
        }
        $data = $entry->payload;

        return $data !== [] ? $data : [
            'state' => 'idle',
            'ok' => null,
            'message' => 'Нет активного задания.',
        ];
    }

    /** @param array<string, mixed> $data */
    private function writeUnlocked(array $data): void
    {
        $data['updated_at'] = time();
        // Не затираем живой pid нулём из частичных апдейтов.
        if (!array_key_exists('pid', $data) || $data['pid'] === null || $data['pid'] === '') {
            $cur = $this->readUnlocked();
            $curPid = (int) ($cur['pid'] ?? 0);
            if ($curPid > 0 && $this->isPidAlive($curPid)
                && strtolower((string) ($data['state'] ?? $cur['state'] ?? '')) === 'running'
            ) {
                $data['pid'] = $curPid;
            }
        }
        try {
            $this->cache->set(self::STATUS_KEY, $data);
        } catch (\Throwable $e) {
            fwrite(STDERR, 'JobBusy write fail: ' . $e->getMessage() . "\n");
        }
        // Legacy-файл для глаз/скриптов (не источник правды).
        $legacy = $this->statusPath();
        $dir = dirname($legacy);
        if (is_dir($dir) || (@mkdir($dir, 0700, true) && is_dir($dir))) {
            @file_put_contents($legacy, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n");
        }
    }
}
