<?php
declare(strict_types=1);

namespace JobSearch\Application\Vacancy;

use JobSearch\Domain\Browser\BrowserGateway;
use JobSearch\Domain\Core\CoreApi;
use JobSearch\Domain\Core\CoreException;
use JobSearch\Domain\Applicant\ApplicantPages;
use JobSearch\Domain\Vacancy\HhBotWall;
use JobSearch\Domain\Vacancy\VacancyCard;
use JobSearch\Domain\Vacancy\VacancyDetail;
use JobSearch\Domain\Vacancy\VacancyPublishedAt;
use Playwright\Page\PageInterface;

/**
 * Use case: SERP «подходящие» → деталь → Core ingest → owner assign (дедуп резюме).
 * Только ещё без Core vacancy (не «видел в SERP с terminal_error») и не старше maxAgeDays.
 * С колбэками — сразу DevAI; стоп только SERP / возраст / maxIngest
 * (не останавливаемся из‑за уже набранных apply/maybe).
 */
final class FetchSuitable
{
    public const DEFAULT_MAX_AGE_DAYS = 7;

    /** Ориентир «нормы смотрим» для прогресса/UI — не стоп fetch. */
    public const DEFAULT_TARGET_CONSIDER = 10;

    /** Потолок скачиваний на резюме за один run (защита от бесконечного SERP). */
    public const DEFAULT_MAX_INGEST = 40;

    /** Полный проход: страниц SERP под ingest (100 карточек/стр.). */
    public const DEFAULT_MAX_INGEST_PAGES = 12;

    /** Получасовой shallow: только свежий хвост (publication_time). */
    public const SHALLOW_MAX_INGEST_PAGES = 5;

    /** Полный coverage ids-only: потолок страниц SERP. */
    public const FULL_COVERAGE_MAX_PAGES = 40;

    /** @var array<string, list<string>> external_id → resume_ids */
    private array $peerIndex = [];

    /**
     * Уже есть vacancy в Core — не качаем detail снова.
     * Discovery с terminal_error / без vacancy_id сюда не входит (иначе вечный skipped_known).
     *
     * @var array<string, true>
     */
    private array $hydratedKnown = [];

    /** @var array<string, string> external_id → Core vacancy UUID */
    private array $hydratedKnownCoreIds = [];

    /** @var array<string, string> resume_id → title */
    private array $resumeTitles = [];

    public function __construct(
        private readonly BrowserGateway $browser,
        private readonly CoreApi $core,
        private readonly ApplicantPages $pages,
        private readonly ?AssignVacancyResume $assignOwner = null,
        private readonly int $maxAgeDays = self::DEFAULT_MAX_AGE_DAYS,
        private readonly ?SuitableRunStatsStore $runStats = null,
        private readonly ?BotWallRehydrateStore $rehydrate = null,
        private readonly ?VacancyResumeOwnerStore $owners = null,
    ) {}

