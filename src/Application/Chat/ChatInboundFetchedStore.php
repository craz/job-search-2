<?php
declare(strict_types=1);

namespace JobSearch\Application\Chat;

use JobSearch\Domain\Chat\ChatSummary;
use JobSearch\Infrastructure\Cache\Cache;

/**
 * Отпечаток карточки после успешного chat_data — чтобы не крутить статичный DISCARD/INTERVIEW вечно.
 */
final class ChatInboundFetchedStore
{
    public const CACHE_KEY = 'chat_inbound_fetched_fp';

    public function __construct(private readonly ?Cache $cache = null) {}

    public function fingerprint(ChatSummary $chat): string
    {
        return hash('sha256', implode("\0", [
            $chat->chatId,
            $chat->lastMessageAt,
            strtoupper($chat->applicantState),
            $chat->lastMessagePreview,
            (string) $chat->unreadCount,
        ]));
    }

    /** Карточка уже успешно снимали при том же fingerprint. */
    public function alreadyFetched(ChatSummary $chat): bool
    {
        $map = $this->all();
        $id = $chat->chatId;
        if ($id === '' || !isset($map[$id])) {
            return false;
        }

        return ($map[$id]['fp'] ?? '') === $this->fingerprint($chat);
    }

    public function remember(ChatSummary $chat): void
    {
        if ($this->cache === null || $chat->chatId === '') {
            return;
        }
        $map = $this->all();
        $map[$chat->chatId] = [
            'fp' => $this->fingerprint($chat),
            'at' => gmdate('c'),
        ];
        // Не раздувать бесконечно: оставить последние ~2000.
        if (count($map) > 2000) {
            uasort($map, static fn (array $a, array $b): int => strcmp((string) ($a['at'] ?? ''), (string) ($b['at'] ?? '')));
            $map = array_slice($map, -2000, null, true);
        }
        $this->cache->set(self::CACHE_KEY, [
            'updated_at' => gmdate('c'),
            'items' => $map,
        ]);
    }

    /**
     * @return array<string, array{fp: string, at: string}>
     */
    private function all(): array
    {
        if ($this->cache === null) {
            return [];
        }
        $entry = $this->cache->get(self::CACHE_KEY);
        $payload = $entry?->payload;
        if (!is_array($payload) || !is_array($payload['items'] ?? null)) {
            return [];
        }
        $out = [];
        foreach ($payload['items'] as $id => $val) {
            if (!is_array($val)) {
                continue;
            }
            $fp = trim((string) ($val['fp'] ?? ''));
            if ($fp === '') {
                continue;
            }
            $out[(string) $id] = [
                'fp' => $fp,
                'at' => trim((string) ($val['at'] ?? '')),
            ];
        }

        return $out;
    }
}
