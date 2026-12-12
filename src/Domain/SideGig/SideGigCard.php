<?php
declare(strict_types=1);

namespace JobSearch\Domain\SideGig;

/**
 * Карточка SERP подработки (без полного описания).
 */
final class SideGigCard
{
    public function __construct(
        public readonly string $source,
        public readonly string $externalId,
        public readonly string $title,
        public readonly string $url,
        public readonly string $employerName,
        public readonly ?string $salaryText = null,
        public readonly ?string $areaText = null,
        public readonly ?string $publishedAt = null,
    ) {}
}
