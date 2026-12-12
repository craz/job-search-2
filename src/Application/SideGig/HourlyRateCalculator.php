<?php
declare(strict_types=1);

namespace JobSearch\Application\SideGig;

/**
 * Детерминированный расчёт часовой ставки при сопоставимых budget + hours.
 */
final class HourlyRateCalculator
{
    /**
     * @return array{hourly_rate: float|null, method: string, notes: list<string>}
     */
    public function calculate(
        ?float $budgetFrom,
        ?float $budgetTo,
        ?string $currency,
        ?string $payPeriod,
        ?float $effortHours,
    ): array {
        $notes = [];
        $currency = $currency !== null ? strtoupper(trim($currency)) : null;
        $payPeriod = $payPeriod !== null ? strtolower(trim($payPeriod)) : null;

        $amount = null;
        if ($budgetFrom !== null && $budgetTo !== null && $budgetFrom > 0 && $budgetTo > 0) {
            $amount = ($budgetFrom + $budgetTo) / 2.0;
            $notes[] = 'budget_midpoint';
        } elseif ($budgetFrom !== null && $budgetFrom > 0) {
            $amount = $budgetFrom;
            $notes[] = 'budget_from';
        } elseif ($budgetTo !== null && $budgetTo > 0) {
            $amount = $budgetTo;
            $notes[] = 'budget_to';
        }

        if ($amount === null) {
            return ['hourly_rate' => null, 'method' => 'insufficient_data', 'notes' => ['no_budget']];
        }

        if ($payPeriod === 'hour' || $payPeriod === 'hourly') {
            return [
                'hourly_rate' => round($amount, 2),
                'method' => 'pay_period_hour',
                'notes' => $notes,
            ];
        }

        if ($effortHours !== null && $effortHours > 0) {
            if ($payPeriod === 'day' || $payPeriod === 'daily') {
                // трактуем amount как дневную ставку → час = amount / (effort/дни неизвестны) —
                // без дней нельзя; используем effort как полный объём проекта.
            }
            return [
                'hourly_rate' => round($amount / $effortHours, 2),
                'method' => 'budget_div_effort_hours',
                'notes' => array_merge($notes, ['effort_hours=' . $effortHours]),
            ];
        }

        if ($payPeriod === 'month' || $payPeriod === 'monthly') {
            // Гипотеза: 80 ч/мес при частичной удалёнке — только derived, не факт.
            $assumed = 80.0;
            $notes[] = 'assumed_80h_month';

            return [
                'hourly_rate' => round($amount / $assumed, 2),
                'method' => 'monthly_div_assumed_80h',
                'notes' => $notes,
            ];
        }

        return [
            'hourly_rate' => null,
            'method' => 'insufficient_data',
            'notes' => array_merge($notes, ['no_effort_or_hour_period']),
        ];
    }
}
