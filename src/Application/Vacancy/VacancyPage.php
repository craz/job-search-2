<?php
declare(strict_types=1);

namespace JobSearch\Application\Vacancy;

use JobSearch\Application\Company\CompanyExclusionStore;
use JobSearch\Application\Company\CompanyRejectionIndex;
use JobSearch\Application\Error\AppErrorStore;
use JobSearch\Application\Error\ReconcileApplyErrorsFromChats;
use JobSearch\Application\Resume\ResumeViewsStore;
use JobSearch\Infrastructure\Cache\Cache;

/**
 * Данные страницы вакансий по резюме: окно 3 дня / все + фильтр + детальная карточка.
 * Оркестратор: сбор списка → аннотация → фильтр → selected.
 */
final class VacancyPage
{
    private readonly VacancyPageFilter $filter;
    private readonly VacancyPageCollection $collection;
    private readonly VacancyPageRows $rows;

    public function __construct(
        private readonly ListForResume $list,
        private readonly ?AppliedVacancyIndex $applied = null,
        private readonly ?AppliedHistoryForResume $history = null,
        private readonly ?ResumeViewsStore $resumeViews = null,
        private readonly ?VacancyResumeOwnerStore $owners = null,
        private readonly ?AssignVacancyResume $assignOwner = null,
        private readonly ?CompanyRejectionIndex $companyRejections = null,
        private readonly ?CompanyExclusionStore $companyExclusions = null,
        private readonly ?AppErrorStore $appErrors = null,
        private readonly ?ReconcileApplyErrorsFromChats $reconcileErrorsFromChats = null,
        private readonly ?Cache $cache = null,
        ?VacancyPageFilter $filter = null,
        ?VacancyPageCollection $collection = null,
        ?VacancyPageRows $rows = null,
    ) {
        $this->filter = $filter ?? new VacancyPageFilter();
        $this->collection = $collection ?? new VacancyPageCollection($this->list, $this->history);
        $this->rows = $rows ?? new VacancyPageRows($this->filter);
    }

