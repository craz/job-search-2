<?php
declare(strict_types=1);

namespace JobSearch\Application\SideGig;

use JobSearch\Domain\SideGig\SideGigOfferStatus;

/**
 * Смена статуса воронки + поля договорённости/оплаты.
 */
final class UpdateSideGigStatus
{
    public function __construct(private readonly SideGigOfferStore $offers) {}

    public function update(
        string $source,
        string $externalId,
        string $status,
        ?float $agreedAmount = null,
        ?string $expectedPayAt = null,
        ?string $paidAt = null,
    ): bool {
        $status = SideGigOfferStatus::normalize($status);

        return $this->offers->setStatus($source, $externalId, $status, $agreedAmount, $expectedPayAt, $paidAt);
    }
}
