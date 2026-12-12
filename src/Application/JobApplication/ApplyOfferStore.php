<?php
declare(strict_types=1);

namespace JobSearch\Application\JobApplication;

use JobSearch\Infrastructure\Cache\Cache;

/**
 * Стейт TG-оффера «откликнуться на Смотрим»: idle / waiting / applying + snooze.
 */
final class ApplyOfferStore
{
    public const CACHE_KEY = 'apply_offer_state';

    public const STATE_IDLE = 'idle';
    public const STATE_WAITING = 'waiting';
    public const STATE_APPLYING = 'applying';

    public function __construct(private readonly Cache $cache) {}

    /**
     * @return array{
     *   state: string,
     *   offered_at: string,
     *   offered_n: int,
     *   apply_limit: int,
     *   snooze_until: string,
     *   tg_offset: int,
     *   pending_go: bool,
     *   expect_reoffer: bool,
     *   last_message: string,
     *   last_result: string
     * }
     */
    public function read(): array
    {
        $entry = $this->cache->get(self::CACHE_KEY);
        $p = $entry !== null && is_array($entry->payload) ? $entry->payload : [];

        return [
            'state' => $this->normalizeState((string) ($p['state'] ?? self::STATE_IDLE)),
            'offered_at' => trim((string) ($p['offered_at'] ?? '')),
            'offered_n' => max(0, (int) ($p['offered_n'] ?? 0)),
            // 0 = все «Смотрим»; >0 = пачка (сумма по резюме), как ответ «10» в TG.
            'apply_limit' => max(0, (int) ($p['apply_limit'] ?? 0)),
            'snooze_until' => trim((string) ($p['snooze_until'] ?? '')),
            'tg_offset' => max(0, (int) ($p['tg_offset'] ?? 0)),
            'pending_go' => !empty($p['pending_go']),
            // После timeout/no: раз snooze кончился — либо новый оффер, либо явное «Смотрим <5».
            'expect_reoffer' => !empty($p['expect_reoffer']),
            'last_message' => trim((string) ($p['last_message'] ?? '')),
            'last_result' => trim((string) ($p['last_result'] ?? '')),
        ];
    }

    /**
     * @param array{
     *   state?: string,
     *   offered_at?: string,
     *   offered_n?: int,
     *   apply_limit?: int,
     *   snooze_until?: string,
     *   tg_offset?: int,
     *   pending_go?: bool,
     *   expect_reoffer?: bool,
     *   last_message?: string,
     *   last_result?: string
     * } $patch
     */
    public function write(array $patch): void
    {
        $cur = $this->read();
        foreach ($patch as $k => $v) {
            if (!array_key_exists($k, $cur)) {
                continue;
            }
            $cur[$k] = $v;
        }
        $cur['state'] = $this->normalizeState((string) $cur['state']);
        $cur['offered_n'] = max(0, (int) $cur['offered_n']);
        $cur['apply_limit'] = max(0, (int) $cur['apply_limit']);
        $cur['tg_offset'] = max(0, (int) $cur['tg_offset']);
        $cur['pending_go'] = !empty($cur['pending_go']);
        $cur['expect_reoffer'] = !empty($cur['expect_reoffer']);
        $this->cache->set(self::CACHE_KEY, $cur);
    }

    public function snoozeSeconds(int $seconds, bool $expectReoffer = true): void
    {
        $seconds = max(1, $seconds);
        $this->write([
            'state' => self::STATE_IDLE,
            'snooze_until' => gmdate('c', time() + $seconds),
            'offered_at' => '',
            'offered_n' => 0,
            'apply_limit' => 0,
            'pending_go' => false,
            'expect_reoffer' => $expectReoffer,
        ]);
    }

    public function isSnoozed(int $now = 0): bool
    {
        $now = $now > 0 ? $now : time();
        $until = trim($this->read()['snooze_until']);
        if ($until === '') {
            return false;
        }
        $ts = strtotime($until);

        return $ts !== false && $ts > $now;
    }

    private function normalizeState(string $state): string
    {
        $state = strtolower(trim($state));

        return in_array($state, [self::STATE_IDLE, self::STATE_WAITING, self::STATE_APPLYING], true)
            ? $state
            : self::STATE_IDLE;
    }
}