    /**
     * @param list<array{id: string, title: string}> $resumes
     *
     * @return array{
     *   resume_id: string,
     *   resume_title: string,
     *   resumes: list<array{id: string, title: string, error_count?: int, consider_count?: int}>,
     *   scope: string,
     *   recent_days: int,
     *   recent_count: int,
     *   total_all: int,
     *   search_run_id: string|null,
     *   filter: string,
     *   counts: array{all: int, consider: int, sent: int, errors: int, skip: int, pending: int, viewed: int, rejected: int, duplicates: int},
     *   items: list<array<string, mixed>>,
     *   selected: array<string, mixed>|null,
     *   query: string,
     *   vacancy_id: string,
     *   resume_error_count: int,
     *   error: string
     * }
     *
     * @param bool $withPeerConsiderCounts для UI-свитчера: «Смотрим» по каждому резюме (дорого — не из apply-offer)
     */
    public function forResume(
        string $resumeId,
        string $resumeTitle = '',
        string $filter = 'all',
        string $selectedId = '',
        string $scope = 'recent',
        array $resumes = [],
        string $query = '',
        bool $withPeerConsiderCounts = false,
    ): array {
        $resumeId = trim($resumeId);
        $filter = $this->filter->normalizeFilter($filter);
        $selectedId = trim($selectedId);
        $scope = strtolower(trim($scope)) === 'all' ? 'all' : 'recent';
        $query = trim($query);
        $vacancyId = $this->filter->vacancyIdFromQuery($query);
        $resumes = $this->filter->normalizeResumes($resumes);

        if ($resumeId === '' && $resumes !== []) {
            $resumeId = $resumes[0]['id'];
            $resumeTitle = $resumes[0]['title'];
        }
        if ($resumeTitle === '') {
            foreach ($resumes as $row) {
                if ($row['id'] === $resumeId) {
                    $resumeTitle = $row['title'];
                    break;
                }
            }
        }

        if ($resumeId === '') {
            return [
                'resume_id' => '',
                'resume_title' => $resumeTitle,
                'resumes' => $resumes,
                'scope' => $scope,
                'recent_days' => $this->collection->recentDays(),
                'history_since' => ListForResume::HISTORY_SINCE,
                'recent_count' => 0,
                'total_all' => 0,
                'search_run_id' => null,
                'filter' => $filter,
                'counts' => $this->filter->emptyCounts(),
                'items' => [],
                'selected' => null,
                'query' => $query,
                'vacancy_id' => $vacancyId,
                'resume_error_count' => 0,
                'error' => 'Не указано резюме.',
            ];
        }

        // Ошибка apply + чат HH по vacancy (ручной отклик) → закрыть до аннотации.
        $this->reconcileErrorsFromChats?->run();
        $errorHints = $this->appErrors?->openVacancyHints()
            ?? ['by_pair' => [], 'by_resume' => [], 'skipped_by_pair' => []];
        /** @var array<string, array{message: string, at: string, source: string}> $errorsByPair */
        $errorsByPair = $errorHints['by_pair'];
        /** @var array<string, array{message: string, at: string, source: string}> $skippedByPair */
        $skippedByPair = is_array($errorHints['skipped_by_pair'] ?? null)
            ? $errorHints['skipped_by_pair']
            : [];
        /** @var array<string, int> $errorsByResume */
        $errorsByResume = $errorHints['by_resume'];
        foreach ($resumes as $i => $row) {
            $resumes[$i]['error_count'] = (int) ($errorsByResume[$row['id']] ?? 0);
        }

        // Поиск по HH id: смотрим всю историю резюме, иначе только текущий scope.
        $listScope = ($vacancyId !== '' && $scope === 'recent') ? 'all' : $scope;
        $payload = $this->list->listForResume($resumeId, $listScope);
        /** @var list<array<string, mixed>> $all */
        $all = is_array($payload['items'] ?? null) ? $payload['items'] : [];
        /** @var array<string, true> $knownExternalIds */
        $knownExternalIds = is_array($payload['known_external_ids'] ?? null)
            ? $payload['known_external_ids']
            : [];
        $applied = $this->applied?->byExternalId() ?? [];
        $recentCount = (int) ($payload['recent_count'] ?? 0);
        $totalAll = (int) ($payload['total_all'] ?? 0);

        [$all, $recentCount, $totalAll] = $this->collection->mergeAppliedHistory(
            $all,
            $resumeId,
            $listScope,
            $applied,
            $recentCount,
            $totalAll,
            $knownExternalIds,
        );

        $peerRich = $this->assignOwner?->peerIndexRichFromCore() ?? [];
        $owners = $this->owners?->all() ?? [];
        [$all, $recentCount, $totalAll] = $this->collection->mergeOwnedVacancies(
            $all,
            $resumeId,
            $listScope,
            $owners,
            $peerRich,
            $recentCount,
            $totalAll,
            $knownExternalIds,
        );
        // Owner-stub / history могли вернуть trash — не считаем в шапке и фильтрах.
        $all = array_values(array_filter(
            $all,
            function (array $row): bool {
                $ext = trim((string) ($row['external_id'] ?? ''));
                $core = trim((string) ($row['core_id'] ?? ''));

                return !$this->list->isTrashed($ext, $core);
            },
        ));
        if ($listScope === 'recent') {
            $recentCount = count($all);
        } else {
            $totalAll = count($all);
        }

        $viewEmployers = $this->resumeViews?->employersForResume($resumeId) ?? [];
        $rejectionIndex = $this->companyRejections?->index()
            ?? ['by_id' => [], 'by_name' => []];
        $rejectionIndex = CompanyRejectionIndex::enrichIdsFromVacancies($rejectionIndex, $all);
        $exclusionIndex = $this->companyExclusions?->index()
            ?? ['by_id' => [], 'by_name' => []];
        $exclusionIndex = CompanyRejectionIndex::enrichIdsFromVacancies($exclusionIndex, $all);
        $titlesByResume = [];
        foreach ($resumes as $r) {
            $titlesByResume[$r['id']] = $r['title'];
        }

        $annotated = $this->rows->annotate(
            $all,
            $resumeId,
            $applied,
            $viewEmployers,
            $rejectionIndex,
            $exclusionIndex,
            $owners,
            $peerRich,
            $titlesByResume,
            $errorsByPair,
            $this->collection,
            $skippedByPair,
        );
        $all = $annotated['items'];
        $counts = $annotated['counts'];
        // Шапка «N из M» = то же множество, что «Все»+«Дубли» (не сырой SearchRun с trash).
        $listed = (int) ($counts['all'] ?? 0) + (int) ($counts['duplicates'] ?? 0);
        if ($listScope === 'recent') {
            $recentCount = $listed;
        } else {
            $totalAll = $listed;
        }

        $items = array_values(array_filter(
            $all,
            fn (array $row): bool => $this->filter->matchesFilter($row, $filter),
        ));
        if ($query !== '') {
            $items = array_values(array_filter(
                $items,
                fn (array $row): bool => $this->filter->matchesQuery($row, $query, $vacancyId),
            ));
        }

        $selected = null;
        $wantId = $selectedId !== '' ? $selectedId : $vacancyId;
        if ($wantId !== '') {
            foreach ($all as $row) {
                $coreId = (string) ($row['core_id'] ?? '');
                $extId = (string) ($row['external_id'] ?? '');
                if ($coreId === $wantId || $extId === $wantId) {
                    $selected = $row;
                    break;
                }
            }
        }
        if ($selected === null && $items !== []) {
            $selected = $items[0];
        }
        if ($selected !== null) {
            $selected = $this->rows->hydrateSelected(
                $selected,
                $all,
                $applied,
                $viewEmployers,
                $rejectionIndex,
                $exclusionIndex,
                $this->list,
                $this->collection,
            );
            $items = $this->rows->syncSelectedIntoItems($items, $selected, $counts);
            if ($filter === 'consider') {
                $items = array_values(array_filter(
                    $items,
                    fn (array $row): bool => $this->filter->stillConsidering($row),
                ));
            }
        }

        $stillN = (int) ($counts['consider'] ?? 0);
        $this->rememberStillConsider($resumeId, $stillN, $scope);
        // Цели apply: полный forResume×N не гоняем — берём уже отфильтрованное «Смотрим».
        $considerRows = $filter === 'consider'
            ? $items
            : array_values(array_filter(
                $all,
                fn (array $row): bool => $this->filter->matchesFilter($row, 'consider'),
            ));
        $this->rememberConsiderTargets($resumeId, $scope, $considerRows);
        if ($withPeerConsiderCounts) {
            $resumes = $this->attachPeerConsiderCounts($resumes, $resumeId, $scope, $stillN);
        } else {
            foreach ($resumes as $i => $row) {
                if (($row['id'] ?? '') === $resumeId) {
                    $resumes[$i]['consider_count'] = $stillN;
                }
            }
        }

        return [
            'resume_id' => $resumeId,
            'resume_title' => $resumeTitle,
            'resumes' => $resumes,
            'scope' => (string) ($payload['scope'] ?? $listScope),
            'recent_days' => (int) ($payload['recent_days'] ?? $this->collection->recentDays()),
            'history_since' => (string) ($payload['history_since'] ?? ListForResume::HISTORY_SINCE),
            'recent_count' => $recentCount,
            'total_all' => $totalAll,
            'search_run_id' => $payload['search_run_id'] ?? null,
            'filter' => $filter,
            'counts' => $counts,
            'items' => $items,
            'selected' => $selected,
            'query' => $query,
            'vacancy_id' => $vacancyId,
            'resume_error_count' => (int) ($errorsByResume[$resumeId] ?? 0),
            'error' => '',
        ];
    }

