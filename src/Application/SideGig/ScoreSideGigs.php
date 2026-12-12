<?php
declare(strict_types=1);

namespace JobSearch\Application\SideGig;

use JobSearch\Domain\SideGig\SideGigOfferStatus;
use JobSearch\Domain\SideGig\SideGigScoringApi;

/**
 * Оценка без DevAI-вердикта (нет оценки или только heuristic) → js2_cache.
 * force=true — переоценить и уже прошедшие DevAI.
 */
final class ScoreSideGigs
{
    public function __construct(
        private readonly SideGigOfferStore $offers,
        private readonly SideGigAssessmentStore $assessments,
        private readonly SideGigScoringApi $scoring,
    ) {}

    /**
     * @param (callable(int, int, string): void)|null $onProgress
     *
     * @return array{ok: bool, message: string, scored: int, failed: int}
     */
    public function scorePending(int $limit = 20, bool $force = false, ?callable $onProgress = null): array
    {
        $limit = max(1, min(100, $limit));
        $rows = $this->offers->list();
        $todo = [];
        foreach ($rows as $row) {
            $source = trim((string) ($row['source'] ?? ''));
            $ext = trim((string) ($row['external_id'] ?? ''));
            if ($source === '' || $ext === '') {
                continue;
            }
            $existing = $this->assessments->get($source, $ext);
            if (!$force && $existing !== null && !HeuristicSideGigScoring::isHeuristicAssessment($existing)) {
                continue;
            }
            $todo[] = $row;
            if (count($todo) >= $limit) {
                break;
            }
        }

        $scored = 0;
        $failed = 0;
        $total = count($todo);
        foreach ($todo as $i => $offer) {
            $source = (string) $offer['source'];
            $ext = (string) $offer['external_id'];
            if ($onProgress !== null) {
                $onProgress($i + 1, $total, $ext);
            }
            try {
                $assessment = $this->scoring->scoreOffer($offer);
                $this->assessments->put($assessment);
                $offer['status'] = SideGigOfferStatus::SCORED;
                $offer['recommendation'] = $assessment['recommendation'] ?? null;
                $this->offers->upsert($offer);
                if (HeuristicSideGigScoring::isHeuristicAssessment($assessment)) {
                    // DevAI снова упал в fallback — в очереди «Без оценки» остаётся.
                    $failed++;
                } else {
                    $scored++;
                }
            } catch (\Throwable $e) {
                $failed++;
                if ($onProgress !== null) {
                    $onProgress($i + 1, $total, $ext . ' ERR ' . $e->getMessage());
                }
            }
        }

        return [
            'ok' => $failed === 0 || $scored > 0,
            'message' => sprintf('Оценено %d, ошибок %d (из %d).', $scored, $failed, $total),
            'scored' => $scored,
            'failed' => $failed,
        ];
    }
}
