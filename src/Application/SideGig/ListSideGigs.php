<?php
declare(strict_types=1);

namespace JobSearch\Application\SideGig;

use JobSearch\Application\JobApplication\AppliedByVacancyStore;

/**
 * Список подработок для UI: фильтры, сортировка, already-applied.
 */
final class ListSideGigs
{
    public function __construct(
        private readonly SideGigOfferStore $offers,
        private readonly SideGigAssessmentStore $assessments,
        private readonly ?AppliedByVacancyStore $applied = null,
        private readonly SideGigProfileCatalog $profiles,
    ) {}

    /**
     * @return array{
     *   profiles: list<array{id: string, title: string, text: string}>,
     *   items: list<array<string, mixed>>,
     *   counts: array<string, int>,
     *   apply_send_enabled: bool
     * }
     */
    public function page(
        string $profileId = '',
        string $source = '',
        string $recommendation = '',
        string $status = '',
        string $sort = 'discovered',
    ): array {
        $appliedMap = $this->applied?->all() ?? [];
        $items = [];
        foreach ($this->offers->list() as $row) {
            $src = trim((string) ($row['source'] ?? ''));
            $ext = trim((string) ($row['external_id'] ?? ''));
            if ($profileId !== '' && trim((string) ($row['profile_id'] ?? '')) !== $profileId) {
                continue;
            }
            if ($source !== '' && $src !== $source) {
                continue;
            }
            if ($status !== '' && trim((string) ($row['status'] ?? '')) !== $status) {
                continue;
            }
            $assessment = $this->assessments->get($src, $ext);
            $needsDevAi = $assessment === null
                || HeuristicSideGigScoring::isHeuristicAssessment($assessment);
            $rec = strtoupper(trim((string) ($assessment['recommendation'] ?? $row['recommendation'] ?? '')));
            $wantRec = strtoupper(trim($recommendation));
            if ($wantRec === 'UNSCORED') {
                // Нет DevAI: пусто или только heuristic fallback.
                if (!$needsDevAi) {
                    continue;
                }
            } elseif ($wantRec !== '') {
                if ($needsDevAi || $rec !== $wantRec) {
                    continue;
                }
            }
            $already = isset($appliedMap[$ext]);
            $items[] = array_merge($row, [
                'assessment' => $assessment,
                'recommendation' => $rec !== '' ? $rec : null,
                'needs_devai' => $needsDevAi,
                'already_applied' => $already,
                'applied_meta' => $already ? $appliedMap[$ext] : null,
                'economic_attractiveness' => $assessment['economic_attractiveness'] ?? null,
                'pay_urgency' => $assessment['pay_urgency'] ?? null,
                'composite_score' => $assessment['composite_score'] ?? null,
            ]);
        }

        $items = $this->sortItems($items, $sort);
        $counts = [
            'total' => count($items),
            'apply' => 0,
            'maybe' => 0,
            'skip' => 0,
            'unscored' => 0,
            'already_applied' => 0,
        ];
        foreach ($items as $it) {
            if (!empty($it['needs_devai'])) {
                $counts['unscored']++;
            } else {
                $r = strtoupper((string) ($it['recommendation'] ?? ''));
                if ($r === 'APPLY') {
                    $counts['apply']++;
                } elseif ($r === 'MAYBE') {
                    $counts['maybe']++;
                } elseif ($r === 'SKIP') {
                    $counts['skip']++;
                } else {
                    $counts['unscored']++;
                }
            }
            if (!empty($it['already_applied'])) {
                $counts['already_applied']++;
            }
        }

        return [
            'profiles' => $this->profiles->list(),
            'items' => $items,
            'counts' => $counts,
            // До D7 (17.12.2026) отправка выключена — изоляция T02.9.
            'apply_send_enabled' => false,
            'filters' => [
                'profile' => $profileId,
                'source' => $source,
                'recommendation' => $recommendation,
                'status' => $status,
                'sort' => $sort,
            ],
        ];
    }

    /**
     * @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private function sortItems(array $items, string $sort): array
    {
        $sort = strtolower(trim($sort));
        usort($items, static function (array $a, array $b) use ($sort): int {
            if ($sort === 'economy') {
                return ((float) ($b['economic_attractiveness'] ?? $b['composite_score'] ?? 0))
                    <=> ((float) ($a['economic_attractiveness'] ?? $a['composite_score'] ?? 0));
            }
            if ($sort === 'pay_speed') {
                return ((float) ($b['pay_urgency'] ?? 0)) <=> ((float) ($a['pay_urgency'] ?? 0));
            }
            $ad = (string) ($a['discovered_at'] ?? $a['updated_at'] ?? '');
            $bd = (string) ($b['discovered_at'] ?? $b['updated_at'] ?? '');

            return $bd <=> $ad;
        });

        return $items;
    }
}