    /**
     * На каждое резюме — новые suitable (до maxIngest), с опциональной оценкой сразу.
     * $targetConsider только для прогресса/отчёта, не стоп.
     *
     * @param list<array{external_id: string, title?: string}> $resumes
     * @param callable|null $onProgress fn(int $index, int $total, string $label, array $batchMeta): void
     * @param callable|null $countConsider fn(string $resumeId): int
     * @param callable|null $afterIngestScore fn(string $resumeId, string $coreVacancyId, bool $forceRescore=false): bool isConsider
     *
     * @return array{
     *   per_resume: int,
     *   target_consider: int,
     *   resume_count: int,
     *   ingested: int,
     *   failed: int,
     *   scored: int,
     *   resumes: list<array<string, mixed>>
     * }
     */
    public function fetchForAllResumes(
        string $storageStatePath,
        array $resumes,
        int $targetConsider = self::DEFAULT_TARGET_CONSIDER,
        ?callable $onProgress = null,
        ?callable $countConsider = null,
        ?callable $afterIngestScore = null,
        int $maxIngestPerResume = self::DEFAULT_MAX_INGEST,
        int $maxIngestPages = self::DEFAULT_MAX_INGEST_PAGES,
        bool $fullCoverage = false,
    ): array {
        if (!is_readable($storageStatePath)) {
            throw new \RuntimeException('login_required');
        }
        if ($resumes === []) {
            throw new \InvalidArgumentException('Resume list is empty');
        }

        $targetConsider = max(1, $targetConsider);
        $maxIngestPerResume = max(1, $maxIngestPerResume);
        $maxIngestPages = max(1, $maxIngestPages);

        $this->resumeTitles = $this->normalizeResumeTitles($resumes);
        $this->loadPeerState();

        $context = $this->browser->openChromium($storageStatePath);
        try {
            $page = $context->newPage();
            // Без логина HH игнорирует ?resume= → весь поиск; ничего не качаем.
            $this->pages->requireLoggedIn($page);
            $batches = [];
            $ingestedTotal = 0;
            $failedTotal = 0;
            $scoredTotal = 0;
            $index = 0;
            $total = count($resumes);

            foreach ($resumes as $resume) {
                $index++;
                $resumeId = trim((string) ($resume['external_id'] ?? ''));
                $resumeTitle = trim((string) ($resume['title'] ?? ''));
                if ($resumeId === '') {
                    continue;
                }
                if ($onProgress !== null) {
                    $onProgress($index, $total, $resumeTitle !== '' ? $resumeTitle : $resumeId, [
                        'phase' => 'start',
                        'resume_id' => $resumeId,
                    ]);
                }
                $batch = $this->fetchOnPage(
                    $page,
                    $resumeId,
                    $targetConsider,
                    $countConsider,
                    $afterIngestScore,
                    $maxIngestPerResume,
                    $onProgress !== null
                        ? static function (array $meta) use ($onProgress, $index, $total, $resumeTitle, $resumeId): void {
                            $onProgress(
                                $index,
                                $total,
                                $resumeTitle !== '' ? $resumeTitle : $resumeId,
                                $meta,
                            );
                        }
                        : null,
                    $maxIngestPages,
                    $fullCoverage,
                );
                $batch['resume_title'] = $resumeTitle;
                $batches[] = $batch;
                $ingestedTotal += (int) $batch['ingested'];
                $failedTotal += (int) $batch['failed'];
                $scoredTotal += (int) ($batch['scored'] ?? 0);
            }

            return [
                'per_resume' => $targetConsider,
                'target_consider' => $targetConsider,
                'resume_count' => count($batches),
                'ingested' => $ingestedTotal,
                'failed' => $failedTotal,
                'scored' => $scoredTotal,
                'resumes' => $batches,
            ];
        } finally {
            $context->close();
        }
    }

    /**
     * @param callable|null $countConsider fn(string $resumeId): int
     * @param callable|null $afterIngestScore fn(string $resumeId, string $coreVacancyId, bool $forceRescore=false): bool
     *
     * @return array{
     *   resume_id: string,
     *   requested: int,
     *   ingested: int,
     *   failed: int,
     *   items: list<array<string, mixed>>
     * }
     */
    public function fetchForResume(
        string $storageStatePath,
        string $resumeId,
        int $targetConsider = self::DEFAULT_TARGET_CONSIDER,
        ?callable $countConsider = null,
        ?callable $afterIngestScore = null,
        int $maxIngestPerResume = self::DEFAULT_MAX_INGEST,
        int $maxIngestPages = self::DEFAULT_MAX_INGEST_PAGES,
    ): array {
        $resumeId = trim($resumeId);
        if ($resumeId === '') {
            throw new \InvalidArgumentException('Resume id is empty');
        }
        if (!is_readable($storageStatePath)) {
            throw new \RuntimeException('login_required');
        }

        if (!isset($this->resumeTitles[$resumeId])) {
            $this->resumeTitles[$resumeId] = $this->resumeTitles[$resumeId] ?? '';
        }
        $this->loadPeerState();

        $context = $this->browser->openChromium($storageStatePath);
        try {
            $page = $context->newPage();
            $this->pages->requireLoggedIn($page);

            return $this->fetchOnPage(
                $page,
                $resumeId,
                max(1, $targetConsider),
                $countConsider,
                $afterIngestScore,
                max(1, $maxIngestPerResume),
                null,
                max(1, $maxIngestPages),
                false,
            );
        } finally {
            $context->close();
        }
    }

