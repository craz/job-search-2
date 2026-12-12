<?php
declare(strict_types=1);

namespace JobSearch\Application\SideGig;

/**
 * Парсинг фактов оплаты из salary_text HH без выдумок.
 */
final class SideGigSalaryFacts
{
    /**
     * @return array{
     *   budget_from: float|null,
     *   budget_to: float|null,
     *   currency: string|null,
     *   pay_period: string|null,
     *   tax: string|null
     * }
     */
    public function parse(?string $salaryText): array
    {
        $text = trim((string) $salaryText);
        if ($text === '') {
            return [
                'budget_from' => null,
                'budget_to' => null,
                'currency' => null,
                'pay_period' => null,
                'tax' => null,
            ];
        }

        $currency = null;
        if (preg_match('/\$|USD/ui', $text)) {
            $currency = 'USD';
        } elseif (preg_match('/€|EUR/ui', $text)) {
            $currency = 'EUR';
        } elseif (preg_match('/₽|руб|RUR|RUB/ui', $text)) {
            $currency = 'RUB';
        }

        $payPeriod = null;
        if (preg_match('/за\s*час|\/\s*час|в\s*час|hourly/ui', $text)) {
            $payPeriod = 'hour';
        } elseif (preg_match('/за\s*день|\/\s*день|в\s*день|daily/ui', $text)) {
            $payPeriod = 'day';
        } elseif (preg_match('/за\s*месяц|\/\s*мес|в\s*месяц|monthly/ui', $text)) {
            $payPeriod = 'month';
        } elseif (preg_match('/за\s*проект|project/ui', $text)) {
            $payPeriod = 'project';
        }

        $tax = null;
        if (preg_match('/на\s*руки|net|после\s*налог/ui', $text)) {
            $tax = 'net';
        } elseif (preg_match('/до\s*вычета|gross|до\s*налог/ui', $text)) {
            $tax = 'gross';
        }

        $normalized = str_replace(["\xc2\xa0", ' '], '', $text);
        $normalized = str_replace(',', '.', $normalized);
        $from = null;
        $to = null;
        if (preg_match('/от(\d+(?:\.\d+)?)до(\d+(?:\.\d+)?)/ui', $normalized, $m)) {
            $from = (float) $m[1];
            $to = (float) $m[2];
        } elseif (preg_match('/(\d+(?:\.\d+)?)[–—\-](\d+(?:\.\d+)?)/u', $normalized, $m)) {
            $from = (float) $m[1];
            $to = (float) $m[2];
        } elseif (preg_match('/от(\d+(?:\.\d+)?)/ui', $normalized, $m)) {
            $from = (float) $m[1];
        } elseif (preg_match('/до(\d+(?:\.\d+)?)/ui', $normalized, $m)) {
            $to = (float) $m[1];
        } elseif (preg_match('/(\d+(?:\.\d+)?)/u', $normalized, $m)) {
            $n = (float) $m[1];
            if ($n > 0) {
                $from = $n;
                $to = $n;
            }
        }

        return [
            'budget_from' => $from,
            'budget_to' => $to,
            'currency' => $currency,
            'pay_period' => $payPeriod,
            'tax' => $tax,
        ];
    }
}
