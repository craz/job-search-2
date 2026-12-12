<?php
declare(strict_types=1);

namespace JobSearch\Domain\SideGig;

use JobSearch\Domain\Browser\BrowserGateway;
use JobSearch\Domain\Vacancy\VacancyDetail;

/**
 * Порт поставщика предложений (HH сейчас; FL/Workspace позже).
 */
interface SideGigSource
{
    public function sourceId(): string;

    /**
     * Карточки одной страницы поиска.
     *
     * @return array{items: list<SideGigCard>, total: int|null}
     */
    public function searchPage(BrowserGateway $browser, string $storageStatePath, SideGigQuery $query): array;

    /** Полное описание по внешнему id (для HH — detail scrape). */
    public function fetchDetail(BrowserGateway $browser, string $storageStatePath, string $externalId): VacancyDetail;
}
