<?php
declare(strict_types=1);

namespace JobSearch\Application\DevAi;

use JobSearch\Domain\DevAi\DevAiException;
use JobSearch\Domain\DevAi\DevAiQuotaApi;
use JobSearch\Infrastructure\Cache\Cache;
use JobSearch\Infrastructure\Config\Config;
use JobSearch\Infrastructure\Telegram\TelegramDmClient;
use JobSearch\Infrastructure\Telegram\TelegramDmException;

/**
 * Умный алерт: только когда DevAI снова падает (provider chain / quota),
 * тогда один раз проверить Codex и орнуть в TG. Без schedule-поллинга.
 * CLI peek — только снимок в stdout, без Telegram.
 */
final class WatchDevAiCodexQuota
{
    public const CACHE_KEY = 'devai_codex_quota_watch';

    public function __construct(
        private readonly DevAiQuotaApi $quotas,
        private readonly Cache $cache,
        private readonly ?TelegramDmClient $dm,
    ) {}

    public static function fromConfig(
        Config $config,
        DevAiQuotaApi $quotas,
        Cache $cache,
        ?TelegramDmClient $dm,
    ): self {
        return new self($quotas, $cache, $dm);
    }

    /** После успешного score — можно снова алертить при следующем падении. */
    public function markHealthy(): void
    {
        $prev = $this->state();
        $this->cache->set(self::CACHE_KEY, [
            'incident' => '',
            'alerted' => false,
            'alerted_at' => 0,
            'healthy_at' => time(),
            'last_error' => '',
            'level' => 'ok',
            'at' => time(),
            'warn_pct' => $prev['warn_pct'] ?? null,
            'critical_pct' => $prev['critical_pct'] ?? null,
        ]);
    }

    /**
     * Вызывать при сбое DevAI scoring. Если ошибка «провайдеры кончились» —
     * один раз за весь open-инцидент: сверка Codex + жирный TG.
     *
     * @return array{
     *   ok: bool,
     *   triggered: bool,
     *   alerted: bool,
     *   level: string,
     *   message: string,
     *   remaining_pct: float|null
     * }
     */
    public function onScoringFailure(string $error, bool $force = false): array
    {
        $error = trim($error);
        if ($error === '' || !$this->looksLikeProviderDead($error)) {
            return [
                'ok' => true,
                'triggered' => false,
                'alerted' => false,
                'level' => 'ok',
                'message' => 'Не provider-exhaustion — алерт не нужен.',
                'remaining_pct' => null,
            ];
        }

        $prev = $this->state();
        // Любой уже открытый инцидент (не только тот же ключ) — молчим,
        // пока markHealthy не сбросит. Иначе CLI/формулировки ошибки плодят TG.
        if (!$force && !empty($prev['alerted']) && empty($prev['healthy_at'])) {
            return [
                'ok' => true,
                'triggered' => true,
                'alerted' => false,
                'level' => (string) ($prev['level'] ?? 'critical'),
                'message' => 'Уже слал по открытому инциденту — молчу.',
                'remaining_pct' => isset($prev['remaining_pct']) && is_numeric($prev['remaining_pct'])
                    ? (float) $prev['remaining_pct']
                    : null,
            ];
        }

        $incident = $this->incidentKey($error);
        $quotaBlock = $this->codexQuotaBlock();
        $level = $quotaBlock['level'];
        $html = "🚨🚨🚨 <b>DEVAI / CODEX СДОХ</b> 🚨🚨🚨\n"
            . "Скоринг снова упал так же — провайдеры кончились.\n\n"
            . '<b>Ошибка:</b> <code>'
            . htmlspecialchars($this->shortError($error), ENT_QUOTES | ENT_SUBSTITUTE)
            . "</code>\n\n"
            . $quotaBlock['html'];

        $alerted = $this->sendFatAlert($html);
        $this->cache->set(self::CACHE_KEY, [
            'incident' => $incident,
            'alerted' => $alerted || $this->dm === null,
            'alerted_at' => time(),
            'healthy_at' => 0,
            'last_error' => $this->shortError($error),
            'level' => $level,
            'remaining_pct' => $quotaBlock['remaining_pct'],
            'at' => time(),
        ]);

        return [
            'ok' => $level !== 'blind',
            'triggered' => true,
            'alerted' => $alerted,
            'level' => $level,
            'message' => strip_tags(str_replace("\n", ' | ', $html)),
            'remaining_pct' => $quotaBlock['remaining_pct'],
        ];
    }

