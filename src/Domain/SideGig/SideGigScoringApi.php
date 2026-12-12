<?php
declare(strict_types=1);

namespace JobSearch\Domain\SideGig;

/**
 * Независимая оценка подработок (не ScoringApi основного контура).
 */
interface SideGigScoringApi
{
    /**
     * @param array<string, mixed> $offer
     *
     * @return array<string, mixed> assessment payload
     */
    public function scoreOffer(array $offer): array;
}
