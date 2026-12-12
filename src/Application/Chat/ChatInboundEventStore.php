<?php
declare(strict_types=1);

namespace JobSearch\Application\Chat;

use JobSearch\Domain\Chat\ChatInboundEvent;
use JobSearch\Infrastructure\Cache\Cache;

/**
 * Append-only store: Cache + JSONL. При пустом Cache — гидратация из classified JSONL + TG journal.
 */
final class ChatInboundEventStore
{
    public const CACHE_KEY = 'chat_inbound_events';

    /** @var list<string> */
    private array $jsonlErrors = [];

    public function __construct(
        private readonly Cache $cache,
        private readonly ?string $jsonlPath = null,
        private readonly ?string $rawJsonlPath = null,
        private readonly ?string $journalJsonlPath = null,
        private readonly ?string $tgJsonlPath = null,
    ) {}

    /** @return list<string> */
    public function consumeJsonlErrors(): array
    {
        $err = $this->jsonlErrors;
        $this->jsonlErrors = [];

        return $err;
    }

    /**
     * Если Cache пуст — восстановить из classified JSONL (дедуп по event_id),
     * наложить TG journal, подавить неопределённый pending (без массовой пересылки).
     */
    public function ensureHydratedFromJsonl(): void
    {
        if ($this->all() !== []) {
            return;
        }
        if ($this->jsonlPath === null || !is_readable($this->jsonlPath)) {
            return;
        }
        $byId = [];
        $fh = fopen($this->jsonlPath, 'rb');
        if ($fh === false) {
            $this->jsonlErrors[] = 'hydrate: cannot open ' . $this->jsonlPath;

            return;
        }
        try {
            while (($line = fgets($fh)) !== false) {
                $line = trim($line);
                if ($line === '') {
                    continue;
                }
                $row = json_decode($line, true);
                if (!is_array($row)) {
                    continue;
                }
                $event = ChatInboundEvent::fromArray($row);
                if ($event->eventId === '') {
                    continue;
                }
                $byId[$event->eventId] = $event;
            }
        } finally {
            fclose($fh);
        }
        if ($byId === []) {
            return;
        }
        $byId = $this->applyTgJournal($byId);
        $byId = $this->suppressIndeterminatePending($byId);
        $this->persist(array_values($byId));
    }

    /** @return list<ChatInboundEvent> */
    public function all(): array
    {
        $entry = $this->cache->get(self::CACHE_KEY);
        $payload = $entry?->payload;
        if (!is_array($payload)) {
            return [];
        }
        $items = is_array($payload['items'] ?? null) ? $payload['items'] : [];
        $out = [];
        foreach ($items as $row) {
            if (!is_array($row)) {
                continue;
            }
            $event = ChatInboundEvent::fromArray($row);
            if ($event->eventId === '') {
                continue;
            }
            $out[] = $event;
        }

        return $out;
    }

    /**
     * @param list<ChatInboundEvent> $events
     *
     * @return list<ChatInboundEvent>
     */
    public function appendNew(array $events): array
    {
        $this->ensureHydratedFromJsonl();
        $byId = [];
        foreach ($this->all() as $existing) {
            $byId[$existing->eventId] = $existing;
        }

        $added = [];
        foreach ($events as $event) {
            if (!$event instanceof ChatInboundEvent || $event->eventId === '') {
                continue;
            }
            if (isset($byId[$event->eventId])) {
                continue;
            }
            $byId[$event->eventId] = $event;
            $added[] = $event;
            $this->appendJsonl($this->jsonlPath, $event->toArray());
            // Legacy event snapshot в raw (kind) — рядом с primary kind=message; текст события уже в events JSONL.
            $this->appendJsonl($this->rawJsonlPath, [
                'kind' => 'event_snapshot',
                'event_id' => $event->eventId,
                'message_key' => ChatInboundPrimaryStore::messageKey($event->chatId, $event->messageId),
                'detected_at' => $event->detectedAt,
                'source' => $event->source,
                'raw' => $event->raw,
            ]);
            $this->appendJsonl($this->journalJsonlPath, $event->toJournalRow());
        }

        if ($added === []) {
            return [];
        }

        $this->persist(array_values($byId));

        return $added;
    }