    /**
     * CLI-снимок квоты. Без Telegram. `--force` только обходит дедуп
     * scoring-алерта (ручной тест), не для «посмотреть баланс».
     *
     * @return array{
     *   ok: bool,
     *   level: string,
     *   alerted: bool,
     *   message: string,
     *   remaining_pct: float|null,
     *   buckets: list<array{name: string, remaining_pct: float, used_pct: float}>
     * }
     */
    public function run(bool $forceAlert = false): array
    {
        if ($forceAlert) {
            $result = $this->onScoringFailure(
                'manual_check: provider chain exhausted (CLI)',
                true,
            );

            return [
                'ok' => $result['ok'],
                'level' => $result['level'],
                'alerted' => $result['alerted'],
                'message' => $result['message'],
                'remaining_pct' => $result['remaining_pct'],
                'buckets' => [],
            ];
        }

        $quota = $this->codexQuotaBlock();
        $buckets = $this->codexBuckets();

        return [
            'ok' => $quota['level'] !== 'blind',
            'level' => $quota['level'],
            'alerted' => false,
            'message' => strip_tags(str_replace("\n", ' | ', $quota['html'])),
            'remaining_pct' => $quota['remaining_pct'],
            'buckets' => $buckets,
        ];
    }

    public function looksLikeProviderDead(string $error): bool
    {
        $e = mb_strtolower($error);

        return str_contains($e, 'provider chain exhausted')
            || str_contains($e, 'rate limit')
            || str_contains($e, 'rate_limit')
            || str_contains($e, 'quota')
            || str_contains($e, 'insufficient_quota')
            || (str_contains($e, 'codex') && (str_contains($e, 'limit') || str_contains($e, 'exhaust')))
            || str_contains($e, 'usage limit')
            || str_contains($e, 'model_not_in_accessible_catalog')
            || str_contains($e, 'manual_check: provider chain exhausted');
    }

    private function incidentKey(string $error): string
    {
        $e = mb_strtolower($error);
        if (str_contains($e, 'provider chain exhausted')) {
            return 'provider_chain_exhausted';
        }
        if (str_contains($e, 'quota') || str_contains($e, 'rate limit') || str_contains($e, 'rate_limit')) {
            return 'quota_or_rate_limit';
        }
        if (str_contains($e, 'model_not_in_accessible_catalog')) {
            return 'codex_model_catalog';
        }

        return 'provider_dead:' . substr(sha1(mb_strtolower($this->shortError($error))), 0, 12);
    }

    private function shortError(string $error): string
    {
        $error = preg_replace('/\s+/u', ' ', trim($error)) ?? trim($error);

        return mb_substr($error, 0, 280);
    }