    public const STILL_CONSIDER_CACHE_KEY = 'vacancy_still_consider';

    /** Снимок строк «Смотрим» для apply без повторного VacancyPage. */
    public const CONSIDER_TARGETS_CACHE_KEY = 'vacancy_consider_targets';

    public const CONSIDER_TARGETS_TTL_SEC = 600;

    /**
     * Быстрый снимок «Смотрим» для ApplyConsiderBatch (если UI/прошлый forResume уже собрал).
     *
     * @return array{consider: int, items: list<array<string, mixed>>}|null
     */
    public function cachedConsiderTargets(string $resumeId, string $scope = 'recent'): ?array
    {
        $resumeId = trim($resumeId);
        if ($resumeId === '' || $this->cache === null) {
            return null;
        }
        $scope = $scope === 'all' ? 'all' : 'recent';
        $entry = $this->cache->get(self::CONSIDER_TARGETS_CACHE_KEY);
        $payload = is_array($entry?->payload) ? $entry->payload : [];
        $byScope = is_array($payload[$scope] ?? null) ? $payload[$scope] : [];
        $meta = is_array($byScope[$resumeId] ?? null) ? $byScope[$resumeId] : null;
        if ($meta === null) {
            return null;
        }
        $at = (int) ($meta['at'] ?? 0);
        if ($at <= 0 || (time() - $at) > self::CONSIDER_TARGETS_TTL_SEC) {
            return null;
        }
        $items = is_array($meta['items'] ?? null) ? $meta['items'] : [];

        return [
            'consider' => (int) ($meta['n'] ?? count($items)),
            'items' => array_values(array_filter($items, static fn ($row): bool => is_array($row))),
        ];
    }