    public function markTelegram(
        string $eventId,
        string $status,
        string $error = '',
        string $telegramMessageId = '',
    ): void {
        $byId = [];
        $found = false;
        $attemptedAt = gmdate('c');
        $sentAt = '';
        foreach ($this->all() as $existing) {
            if ($existing->eventId === $eventId) {
                $sentAt = $status === ChatInboundEvent::TG_SENT ? $attemptedAt : '';
                $updated = $existing->withTgStatus($status, $error, $sentAt);
                if ($telegramMessageId !== '') {
                    $updated = $updated->withMeta(['telegram_message_id' => $telegramMessageId]);
                }
                $byId[$eventId] = $updated;
                $found = true;
            } else {
                $byId[$existing->eventId] = $existing;
            }
        }
        if (!$found) {
            return;
        }
        $this->persist(array_values($byId));
        $notificationId = hash('sha256', $eventId . '|' . $attemptedAt . '|' . $status);
        $this->appendJsonl($this->tgJsonlPath, [
            'notification_id' => $notificationId,
            'event_id' => $eventId,
            'status' => $status,
            'attempted_at' => $attemptedAt,
            'sent_at' => $sentAt !== '' ? $sentAt : null,
            'telegram_message_id' => $telegramMessageId !== '' ? $telegramMessageId : null,
            'error' => $error !== '' ? $error : null,
        ]);
    }

    /** @return list<ChatInboundEvent> */
    public function pendingTelegram(): array
    {
        $out = [];
        foreach ($this->all() as $event) {
            if ($event->tgStatus === ChatInboundEvent::TG_PENDING
                || $event->tgStatus === ChatInboundEvent::TG_FAILED) {
                $out[] = $event;
            }
        }

        return $out;
    }

    /** @param list<ChatInboundEvent> $events */
    private function persist(array $events): void
    {
        usort($events, static function (ChatInboundEvent $a, ChatInboundEvent $b): int {
            return strcmp($a->messageAt, $b->messageAt);
        });
        $items = [];
        foreach ($events as $event) {
            $items[] = $event->toArray();
        }
        $this->cache->set(self::CACHE_KEY, [
            'updated_at' => gmdate('c'),
            'count' => count($items),
            'items' => $items,
        ]);
    }

    /**
     * @param array<string, ChatInboundEvent> $byId
     *
     * @return array<string, ChatInboundEvent>
     */
    private function applyTgJournal(array $byId): array
    {
        if ($this->tgJsonlPath === null || !is_readable($this->tgJsonlPath)) {
            return $byId;
        }
        $fh = fopen($this->tgJsonlPath, 'rb');
        if ($fh === false) {
            return $byId;
        }
        /** @var array<string, array<string, mixed>> $latest */
        $latest = [];
        try {
            while (($line = fgets($fh)) !== false) {
                $row = json_decode(trim($line), true);
                if (!is_array($row)) {
                    continue;
                }
                $eid = trim((string) ($row['event_id'] ?? ''));
                if ($eid === '' || !isset($byId[$eid])) {
                    continue;
                }
                $latest[$eid] = $row;
            }
        } finally {
            fclose($fh);
        }
        foreach ($latest as $eid => $row) {
            $status = trim((string) ($row['status'] ?? ''));
            if ($status === '') {
                continue;
            }
            $error = trim((string) ($row['error'] ?? ''));
            $sentAt = trim((string) ($row['sent_at'] ?? ''));
            $tgMsg = trim((string) ($row['telegram_message_id'] ?? ''));
            $updated = $byId[$eid]->withTgStatus($status, $error, $sentAt);
            if ($tgMsg !== '') {
                $updated = $updated->withMeta(['telegram_message_id' => $tgMsg]);
            }
            $byId[$eid] = $updated;
        }

        return $byId;
    }

    /**
     * После hydrate: pending без подтверждённой доставки в journal → skipped (не слать историю).
     *
     * @param array<string, ChatInboundEvent> $byId
     *
     * @return array<string, ChatInboundEvent>
     */
    private function suppressIndeterminatePending(array $byId): array
    {
        foreach ($byId as $eid => $event) {
            if ($event->tgStatus !== ChatInboundEvent::TG_PENDING) {
                continue;
            }
            $byId[$eid] = $event->withTgStatus(
                ChatInboundEvent::TG_SKIPPED,
                'hydrate: indeterminate delivery, no automatic resend',
            );
        }

        return $byId;
    }

    /** @param array<string, mixed> $row */
    private function appendJsonl(?string $path, array $row): void
    {
        if ($path === null || $path === '') {
            return;
        }
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            $msg = 'jsonl mkdir failed: ' . $dir;
            $this->jsonlErrors[] = $msg;
            error_log('[chat_inbound] ' . $msg);

            return;
        }
        $line = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($line === false) {
            $msg = 'jsonl encode failed: ' . $path;
            $this->jsonlErrors[] = $msg;
            error_log('[chat_inbound] ' . $msg);

            return;
        }
        $ok = @file_put_contents($path, $line . "\n", FILE_APPEND | LOCK_EX);
        if ($ok === false) {
            $msg = 'jsonl write failed: ' . $path;
            $this->jsonlErrors[] = $msg;
            error_log('[chat_inbound] ' . $msg);
        }
    }
}
