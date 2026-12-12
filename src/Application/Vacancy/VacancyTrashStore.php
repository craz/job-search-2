<?php
declare(strict_types=1);

namespace JobSearch\Application\Vacancy;

use JobSearch\Infrastructure\Cache\Cache;

/**
 * Гостевой/ручной trash: HH external_id + Core vacancy UUID.
 * ListForResume не показывает их в UI (иначе «226» / «Дубли» раздуваются).
 */
final class VacancyTrashStore
{
    public const CACHE_KEY = 'vacancy_trash_ids';

    /** @var array{0: array<string, true>, 1: array<string, true>}|null */
    private ?array $memo = null;

    public function __construct(private readonly Cache $cache) {}

    /**
     * Полная замена индекса (после seed / trash-скрипта).
     *
     * @param list<string> $externalIds
     * @param list<string> $coreIds
     */
    public function replaceAll(array $externalIds, array $coreIds = []): void
    {
        $byExt = [];
        foreach ($externalIds as $id) {
            $id = trim((string) $id);
            if ($id !== '') {
                $byExt[$id] = true;
            }
        }
        $byCore = [];
        foreach ($coreIds as $id) {
            $id = trim((string) $id);
            if ($id !== '') {
                $byCore[$id] = true;
            }
        }
        $this->memo = null;
        $this->cache->set(self::CACHE_KEY, [
            'by_external' => $byExt,
            'by_core' => $byCore,
            'count' => count($byExt),
            'synced_at' => gmdate('c'),
        ]);
    }

    public function contains(string $externalId = '', string $coreId = ''): bool
    {
        $externalId = trim($externalId);
        $coreId = trim($coreId);
        if ($externalId === '' && $coreId === '') {
            return false;
        }
        [$byExt, $byCore] = $this->sets();
        if ($externalId !== '' && isset($byExt[$externalId])) {
            return true;
        }

        return $coreId !== '' && isset($byCore[$coreId]);
    }

    /** @return array{0: array<string, true>, 1: array<string, true>} */
    private function sets(): array
    {
        if ($this->memo !== null) {
            return $this->memo;
        }
        $entry = $this->cache->get(self::CACHE_KEY);
        if ($entry === null || !is_array($entry->payload)) {
            return $this->memo = [[], []];
        }
        $byExt = [];
        foreach ($entry->payload['by_external'] ?? [] as $id => $_) {
            $id = trim((string) $id);
            if ($id !== '') {
                $byExt[$id] = true;
            }
        }
        $byCore = [];
        foreach ($entry->payload['by_core'] ?? [] as $id => $_) {
            $id = trim((string) $id);
            if ($id !== '') {
                $byCore[$id] = true;
            }
        }

        return $this->memo = [$byExt, $byCore];
    }
}