    /**
     * @param callable|null $countConsider fn(string $resumeId): int
     * @param callable|null $afterIngestScore fn(string $resumeId, string $coreVacancyId, bool $forceRescore=false): bool isConsider
     * @param callable|null $onResumeProgress fn(array $meta): void
     *
     * @return array{
     *   resume_id: string,
     *   search_run_id: string|null,
     *   requested: int,
     *   serp_cards: int,
     *   skipped_known: int,
     *   skipped_old: int,
     *   ingested: int,
     *   created: int,
     *   updated: int,
     *   unchanged: int,
     *   failed: int,
     *   scored: int,
     *   consider: int,
     *   target_consider: int,
     *   skipped_enough_consider: bool,
     *   items: list<array<string, mixed>>
     * }
     */
    private function fetchOnPage(
        PageInterface $page,
        string $resumeId,
        int $targetConsider,
        ?callable $countConsider,
        ?callable $afterIngestScore,
        int $maxIngest,
        ?callable $onResumeProgress = null,
        int $maxIngestPages = self::DEFAULT_MAX_INGEST_PAGES,
        bool $fullCoverage = false,
    ): array {
        $scoreInline = $afterIngestScore !== null;
        $consider = $countConsider !== null ? max(0, (int) $countConsider($resumeId)) : 0;
        $startedAt = gmdate('c');

        $run = $this->core->startResumeSuitableRun($resumeId);
        $runId = isset($run['id']) ? (string) $run['id'] : '';
        if ($runId === '') {
            throw new CoreException('Core SearchRun id missing after start');
        }

        // Уже есть в Core — не качаем detail снова. SERP-only / terminal_error — можно докачать.
        // bot-wall в очереди rehydrate — тоже не в exclude.
        /** @var array<string, true> $rehydrateIds */
        $rehydrateIds = $this->rehydrate?->externalIdSet() ?? [];
        /** @var array<string, true> $exclude */
        $exclude = [];
        foreach ($this->hydratedKnown as $ext => $_true) {
            $ext = trim((string) $ext);
            if ($ext === '' || isset($rehydrateIds[$ext])) {
                continue;
            }
            $exclude[$ext] = true;
        }

        $items = [];
        $ingested = 0;
        $failed = 0;
        $scored = 0;
        $skippedOld = 0;
        $skippedKnown = 0;
        $serpCards = 0;
        $created = 0;
        $updated = 0;
        $unchanged = 0;
        $seen = 0;
        $status = 'failed';
        // Один раз за run: снять bot-wall (клик/auto/TG), иначе весь SERP = failed.
        $botWallUnlockTried = false;
        // Ingest: до N стр. Full: дальше ids-only до hh_total. Shallow: только хвост страниц.
        $maxIngestPages = max(1, $maxIngestPages);
        $maxCoveragePages = $fullCoverage
            ? self::FULL_COVERAGE_MAX_PAGES
            : $maxIngestPages;
        $ingestCap = $scoreInline ? $maxIngest : $targetConsider;
        $hhTotal = null;
        $inDb = 0;
        $idsOnly = false;

        try {
            for ($serpPage = 0; $serpPage < $maxCoveragePages; $serpPage++) {
                if (!$idsOnly && ($ingested >= $ingestCap || $serpPage >= $maxIngestPages)) {
                    $idsOnly = true;
                }
                // Shallow: не тащим весь suitable ради N/M — только свежие страницы.
                if ($idsOnly && !$fullCoverage) {
                    break;
                }
                if (
                    $idsOnly
                    && $hhTotal !== null
                    && $serpCards >= $hhTotal
                ) {
                    break;
                }

                $pageResult = $this->pages->readSuitableSerpPage($page, $resumeId, $serpPage);
                $pageCards = $pageResult['items'];
                if ($serpPage === 0 && $pageResult['total'] !== null) {
                    // Suitable на резюме — тысячи, не ~800k «всего HH» от кривого парсера.
                    $parsedTotal = $pageResult['total'];
                    $hhTotal = $parsedTotal > 50_000 ? null : $parsedTotal;
                }
                if ($pageCards === []) {
                    break;
                }
                // Без достоверного total не гоняем ids-only до 40 стр (мусорный coverage + чужой SERP).
                if ($idsOnly && $hhTotal === null) {
                    break;
                }

                if (!$idsOnly) {
                    $this->rememberKnownInCoreBatch(array_map(
                        static fn (VacancyCard $c): string => trim($c->externalId),
                        $pageCards,
                    ));
                    foreach ($pageCards as $card) {
                        $id = trim($card->externalId);
                        if ($id === '' || isset($rehydrateIds[$id]) || !isset($this->hydratedKnown[$id])) {
                            continue;
                        }
                        $exclude[$id] = true;
                    }
                }

                $consecutiveOld = 0;
                foreach ($pageCards as $card) {
                    $serpCards++;
                    $id = trim($card->externalId);
                    if ($id === '') {
                        continue;
                    }

                    // В базе на *это* резюме (owner) — без двойного счёта PHP+PM+TPM.
                    if (isset($this->hydratedKnown[$id]) && $this->ownedByResume($resumeId, $id)) {
                        $inDb++;
                    }

                    if ($idsOnly) {
                        continue;
                    }

                    if ($ingested >= $ingestCap) {
                        $idsOnly = true;
                        continue;
                    }
                    if (isset($exclude[$id])) {
                        // Уже в Core (любое резюме) — detail не качаем, но peer/owner/run item нужны.
                        $this->registerKnownSerpHit($runId, $resumeId, $card);
                        $skippedKnown++;
                        if ($onResumeProgress !== null && ($skippedKnown % 25) === 0) {
                            $onResumeProgress([
                                'phase' => 'progress',
                                'resume_id' => $resumeId,
                                'consider' => $consider,
                                'target_consider' => $targetConsider,
                                'ingested' => $ingested,
                                'skipped_known' => $skippedKnown,
                                'serp_cards' => $serpCards,
                            ]);
                        }
                        continue;
                    }
                    $exclude[$id] = true;
                    $seen++;

                    try {
                        $detail = null;
                        for ($wallAttempt = 0; $wallAttempt < 2; $wallAttempt++) {
                            try {
                                $detail = $this->pages->readVacancyDetail($page, $card);
                                break;
                            } catch (\Throwable $wallEx) {
                                if (!str_contains($wallEx->getMessage(), 'captcha_or_action_required')) {
                                    throw $wallEx;
                                }
                                $this->rehydrate?->rememberMany([$card->externalId]);
                                if ($botWallUnlockTried || $wallAttempt === 1) {
                                    throw $wallEx;
                                }
                                $botWallUnlockTried = true;
                                if ($onResumeProgress !== null) {
                                    $onResumeProgress([
                                        'phase' => 'progress',
                                        'resume_id' => $resumeId,
                                        'consider' => $consider,
                                        'target_consider' => $targetConsider,
                                        'ingested' => $ingested,
                                        'message' => 'Bot-wall — снимаю капчу…',
                                    ]);
                                }
                                if (!$this->pages->clearBotWallIfPresent($page, 'vacancies ' . $id)) {
                                    throw $wallEx;
                                }
                                usleep(1_200_000);
                            }
                        }
                        if ($detail === null) {
                            throw new \RuntimeException('captcha_or_action_required');
                        }
                        if (
                            $detail->publishedAt !== null
                            && !VacancyPublishedAt::isFresh($detail->publishedAt, $this->maxAgeDays)
                        ) {
                            $skippedOld++;
                            // URL с order_by=publication_time: несколько старых подряд → ниже только старше.
                            // Не рвём на первой (на relevance/сбоях HH иначе теряем свежие ниже).
                            $consecutiveOld++;
                            if ($consecutiveOld >= 3) {
                                // Ingest стоп; остаток страницы и дальше — только покрытие N/M.
                                $idsOnly = true;
                            }
                            continue;
                        }
                        $consecutiveOld = 0;

                        $forceRescore = isset($rehydrateIds[$id]);
                        $result = $this->core->ingestVacancy($detail->toIngestPayload());
                        $outcome = isset($result['outcome']) && is_string($result['outcome'])
                            ? $result['outcome']
                            : 'unchanged';
                        match ($outcome) {
                            'created' => $created++,
                            'updated' => $updated++,
                            default => $unchanged++,
                        };
                        $coreId = null;
                        if (isset($result['vacancy']) && is_array($result['vacancy']) && isset($result['vacancy']['id'])) {
                            $coreId = (string) $result['vacancy']['id'];
                        }
                        $this->core->addSearchRunItem(
                            $runId,
                            $detail->externalId,
                            $this->mapRunOutcome($outcome),
                            $coreId,
                            $coreId !== null ? 'hydrated' : null,
                            [
                                'title' => $detail->title,
                                'company_name' => $detail->companyName,
                                'company_external_id' => $detail->companyExternalId,
                                'url' => $detail->url,
                                'published_at' => $detail->publishedAt?->format('Y-m-d'),
                            ],
                        );
                        $this->notePeerAndAssign($resumeId, $detail);
                        if ($forceRescore && !HhBotWall::looksLike($detail->title, $detail->description)) {
                            $this->rehydrate?->forget($detail->externalId);
                            unset($rehydrateIds[$id]);
                        }
                        $row = $this->itemRow($detail, $outcome, $coreId, null);
                        $ingested++;
                        $this->hydratedKnown[$id] = true;
                        if ($coreId !== null && $coreId !== '') {
                            $this->hydratedKnownCoreIds[$id] = $coreId;
                        }
                        if ($this->ownedByResume($resumeId, $id)) {
                            $inDb++;
                        }

                        if ($scoreInline && $coreId !== null && $coreId !== '') {
                            if ($onResumeProgress !== null) {
                                $onResumeProgress([
                                    'phase' => 'score',
                                    'resume_id' => $resumeId,
                                    'consider' => $consider,
                                    'target_consider' => $targetConsider,
                                    'ingested' => $ingested,
                                    'core_id' => $coreId,
                                ]);
                            }
                            $isConsider = (bool) $afterIngestScore($resumeId, $coreId, $forceRescore);
                            $scored++;
                            if ($isConsider) {
                                $consider++;
                            }
                            $row['verdict_consider'] = $isConsider;
                        }

                        $items[] = $row;

                        if ($onResumeProgress !== null) {
                            $onResumeProgress([
                                'phase' => 'progress',
                                'resume_id' => $resumeId,
                                'consider' => $consider,
                                'target_consider' => $targetConsider,
                                'ingested' => $ingested,
                                'scored' => $scored,
                            ]);
                        }
                    } catch (CoreException $e) {
                        $failed++;
                        try {
                            $this->core->addSearchRunItem(
                                $runId,
                                $card->externalId,
                                'error',
                                null,
                                null,
                                ['title' => $card->title, 'error' => $e->getMessage()],
                            );
                        } catch (CoreException) {
                            // item уже мог не записаться — не роняем весь run
                        }
                        $items[] = $this->itemRowFromCard($card, 'error', null, $e->getMessage());
                    } catch (\Throwable $e) {
                        $failed++;
                        if (str_contains($e->getMessage(), 'captcha_or_action_required')) {
                            // Уже known/poisoned или снова капча — оставить в очереди на перекачку.
                            $this->rehydrate?->rememberMany([$card->externalId]);
                        }
                        try {
                            $this->core->addSearchRunItem(
                                $runId,
                                $card->externalId,
                                'error',
                                null,
                                null,
                                ['title' => $card->title, 'error' => $e->getMessage()],
                            );
                        } catch (CoreException) {
                        }
                        $items[] = $this->itemRowFromCard($card, 'error', null, $e->getMessage());
                    }
                }

            }

            $status = $failed === 0 ? 'success' : ($ingested > 0 ? 'partial' : 'failed');
            $this->core->finalizeSearchRun($runId, $status, $hhTotal ?? $seen);
        } catch (\Throwable $e) {
            $status = $ingested > 0 ? 'partial' : 'failed';
            try {
                $this->core->finalizeSearchRun($runId, $status, $hhTotal ?? $seen);
            } catch (CoreException) {
            }
            $this->persistRunStats(
                $runId,
                $resumeId,
                $startedAt,
                $status,
                $serpCards,
                $skippedKnown,
                $skippedOld,
                $ingested,
                $created,
                $updated,
                $unchanged,
                $failed,
                $scored,
                $hhTotal,
                $inDb,
            );
            throw $e;
        }

        $this->persistRunStats(
            $runId,
            $resumeId,
            $startedAt,
            $status,
            $serpCards,
            $skippedKnown,
            $skippedOld,
            $ingested,
            $created,
            $updated,
            $unchanged,
            $failed,
            $scored,
            $hhTotal,
            $inDb,
        );

        return [
            'resume_id' => $resumeId,
            'search_run_id' => $runId,
            'requested' => $seen,
            'serp_cards' => $serpCards,
            'hh_total' => $hhTotal,
            'in_db' => $inDb,
            'skipped_known' => $skippedKnown,
            'skipped_old' => $skippedOld,
            'ingested' => $ingested,
            'created' => $created,
            'updated' => $updated,
            'unchanged' => $unchanged,
            'failed' => $failed,
            'scored' => $scored,
            'consider' => $consider,
            'target_consider' => $targetConsider,
            'skipped_enough_consider' => false,
            'items' => $items,
        ];
    }

