<?php
declare(strict_types=1);

namespace JobSearch\Application\JobApplication;

use JobSearch\Application\Vacancy\VacancyPage;
use JobSearch\Infrastructure\Cache\Cache;

/**
 * Сумма «Смотрим» (stillConsidering) по резюме — как вкладка UI, не apply/maybe с главной.
 */
final class CountConsiderAcrossResumes
{
    /** Кеш stillConsidering ≤10 мин — apply-offer / TG go не должны 3× VacancyPage. */
    private const STILL_CACHE_TTL = 600;

    public function __construct(
        private readonly VacancyPage $vacancies,
        private readonly Cache $cache,
    ) {}

    /**
     * @return array{
     *   total: int,
     *   by_resume: array<string, array{title: string, consider: int}>,
     *   resume_ids: list<string>
     * }
     */
    public function count(string $scope = 'recent'): array
    {
        $scope = strtolower(trim($scope)) === 'all' ? 'all' : 'recent';
        $resumes = $this->resumeList();
        $fast = $this->fromStillCache($resumes, $scope);
        if ($fast !== null) {
            return $fast;
        }

        $byResume = [];
        $ids = [];
        $total = 0;
        foreach ($resumes as $row) {
            $id = $row['id'];
            $title = $row['title'];
            $page = $this->vacancies->forResume($id, $title, 'consider', '', $scope, $resumes);
            $n = (int) ($page['counts']['consider'] ?? 0);
            $byResume[$id] = ['title' => $title, 'consider' => $n];
            $ids[] = $id;
            $total += $n;
        }

        return [
            'total' => $total,
            'by_resume' => $byResume,
            'resume_ids' => $ids,
        ];
    }

    /**
     * @param list<array{id: string, title: string}> $resumes
     * @return array{
     *   total: int,
     *   by_resume: array<string, array{title: string, consider: int}>,
     *   resume_ids: list<string>
     * }|null
     */
    private function fromStillCache(array $resumes, string $scope): ?array
    {
        if ($resumes === []) {
            return [
                'total' => 0,
                'by_resume' => [],
                'resume_ids' => [],
            ];
        }
        $entry = $this->cache->get(VacancyPage::STILL_CONSIDER_CACHE_KEY);
        $payload = is_array($entry?->payload) ? $entry->payload : [];
        $byScope = is_array($payload[$scope] ?? null) ? $payload[$scope] : [];
        $byResume = [];
        $ids = [];
        $total = 0;
        $now = time();
        foreach ($resumes as $row) {
            $id = $row['id'];
            $meta = is_array($byScope[$id] ?? null) ? $byScope[$id] : null;
            if ($meta === null) {
                return null;
            }
            $at = (int) ($meta['at'] ?? 0);
            if ($at <= 0 || ($now - $at) > self::STILL_CACHE_TTL) {
                return null;
            }
            $n = (int) ($meta['n'] ?? 0);
            $byResume[$id] = ['title' => $row['title'], 'consider' => $n];
            $ids[] = $id;
            $total += $n;
        }

        return [
            'total' => $total,
            'by_resume' => $byResume,
            'resume_ids' => $ids,
        ];
    }

    /**
     * @return list<array{id: string, title: string}>
     */
    private function resumeList(): array
    {
        $entry = $this->cache->get('resumes');
        $payload = $entry !== null && is_array($entry->payload) ? $entry->payload : [];
        $items = is_array($payload['items'] ?? null) ? $payload['items'] : [];
        $out = [];
        foreach ($items as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = trim((string) ($row['external_id'] ?? ''));
            if ($id === '') {
                continue;
            }
            $out[] = [
                'id' => $id,
                'title' => trim((string) ($row['title'] ?? '')),
            ];
        }

        return $out;
    }
}
