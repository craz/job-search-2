<?php
declare(strict_types=1);

namespace JobSearch\Application\Vacancy;

use JobSearch\Infrastructure\Cache\Cache;

/**
 * Какое резюме «владеет» HH-вакансией (дедуп между suitable-run).
 * Ключ — vacancy external_id (HH).
 *
 * suitable_peers — резюме, в чьей suitable-выдаче вакансия реально была.
 * candidates — пул для DevAI (может быть шире: все профили).
 *
 * Производительность: in-memory memo на жизнь процесса + optional deferPersist
 * (много put → один cache->set), иначе Postgres JSONB all()+set на каждый put = O(n²).
 */
final class VacancyResumeOwnerStore
{
    public const CACHE_KEY = 'vacancy_resume_owner';

    /** @var array<string, array{
     *   resume_id: string,
     *   resume_title: string,
     *   decided_at: string,
     *   source: string,
     *   reason: string,
     *   candidates: list<string>,
     *   suitable_peers: list<string>
     * }>|null */
    private ?array $memo = null;

    private bool $deferPersist = false;

    private bool $dirty = false;

    public function __construct(private readonly Cache $cache) {}

    /**
     * Копить put/putMany в memo без записи в Cache до commitDefer().
     * Вложенные beginDefer игнорируются.
     */
    public function beginDefer(): void
    {
        if ($this->deferPersist) {
            return;
        }
        $this->all(); // прогреть memo
        $this->deferPersist = true;
        $this->dirty = false;
    }

    /** Сбросить накопленное в Cache (если были изменения). */
    public function commitDefer(): void
    {
        if (!$this->deferPersist) {
            return;
        }
        $this->deferPersist = false;
        if ($this->dirty && $this->memo !== null) {
            $this->cache->set(self::CACHE_KEY, $this->memo);
        }
        $this->dirty = false;
    }

    /** Сброс memo (редко; после внешнего изменения ключа). */
    public function forgetMemo(): void
    {
        $this->memo = null;
        $this->dirty = false;
    }

    /**
     * @return array{
     *   resume_id: string,
     *   resume_title: string,
     *   decided_at: string,
     *   source: string,
     *   reason: string,
     *   candidates: list<string>,
     *   suitable_peers: list<string>
     * }|null
     */
    public function get(string $vacancyExternalId): ?array
    {
        $vacancyExternalId = trim($vacancyExternalId);
        if ($vacancyExternalId === '') {
            return null;
        }
        $row = $this->all()[$vacancyExternalId] ?? null;

        return is_array($row) ? $row : null;
    }

    /**
     * @return array<string, array{
     *   resume_id: string,
     *   resume_title: string,
     *   decided_at: string,
     *   source: string,
     *   reason: string,
     *   candidates: list<string>,
     *   suitable_peers: list<string>
     * }>
     */
    public function all(): array
    {
        if ($this->memo !== null) {
            return $this->memo;
        }
        $entry = $this->cache->get(self::CACHE_KEY);
        if ($entry === null || !is_array($entry->payload)) {
            $this->memo = [];

            return $this->memo;
        }
        $out = [];
        foreach ($entry->payload as $vacancyId => $row) {
            $vacancyId = trim((string) $vacancyId);
            if ($vacancyId === '' || !is_array($row)) {
                continue;
            }
            $resumeId = trim((string) ($row['resume_id'] ?? ''));
            if ($resumeId === '') {
                continue;
            }
            $candidates = $this->normalizeIdList($row['candidates'] ?? null);
            if (!in_array($resumeId, $candidates, true)) {
                $candidates[] = $resumeId;
            }
            $suitable = $this->normalizeIdList($row['suitable_peers'] ?? null);
            // suitable_peers = факт HH suitable. Owner сюда НЕ дописываем
            // (иначе mergeOwned тащит чужой SERP в «Смотрим» owner’а).
            // Старые записи без peers: считаем, что видел только owner.
            if ($suitable === []) {
                $suitable = [$resumeId];
            }
            $out[$vacancyId] = [
                'resume_id' => $resumeId,
                'resume_title' => trim((string) ($row['resume_title'] ?? '')),
                'decided_at' => trim((string) ($row['decided_at'] ?? '')),
                'source' => trim((string) ($row['source'] ?? '')),
                'reason' => trim((string) ($row['reason'] ?? '')),
                'candidates' => $candidates,
                'suitable_peers' => array_values(array_unique($suitable)),
            ];
        }
        $this->memo = $out;

        return $this->memo;
    }