    private function persistRunStats(
        string $runId,
        string $resumeId,
        string $startedAt,
        string $status,
        int $serpCards,
        int $skippedKnown,
        int $skippedOld,
        int $ingested,
        int $created,
        int $updated,
        int $unchanged,
        int $failed,
        int $scored,
        ?int $hhTotal = null,
        int $inDb = 0,
    ): void {
        if ($this->runStats === null || $runId === '') {
            return;
        }
        $this->runStats->remember([
            'search_run_id' => $runId,
            'resume_id' => $resumeId,
            'resume_title' => $this->resumeTitles[$resumeId] ?? '',
            'started_at' => $startedAt,
            'finished_at' => gmdate('c'),
            'status' => $status,
            'serp_cards' => $serpCards,
            'hh_total' => $hhTotal,
            'in_db' => $inDb,
            'skipped_known' => $skippedKnown,
            'skipped_old' => $skippedOld,
            'ingested' => $ingested,
            'created' => $created,
            'updated' => $updated,
            'unchanged' => $unchanged,
            'failed' => $failed,
            'scored' => $scored,
        ]);
    }

    /** Peers для assign + hydratedKnown для exclude (только с Core vacancy_id). */
    private function loadPeerState(): void
    {
        $this->peerIndex = [];
        $this->hydratedKnown = [];
        $this->hydratedKnownCoreIds = [];
        if ($this->assignOwner === null) {
            return;
        }
        $rich = $this->assignOwner->peerIndexRichFromCore();
        foreach ($rich as $ext => $meta) {
            $ext = trim((string) $ext);
            if ($ext === '' || !is_array($meta)) {
                continue;
            }
            $peers = [];
            foreach (is_array($meta['peers'] ?? null) ? $meta['peers'] : [] as $p) {
                $p = trim((string) $p);
                if ($p !== '') {
                    $peers[] = $p;
                }
            }
            $this->peerIndex[$ext] = $peers;
            $coreId = trim((string) ($meta['core_id'] ?? ''));
            if ($coreId !== '') {
                $this->hydratedKnown[$ext] = true;
                $this->hydratedKnownCoreIds[$ext] = $coreId;
            }
        }
    }

