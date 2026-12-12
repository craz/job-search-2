<?php
declare(strict_types=1);

namespace JobSearch\Application\SideGig;

use JobSearch\Domain\Applicant\ApplicantPages;
use JobSearch\Domain\Browser\BrowserGateway;
use JobSearch\Domain\Core\CoreApi;
use JobSearch\Domain\SideGig\SideGigOfferStatus;
use JobSearch\Infrastructure\SideGig\HhSideGigSource;

/**
 * Поиск подработок HH по профилю → Core ingest (upsert) + overlay sidegigs_offers.
 * Без SearchRun resume_suitable и без AssignVacancyResume.
 */
final class FetchSideGigs
{
    public function __construct(
        private readonly BrowserGateway $browser,
        private readonly ApplicantPages $pages,
        private readonly HhSideGigSource $source,
        private readonly CoreApi $core,
        private readonly SideGigOfferStore $offers,
        private readonly SideGigProfileCatalog $profiles,
        private readonly SideGigSalaryFacts $salaryFacts = new SideGigSalaryFacts(),
        private readonly HourlyRateCalculator $hourly = new HourlyRateCalculator(),
    ) {}

    /**
     * @param (callable(string): void)|null $onProgress
     *
     * @return array{
     *   ok: bool,
     *   message: string,
     *   profile_id: string,
     *   found: int,
     *   ingested: int,
     *   reused: int,
     *   failed: int,
     *   offers: list<array<string, mixed>>
     * }
     */
    public function fetch(string $storageStatePath, string $profileId, ?callable $onProgress = null): array
    {
        $profileId = trim($profileId);
        if ($profileId === '') {
            throw new \InvalidArgumentException('profile_id is empty');
        }
        if (!is_readable($storageStatePath)) {
            throw new \RuntimeException('login_required');
        }
        $profile = $this->profiles->get($profileId);
        if ($profile === null) {
            throw new \InvalidArgumentException('Unknown profile: ' . $profileId);
        }

        $maxPages = $this->profiles->maxPages($profileId);
        $maxIngest = $this->profiles->maxIngest($profileId);
        $context = $this->browser->openChromium($storageStatePath);
        $found = 0;
        $ingested = 0;
        $reused = 0;
        $failed = 0;
        /** @var list<array<string, mixed>> $saved */
        $saved = [];

        try {
            $page = $context->newPage();
            $this->pages->requireLoggedIn($page);
            if ($onProgress !== null) {
                $onProgress('Старт поиска профиля «' . (string) ($profile['title'] ?? $profileId) . '»…');
            }

            /** @var array<string, true> $seen */
            $seen = [];
            for ($serpPage = 0; $serpPage < $maxPages && ($ingested + $reused) < $maxIngest; $serpPage++) {
                $query = $this->profiles->queryFor($profileId, $serpPage);
                $batch = $this->source->searchPageOnPage($page, $query);
                $items = $batch['items'];
                if ($items === []) {
                    break;
                }
                foreach ($items as $card) {
                    if (($ingested + $reused) >= $maxIngest) {
                        break 2;
                    }
                    if (isset($seen[$card->externalId])) {
                        continue;
                    }
                    $seen[$card->externalId] = true;
                    $found++;
                    try {
                        $existing = $this->core->lookupVacancyIdsByExternalIds([$card->externalId]);
                        $coreId = is_string($existing[$card->externalId] ?? null)
                            ? trim((string) $existing[$card->externalId])
                            : '';
                        $detail = null;
                        $prev = $this->offers->get(HhSideGigSource::SOURCE_ID, $card->externalId);
                        if ($coreId === '') {
                            $detail = $this->source->fetchDetailOnPage($page, $card->externalId, $card);
                            $ingest = $this->core->ingestVacancy($detail->toIngestPayload());
                            $vacancy = is_array($ingest['vacancy'] ?? null) ? $ingest['vacancy'] : [];
                            $coreId = trim((string) ($vacancy['id'] ?? ''));
                            $ingested++;
                        } else {
                            $reused++;
                            // Detail только если в overlay ещё нет описания.
                            if ($prev === null || trim((string) ($prev['description'] ?? '')) === '') {
                                try {
                                    $detail = $this->source->fetchDetailOnPage($page, $card->externalId, $card);
                                } catch (\Throwable) {
                                    $detail = null;
                                }
                            }
                        }

                        $salaryText = $detail?->salaryText ?? $card->salaryText;
                        $facts = $this->salaryFacts->parse($salaryText);
                        $hourly = $this->hourly->calculate(
                            $facts['budget_from'],
                            $facts['budget_to'],
                            $facts['currency'],
                            $facts['pay_period'],
                            null,
                        );

                        $offer = [
                            'source' => HhSideGigSource::SOURCE_ID,
                            'external_id' => $card->externalId,
                            'core_vacancy_id' => $coreId,
                            'profile_id' => $profileId,
                            'profile_title' => (string) ($profile['title'] ?? $profileId),
                            'title' => $detail?->title ?? $card->title,
                            'employer' => $detail?->companyName ?? $card->employerName,
                            'description' => $detail?->descriptionForIngest()
                                ?? (is_array($prev) ? (string) ($prev['description'] ?? '') : ''),
                            'url' => $card->url,
                            'employment_form' => $query->employmentForms,
                            'work_format' => $query->workFormats,
                            'employment_text' => $detail?->employmentText,
                            'work_format_text' => $detail?->workFormatText,
                            'budget_from' => $facts['budget_from'],
                            'budget_to' => $facts['budget_to'],
                            'currency' => $facts['currency'],
                            'pay_period' => $facts['pay_period'],
                            'tax' => $facts['tax'],
                            'salary_text' => $salaryText,
                            'effort_hours' => null,
                            'duration' => null,
                            'first_pay_at' => null,
                            'compatibility' => null,
                            'published_at' => $detail?->publishedAt?->format('c'),
                            'hourly_rate' => $hourly['hourly_rate'],
                            'hourly_rate_meta' => $hourly,
                            'status' => SideGigOfferStatus::FOUND,
                            'contour' => 'sidegig',
                            'area_text' => $detail?->areaText ?? $card->areaText,
                        ];
                        $this->offers->upsert($offer);
                        $saved[] = $offer;
                        if ($onProgress !== null) {
                            $onProgress(sprintf(
                                '%s · %s (%s)',
                                $card->externalId,
                                $card->title,
                                $coreId !== '' && $detail === null ? 'reuse' : 'ingest',
                            ));
                        }
                    } catch (\Throwable $e) {
                        $failed++;
                        if ($onProgress !== null) {
                            $onProgress('Ошибка ' . $card->externalId . ': ' . $e->getMessage());
                        }
                    }
                }
            }
        } finally {
            try {
                $context->close();
            } catch (\Throwable) {
            }
        }

        return [
            'ok' => $failed === 0 || ($ingested + $reused) > 0,
            'message' => sprintf(
                'Профиль %s: найдено %d, ingest %d, reuse %d, ошибок %d.',
                $profileId,
                $found,
                $ingested,
                $reused,
                $failed,
            ),
            'profile_id' => $profileId,
            'found' => $found,
            'ingested' => $ingested,
            'reused' => $reused,
            'failed' => $failed,
            'offers' => $saved,
        ];
    }
}
