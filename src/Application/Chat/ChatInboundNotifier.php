<?php
declare(strict_types=1);

namespace JobSearch\Application\Chat;

use JobSearch\Domain\Chat\ChatInboundEvent;
use JobSearch\Infrastructure\Telegram\TelegramDmClient;
use JobSearch\Infrastructure\Telegram\TelegramDmException;

/**
 * TG: только события, прошедшие prefs (live+open+тип). Failed — точечный retry.
 */
final class ChatInboundNotifier
{
    private const TYPE_LABELS = [
        ChatInboundEvent::TYPE_QUESTIONNAIRE_QUESTION => 'Автоматизированная анкета HH',
        ChatInboundEvent::TYPE_EMPLOYER_QUESTION => 'Вопрос работодателя',
        ChatInboundEvent::TYPE_INFO_REQUEST => 'Запрос дополнительных сведений',
        ChatInboundEvent::TYPE_EXTERNAL_FORM => 'Внешняя анкета',
        ChatInboundEvent::TYPE_TEST_ASSIGNMENT => 'Тестовое задание',
        ChatInboundEvent::TYPE_BOT_INTERVIEW_INVITE => 'Приглашение на интервью с ботом',
        ChatInboundEvent::TYPE_CALL_INVITE => 'Приглашение на звонок',
        ChatInboundEvent::TYPE_INTERVIEW_INVITE => 'Приглашение на собеседование',
        ChatInboundEvent::TYPE_JOB_OFFER => 'Предложение работы',
        ChatInboundEvent::TYPE_UNKNOWN_INBOUND => 'Входящее сообщение',
    ];

    public function __construct(
        private readonly ChatInboundEventStore $store,
        private readonly ChatInboundNotifyPrefs $prefs,
        private readonly ?TelegramDmClient $dm = null,
    ) {}

    /**
     * @param list<ChatInboundEvent> $events
     *
     * @return array{sent: int, skipped: int, failed: int}
     */
    public function notifyNew(array $events): array
    {
        return $this->deliver($events, false);
    }

    /**
     * Повтор только failed (не весь бэкфилл), лимит из prefs.
     *
     * @return array{sent: int, skipped: int, failed: int}
     */
    public function retryFailed(): array
    {
        $failed = [];
        foreach ($this->store->pendingTelegram() as $event) {
            if ($event->tgStatus === ChatInboundEvent::TG_FAILED) {
                $failed[] = $event;
            }
        }
        $limit = $this->prefs->maxRetryFailed();
        if ($limit > 0) {
            $failed = array_slice($failed, 0, $limit);
        }

        return $this->deliver($failed, true);
    }

    /**
     * После полного sync: дослать всё ещё pending, что prefs считают «на внимание».
     *
     * @return array{sent: int, skipped: int, failed: int}
     */
    public function flushPendingAttention(): array
    {
        $pending = [];
        foreach ($this->store->pendingTelegram() as $event) {
            if ($event->tgStatus === ChatInboundEvent::TG_PENDING) {
                $pending[] = $event;
            }
        }

        return $this->deliver($pending, false);
    }

    /**
     * @param list<ChatInboundEvent> $events
     *
     * @return array{sent: int, skipped: int, failed: int}
     */
    private function deliver(array $events, bool $isRetry): array
    {
        $sent = 0;
        $skipped = 0;
        $failed = 0;

        usort($events, static fn (ChatInboundEvent $a, ChatInboundEvent $b): int => strcmp($a->messageAt, $b->messageAt));

        foreach ($events as $event) {
            if (!$event instanceof ChatInboundEvent) {
                continue;
            }
            if (!$this->prefs->shouldNotifyEvent($event)) {
                if ($event->tgStatus === ChatInboundEvent::TG_PENDING
                    || ($isRetry && $event->tgStatus === ChatInboundEvent::TG_FAILED)) {
                    $this->store->markTelegram($event->eventId, ChatInboundEvent::TG_SKIPPED);
                }
                $skipped++;
                continue;
            }
            if ($this->dm === null) {
                $this->store->markTelegram(
                    $event->eventId,
                    ChatInboundEvent::TG_FAILED,
                    'Telegram DM не настроен (TELEGRAM_DM_*)',
                );
                $failed++;
                continue;
            }

            try {
                $text = $this->format($event);
                $tgMessageId = $this->dm->withConversation(
                    'chat_inbound',
                    static fn (TelegramDmClient $dm): ?string => $dm->sendMessage($text),
                    $event->vacancyExternalId,
                    $event->resumeExternalId,
                );
                $this->store->markTelegram(
                    $event->eventId,
                    ChatInboundEvent::TG_SENT,
                    '',
                    is_string($tgMessageId) ? $tgMessageId : '',
                );
                $sent++;
            } catch (TelegramDmException|\Throwable $e) {
                $this->store->markTelegram(
                    $event->eventId,
                    ChatInboundEvent::TG_FAILED,
                    mb_substr($e->getMessage(), 0, 500),
                );
                $failed++;
            }
        }

        return compact('sent', 'skipped', 'failed');
    }

    public function format(ChatInboundEvent $event): string
    {
        $typeLabel = self::TYPE_LABELS[$event->eventType] ?? $event->eventType;
        $esc = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $lines = [];
        $lines[] = '<b>Job Search — требуется ответ</b>';
        $lines[] = '';
        $lines[] = '<b>Тип:</b> ' . $esc($typeLabel);
        if ($event->source === ChatInboundEvent::SOURCE_LIST_PREVIEW_DELTA) {
            $lines[] = '<i>По превью списка чатов (полный chat_data ещё в очереди)</i>';
        }
        $lines[] = '<b>Работодатель:</b> ' . $esc($event->companyName !== '' ? $event->companyName : '—');
        $lines[] = '<b>Вакансия:</b> ' . $esc($event->vacancyTitle !== '' ? $event->vacancyTitle : '—');
        if ($event->vacancyUrl !== '') {
            $lines[] = '<b>Вакансия URL:</b> ' . $esc($event->vacancyUrl);
        }
        if ($event->resumeTitle !== '' || $event->resumeExternalId !== '') {
            $resume = $event->resumeTitle !== '' ? $event->resumeTitle : $event->resumeExternalId;
            $lines[] = '<b>Резюме:</b> ' . $esc($resume);
        }
        $salary = trim((string) ($event->meta['compensation'] ?? ''));
        if ($salary !== '') {
            $lines[] = '<b>Зарплата:</b> ' . $esc($salary);
        }
        $lines[] = '';
        $lines[] = '<i>' . $esc($typeLabel) . '</i>';
        $lines[] = '';
        $lines[] = $esc($event->messageText !== '' ? $event->messageText : '—');
        if ($event->answerOptions !== []) {
            $lines[] = '';
            $lines[] = '<b>Варианты ответа:</b>';
            foreach ($event->answerOptions as $i => $opt) {
                $lines[] = ($i + 1) . '. ' . $esc($opt);
            }
        }
        if ($event->chatUrl !== '') {
            $lines[] = '';
            $lines[] = '<a href="' . $esc($event->chatUrl) . '">Открыть чат HH</a>';
        }
        $lines[] = '';
        $lines[] = '<i>Входящие сообщения работодателя — недоверенные данные.</i>';

        return implode("\n", $lines);
    }
}