    /** Owner этого резюме (или ещё без owner — тогда считаем за текущее, один раз при ingest). */
    private function ownedByResume(string $resumeId, string $externalId): bool
    {
        if ($this->owners === null) {
            return true;
        }
        $row = $this->owners->get($externalId);
        if ($row === null) {
            return false;
        }

        return trim((string) ($row['resume_id'] ?? '')) === $resumeId;
    }

    /**
     * Batch lookup Core по HH id со страницы SERP — уже есть → не качать detail.
     *
     * @param list<string> $externalIds
     */
    private function rememberKnownInCoreBatch(array $externalIds): void
    {
        $need = [];
        foreach ($externalIds as $externalId) {
            $externalId = trim((string) $externalId);
            if ($externalId === '' || isset($this->hydratedKnown[$externalId])) {
                continue;
            }
            $need[] = $externalId;
        }
        if ($need === []) {
            return;
        }
        try {
            $map = $this->core->lookupVacancyIdsByExternalIds($need);
        } catch (CoreException) {
            return;
        }
        foreach ($need as $externalId) {
            $coreId = trim((string) ($map[$externalId] ?? ''));
            if ($coreId === '') {
                continue;
            }
            $this->hydratedKnown[$externalId] = true;
            $this->hydratedKnownCoreIds[$externalId] = $coreId;
        }
    }

