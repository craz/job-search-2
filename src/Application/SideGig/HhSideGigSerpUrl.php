<?php
declare(strict_types=1);

namespace JobSearch\Application\SideGig;

use JobSearch\Domain\Applicant\ApplicantPages;
use JobSearch\Domain\SideGig\SideGigQuery;

/**
 * Сборка URL keyword-SERP HH для подработок (employment_form / work_format).
 * Без ?resume= — это не suitable.
 */
final class HhSideGigSerpUrl
{
    public static function build(SideGigQuery $query): string
    {
        $params = [];
        $text = trim($query->text);
        if ($text !== '') {
            $params[] = 'text=' . rawurlencode($text);
        }
        foreach ($query->employmentForms as $form) {
            $form = strtoupper(trim($form));
            if ($form !== '') {
                $params[] = 'employment_form=' . rawurlencode($form);
            }
        }
        foreach ($query->workFormats as $fmt) {
            $fmt = strtoupper(trim($fmt));
            if ($fmt !== '') {
                $params[] = 'work_format=' . rawurlencode($fmt);
            }
        }
        $order = trim($query->orderBy);
        if ($order !== '') {
            $params[] = 'order_by=' . rawurlencode($order);
        }
        $params[] = 'items_on_page=' . max(1, min(100, $query->itemsOnPage));
        if ($query->area !== null && $query->area !== '') {
            $params[] = 'area=' . rawurlencode($query->area);
        }
        if ($query->salary !== null && $query->salary > 0) {
            $params[] = 'salary=' . $query->salary;
        }
        if ($query->periodDays !== null && $query->periodDays > 0) {
            $params[] = 'period=' . $query->periodDays;
        }
        if ($query->page > 0) {
            $params[] = 'page=' . $query->page;
        }

        return ApplicantPages::VACANCY_SERP_BASE . '?' . implode('&', $params);
    }
}