    /**
     * @return array{level: string, html: string, remaining_pct: float|null}
     */
    private function codexQuotaBlock(): array
    {
        try {
            $map = $this->quotas->providerQuotas('codex');
        } catch (DevAiException $e) {
            return [
                'level' => 'blind',
                'remaining_pct' => null,
                'html' => '<b>Codex quota:</b> не прочитать ('
                    . htmlspecialchars($e->getMessage(), ENT_QUOTES | ENT_SUBSTITUTE) . ').',
            ];
        }

        $codex = is_array($map['codex'] ?? null) ? $map['codex'] : null;
        if ($codex === null) {
            return [
                'level' => 'blind',
                'remaining_pct' => null,
                'html' => '<b>Codex quota:</b> блока codex нет в ответе DevAI.',
            ];
        }

        $error = trim((string) ($codex['error'] ?? ''));
        $buckets = $this->parseBuckets(is_array($codex['buckets'] ?? null) ? $codex['buckets'] : []);
        if ($buckets === []) {
            $why = $error !== '' ? $error : ('status=' . (string) ($codex['telemetry_status'] ?? '?'));

            return [
                'level' => 'blind',
                'remaining_pct' => null,
                'html' => '<b>Codex quota:</b> пусто ('
                    . htmlspecialchars($why, ENT_QUOTES | ENT_SUBSTITUTE) . ').',
            ];
        }

        $minRemain = null;
        $lines = [];
        foreach ($buckets as $row) {
            $minRemain = $minRemain === null
                ? $row['remaining_pct']
                : min($minRemain, $row['remaining_pct']);
            $lines[] = sprintf(
                '• <b>%s</b>: осталось <b>%.0f%%</b> (used %.0f%%)',
                htmlspecialchars($row['name'], ENT_QUOTES | ENT_SUBSTITUTE),
                $row['remaining_pct'],
                $row['used_pct'],
            );
        }

        $level = 'ok';
        if ($minRemain !== null && $minRemain <= 10.0) {
            $level = 'critical';
        } elseif ($minRemain !== null && $minRemain <= 25.0) {
            $level = 'warn';
        }

        return [
            'level' => $level,
            'remaining_pct' => $minRemain,
            'html' => "<b>Codex quota сейчас:</b>\n" . implode("\n", $lines),
        ];
    }

    /**
     * @return list<array{name: string, remaining_pct: float, used_pct: float}>
     */
    private function codexBuckets(): array
    {
        try {
            $map = $this->quotas->providerQuotas('codex');
        } catch (DevAiException) {
            return [];
        }
        $codex = is_array($map['codex'] ?? null) ? $map['codex'] : null;
        if ($codex === null) {
            return [];
        }

        return $this->parseBuckets(is_array($codex['buckets'] ?? null) ? $codex['buckets'] : []);
    }

    /**
     * @param list<mixed> $bucketsRaw
     * @return list<array{name: string, remaining_pct: float, used_pct: float}>
     */
    private function parseBuckets(array $bucketsRaw): array
    {
        $out = [];
        foreach ($bucketsRaw as $row) {
            if (!is_array($row)) {
                continue;
            }
            $name = trim((string) ($row['name'] ?? 'bucket'));
            $remain = $row['remaining_percent'] ?? null;
            $used = $row['used_percent'] ?? null;
            if (!is_numeric($remain) && is_numeric($used)) {
                $remain = 100.0 - (float) $used;
            }
            if (!is_numeric($remain)) {
                continue;
            }
            $remainF = max(0.0, min(100.0, (float) $remain));
            $usedF = is_numeric($used) ? max(0.0, min(100.0, (float) $used)) : (100.0 - $remainF);
            $out[] = [
                'name' => $name !== '' ? $name : 'bucket',
                'remaining_pct' => $remainF,
                'used_pct' => $usedF,
            ];
        }

        return $out;
    }

    private function sendFatAlert(string $html): bool
    {
        if ($this->dm === null) {
            fwrite(STDERR, 'DEVAI_QUOTA alert (no TG): ' . strip_tags($html) . "\n");

            return false;
        }
        try {
            $this->dm->withConversation(
                'devai_quota',
                static function (TelegramDmClient $dm) use ($html): void {
                    $dm->sendMessage($html);
                },
            );
        } catch (TelegramDmException $e) {
            fwrite(STDERR, 'DEVAI_QUOTA TG fail: ' . $e->getMessage() . "\n");

            return false;
        }

        return true;
    }

    /** @return array<string, mixed> */
    private function state(): array
    {
        $entry = $this->cache->get(self::CACHE_KEY);
        $payload = is_array($entry?->payload) ? $entry->payload : [];

        return $payload;
    }
}