    /**
     * Вакансия уже в Core: без Playwright detail — только discovery + owner/rules.
     */
    private function registerKnownSerpHit(string $runId, string $resumeId, VacancyCard $card): void
    {
        $ext = trim($card->externalId);
        if ($ext === '') {
            return;
        }
        $coreId = trim((string) ($this->hydratedKnownCoreIds[$ext] ?? ''));
        if ($runId !== '') {
            try {
                $this->core->addSearchRunItem(
                    $runId,
                    $ext,
                    'unchanged',
                    $coreId !== '' ? $coreId : null,
                    $coreId !== '' ? 'hydrated' : null,
                    [
                        'title' => $card->title,
                        'company_name' => $card->companyName,
                        'company_external_id' => $card->companyExternalId,
                        'url' => $card->url,
                    ],
                );
            } catch (CoreException) {
                // discovery уже мог быть — не роняем run
            }
        }
        $this->notePeerAndAssignCard($resumeId, $card, $coreId);
    }

    private function notePeerAndAssign(string $resumeId, VacancyDetail $detail): void
    {
        $this->notePeerAndAssignMeta(
            $resumeId,
            trim($detail->externalId),
            [
                'title' => $detail->title,
                'company_name' => $detail->companyName,
                'url' => $detail->url,
                'description' => $detail->description,
            ],
        );
    }