    /**
     * @param list<string> $candidates пул DevAI
     * @param list<string> $suitablePeers фактические suitable-peers
     */
    public function put(
        string $vacancyExternalId,
        string $resumeId,
        string $resumeTitle,
        string $source,
        string $reason = '',
        array $candidates = [],
        array $suitablePeers = [],
    ): void {
        $row = $this->buildRow($resumeId, $resumeTitle, $source, $reason, $candidates, $suitablePeers);
        if ($row === null) {
            return;
        }
        $vacancyExternalId = trim($vacancyExternalId);
        if ($vacancyExternalId === '') {
            return;
        }
        $all = $this->all();
        $all[$vacancyExternalId] = $row;
        $this->memo = $all;
        $this->persistMemo();
    }

    /**
     * Пакетная запись — один read/write, без потери ключей при массовом reconcile.
     *
     * @param array<string, array{
     *   resume_id: string,
     *   resume_title?: string,
     *   source?: string,
     *   reason?: string,
     *   candidates?: list<string>,
     *   suitable_peers?: list<string>
     * }> $rows
     */
    public function putMany(array $rows): int
    {
        if ($rows === []) {
            return 0;
        }
        $all = $this->all();
        $n = 0;
        foreach ($rows as $ext => $raw) {
            $ext = trim((string) $ext);
            if ($ext === '' || !is_array($raw)) {
                continue;
            }
            $row = $this->normalizeIncomingRow($raw);
            if ($row === null) {
                continue;
            }
            $all[$ext] = $row;
            $n++;
        }
        $this->memo = $all;
        $this->persistMemo();

        return $n;
    }

    /**
     * Полная замена стора (восстановление из Core).
     *
     * @param array<string, array{
     *   resume_id: string,
     *   resume_title?: string,
     *   source?: string,
     *   reason?: string,
     *   candidates?: list<string>,
     *   suitable_peers?: list<string>
     * }> $rows
     */
    public function replaceAll(array $rows): int
    {
        $all = [];
        foreach ($rows as $ext => $raw) {
            $ext = trim((string) $ext);
            if ($ext === '' || !is_array($raw)) {
                continue;
            }
            $row = $this->normalizeIncomingRow($raw);
            if ($row === null) {
                continue;
            }
            $all[$ext] = $row;
        }
        $this->memo = $all;
        $this->persistMemo();

        return count($all);
    }

    private function persistMemo(): void
    {
        if ($this->memo === null) {
            return;
        }
        if ($this->deferPersist) {
            $this->dirty = true;

            return;
        }
        $this->cache->set(self::CACHE_KEY, $this->memo);
        $this->dirty = false;
    }

    /**
     * @param array<string, mixed> $raw
     *
     * @return array{
     *   resume_id: string,
     *   resume_title: string,
     *   decided_at: string,
     *   source: string,
     *   reason: string,
     *   candidates: list<string>,
     *   suitable_peers: list<string>
     * }|null
     */
    private function normalizeIncomingRow(array $raw): ?array
    {
        return $this->buildRow(
            (string) ($raw['resume_id'] ?? ''),
            (string) ($raw['resume_title'] ?? ''),
            (string) ($raw['source'] ?? 'first'),
            (string) ($raw['reason'] ?? ''),
            is_array($raw['candidates'] ?? null) ? $raw['candidates'] : [],
            is_array($raw['suitable_peers'] ?? null) ? $raw['suitable_peers'] : [],
        );
    }

    /**
     * @param list<string> $candidates
     * @param list<string> $suitablePeers
     *
     * @return array{
     *   resume_id: string,
     *   resume_title: string,
     *   decided_at: string,
     *   source: string,
     *   reason: string,
     *   candidates: list<string>,
     *   suitable_peers: list<string>
     * }|null
     */
    private function buildRow(
        string $resumeId,
        string $resumeTitle,
        string $source,
        string $reason,
        array $candidates,
        array $suitablePeers,
    ): ?array {
        $resumeId = trim($resumeId);
        if ($resumeId === '') {
            return null;
        }
        $cand = $this->normalizeIdList($candidates);
        $cand[] = $resumeId;
        $cand = array_values(array_unique($cand));

        // Только фактические suitable-peers; owner ≠ автоматически peer.
        $suitable = $this->normalizeIdList($suitablePeers);
        if ($suitable === []) {
            $suitable = [$resumeId];
        }

        return [
            'resume_id' => $resumeId,
            'resume_title' => trim($resumeTitle),
            'decided_at' => gmdate('c'),
            'source' => $source !== '' ? $source : 'first',
            'reason' => trim($reason),
            'candidates' => $cand,
            'suitable_peers' => $suitable,
        ];
    }

    /**
     * @param mixed $raw
     *
     * @return list<string>
     */
    private function normalizeIdList(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $c) {
            $c = trim((string) $c);
            if ($c !== '') {
                $out[] = $c;
            }
        }

        return array_values(array_unique($out));
    }
}
