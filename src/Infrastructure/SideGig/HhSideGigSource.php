<?php
declare(strict_types=1);

namespace JobSearch\Infrastructure\SideGig;

use JobSearch\Application\SideGig\HhSideGigSerpUrl;
use JobSearch\Domain\Applicant\ApplicantPages;
use JobSearch\Domain\Browser\BrowserGateway;
use JobSearch\Domain\SideGig\SideGigCard;
use JobSearch\Domain\SideGig\SideGigQuery;
use JobSearch\Domain\SideGig\SideGigSource;
use JobSearch\Domain\Vacancy\VacancyCard;
use JobSearch\Domain\Vacancy\VacancyDetail;

/**
 * HH-адаптер подработок: keyword SERP + detail scrape через Playwright.
 */
final class HhSideGigSource implements SideGigSource
{
    public const SOURCE_ID = 'hh';

    public function __construct(private readonly ApplicantPages $pages) {}

    public function sourceId(): string
    {
        return self::SOURCE_ID;
    }

    public function searchPage(BrowserGateway $browser, string $storageStatePath, SideGigQuery $query): array
    {
        // Браузер открывает вызывающий use case один раз; здесь — только URL+парс на уже открытой page.
        throw new \LogicException('Use searchPageOnPage() with an open Playwright page');
    }

    /**
     * @return array{items: list<SideGigCard>, total: int|null}
     */
    public function searchPageOnPage(\Playwright\Page\PageInterface $page, SideGigQuery $query): array
    {
        $url = HhSideGigSerpUrl::build($query);
        $raw = $this->pages->readKeywordSerpPage($page, $url);
        $items = [];
        foreach ($raw['items'] as $card) {
            if (!$card instanceof VacancyCard) {
                continue;
            }
            $items[] = new SideGigCard(
                source: self::SOURCE_ID,
                externalId: $card->externalId,
                title: $card->title,
                url: $card->url,
                employerName: $card->companyName,
                salaryText: $card->salaryText,
                areaText: $card->areaText,
            );
        }

        return ['items' => $items, 'total' => $raw['total']];
    }

    public function fetchDetail(BrowserGateway $browser, string $storageStatePath, string $externalId): VacancyDetail
    {
        throw new \LogicException('Use fetchDetailOnPage() with an open Playwright page');
    }

    public function fetchDetailOnPage(\Playwright\Page\PageInterface $page, string $externalId, ?SideGigCard $card = null): VacancyDetail
    {
        $externalId = trim($externalId);
        $vacCard = new VacancyCard(
            externalId: $externalId,
            title: $card?->title ?? $externalId,
            url: $card?->url ?? ('https://hh.ru/vacancy/' . $externalId),
            companyName: $card?->employerName ?? 'Неизвестный работодатель',
            companyExternalId: 'name:unknown',
            salaryText: $card?->salaryText,
            areaText: $card?->areaText,
        );

        return $this->pages->readVacancyDetail($page, $vacCard);
    }
}