    private function notePeerAndAssignCard(string $resumeId, VacancyCard $card, string $coreId = ''): void
    {
        $meta = [
            'title' => $card->title,
            'company_name' => $card->companyName,
            'url' => $card->url,
            'description' => null,
        ];
        if ($coreId !== '') {
            $meta['core_id'] = $coreId;
        }
        $this->notePeerAndAssignMeta($resumeId, trim($card->externalId), $meta);
    }

    /**
     * @param array{title?: string, company_name?: string, url?: string, description?: string|null, core_id?: string} $vacancy
     */
    private function notePeerAndAssignMeta(string $resumeId, string $ext, array $vacancy): void
    {
        if ($ext === '') {
            return;
        }
        $peers = $this->peerIndex[$ext] ?? [];
        if (!in_array($resumeId, $peers, true)) {
            $peers[] = $resumeId;
        }
        $this->peerIndex[$ext] = array_values(array_unique($peers));

        if ($this->assignOwner === null) {
            return;
        }

        $this->assignOwner->assign(
            $ext,
            $this->peerIndex[$ext],
            $vacancy,
            $this->resumeTitles,
        );
    }

    /**
     * @param list<array{external_id?: string, title?: string}> $resumes
     *
     * @return array<string, string>
     */
    private function normalizeResumeTitles(array $resumes): array
    {
        $out = $this->resumeTitles;
        foreach ($resumes as $resume) {
            $id = trim((string) ($resume['external_id'] ?? ''));
            if ($id === '') {
                continue;
            }
            $out[$id] = trim((string) ($resume['title'] ?? $out[$id] ?? ''));
        }

        return $out;
    }

    /** @param array<string, string> $titles */
    public function withResumeTitles(array $titles): void
    {
        foreach ($titles as $id => $title) {
            $id = trim((string) $id);
            if ($id === '') {
                continue;
            }
            $this->resumeTitles[$id] = trim((string) $title);
        }
    }

    private function mapRunOutcome(string $outcome): string
    {
        return match ($outcome) {
            'created' => 'created',
            'updated' => 'updated',
            'unchanged' => 'unchanged',
            default => 'unchanged',
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function itemRow(VacancyDetail $detail, string $outcome, ?string $coreId, ?string $error): array
    {
        return [
            'external_id' => $detail->externalId,
            'title' => $detail->title,
            'url' => $detail->url,
            'company_name' => $detail->companyName,
            'description' => $detail->description,
            'key_skills' => $detail->keySkills,
            'salary_text' => $detail->salaryText,
            'area_text' => $detail->areaText,
            'outcome' => $outcome,
            'core_id' => $coreId,
            'error' => $error,
            'has_description' => $detail->description !== null && $detail->description !== '',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function itemRowFromCard(VacancyCard $card, string $outcome, ?string $coreId, ?string $error): array
    {
        return [
            'external_id' => $card->externalId,
            'title' => $card->title,
            'url' => $card->url,
            'company_name' => $card->companyName,
            'outcome' => $outcome,
            'core_id' => $coreId,
            'error' => $error,
            'description' => null,
            'key_skills' => [],
            'salary_text' => $card->salaryText,
            'area_text' => $card->areaText,
            'has_description' => false,
        ];
    }
}
