<?php
declare(strict_types=1);

namespace JobSearch\Domain\SideGig;

/**
 * Параметры keyword-поиска подработок (независимы от источника).
 */
final class SideGigQuery
{
    /**
     * @param list<string> $employmentForms
     * @param list<string> $workFormats
     */
    public function __construct(
        public readonly string $text,
        public readonly array $employmentForms = ['PROJECT', 'PART'],
        public readonly array $workFormats = ['REMOTE'],
        public readonly string $orderBy = 'publication_time',
        public readonly int $itemsOnPage = 50,
        public readonly int $page = 0,
        public readonly ?string $area = null,
        public readonly ?int $salary = null,
        public readonly ?int $periodDays = null,
        public readonly string $profileId = '',
    ) {}
}