    /**
     * @param list<array<string, mixed>> $items
     */
    private function rememberConsiderTargets(string $resumeId, string $scope, array $items): void
    {
        $resumeId = trim($resumeId);
        if ($resumeId === '' || $this->cache === null) {
            return;
        }
        $scope = $scope === 'all' ? 'all' : 'recent';
        $slim = [];
        foreach ($items as $row) {
            if (!is_array($row)) {
                continue;
            }
            $slim[] = [
                'external_id' => (string) ($row['external_id'] ?? ''),
                'title' => (string) ($row['title'] ?? ''),
                'company_name' => (string) ($row['company_name'] ?? ''),
                'core_id' => (string) ($row['core_id'] ?? ''),
                'can_apply' => $row['can_apply'] ?? null,
                'owner_reason' => (string) ($row['owner_reason'] ?? ''),
                'applied' => !empty($row['applied']),
                'is_duplicate' => !empty($row['is_duplicate']),
                'company_rejected' => !empty($row['company_rejected']),
                'company_rejection_hint' => (string) ($row['company_rejection_hint'] ?? ''),
                'company_excluded' => !empty($row['company_excluded']),
                'company_exclusion_hint' => (string) ($row['company_exclusion_hint'] ?? ''),
                'apply_error' => !empty($row['apply_error']),
                'apply_error_message' => (string) ($row['apply_error_message'] ?? ''),
                'apply_skipped' => !empty($row['apply_skipped']),
                'apply_skipped_message' => (string) ($row['apply_skipped_message'] ?? ''),
            ];
        }
        $entry = $this->cache->get(self::CONSIDER_TARGETS_CACHE_KEY);
        $payload = is_array($entry?->payload) ? $entry->payload : [];
        $byScope = is_array($payload[$scope] ?? null) ? $payload[$scope] : [];
        $byScope[$resumeId] = [
            'n' => count($slim),
            'at' => time(),
            'items' => $slim,
        ];
        $payload[$scope] = $byScope;
        $this->cache->set(self::CONSIDER_TARGETS_CACHE_KEY, $payload);
    }

    /**
     * Бейдж ❗️ = вкладка «Смотрим» (stillConsidering), не apply/maybe из пачки главной.
     * Peers — из кеша, который пишется при каждом forResume / apply-offer.
     *
     * @param list<array{id: string, title: string, error_count?: int, consider_count?: int}> $resumes
     *
     * @return list<array{id: string, title: string, error_count?: int, consider_count: int}>
     */
    private function attachPeerConsiderCounts(
        array $resumes,
        string $currentResumeId,
        string $scope,
        int $currentConsider,
    ): array {
        $cached = $this->readStillConsiderMap($scope);
        foreach ($resumes as $i => $row) {
            $id = (string) ($row['id'] ?? '');
            if ($id === $currentResumeId) {
                $resumes[$i]['consider_count'] = $currentConsider;
                continue;
            }
            $resumes[$i]['consider_count'] = (int) ($cached[$id] ?? 0);
        }

        return $resumes;
    }

    private function rememberStillConsider(string $resumeId, int $n, string $scope): void
    {
        $resumeId = trim($resumeId);
        if ($resumeId === '' || $this->cache === null) {
            return;
        }
        $scope = $scope === 'all' ? 'all' : 'recent';
        $entry = $this->cache->get(self::STILL_CONSIDER_CACHE_KEY);
        $payload = is_array($entry?->payload) ? $entry->payload : [];
        $byScope = is_array($payload[$scope] ?? null) ? $payload[$scope] : [];
        $byScope[$resumeId] = [
            'n' => max(0, $n),
            'at' => time(),
        ];
        $payload[$scope] = $byScope;
        $this->cache->set(self::STILL_CONSIDER_CACHE_KEY, $payload);
    }

    /**
     * @return array<string, int> resume_id → stillConsidering
     */
    private function readStillConsiderMap(string $scope): array
    {
        if ($this->cache === null) {
            return [];
        }
        $scope = $scope === 'all' ? 'all' : 'recent';
        $entry = $this->cache->get(self::STILL_CONSIDER_CACHE_KEY);
        $payload = is_array($entry?->payload) ? $entry->payload : [];
        $byScope = is_array($payload[$scope] ?? null) ? $payload[$scope] : [];
        $out = [];
        foreach ($byScope as $id => $row) {
            if (!is_string($id) || !is_array($row)) {
                continue;
            }
            $out[$id] = (int) ($row['n'] ?? 0);
        }

        return $out;
    }
}
