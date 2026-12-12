<?php
declare(strict_types=1);

namespace JobSearch\Application\SideGig;

use JobSearch\Domain\SideGig\SideGigScoringApi;

/**
 * Детерминированная оценка по фактам объявления (fallback без LLM).
 * Не выдумывает бюджет/сроки — только то, что есть в offer.
 */
final class HeuristicSideGigScoring implements SideGigScoringApi
{
    public const SOURCE = 'job-search-2-sidegigs-heuristic';

    public function __construct(private readonly SideGigScoringProfile $profile) {}

    /**
     * Эвристика / LLM-fallback — ещё не DevAI-оценка; «Оценить» должно перегнать.
     *
     * @param array<string, mixed>|null $assessment
     */
    public static function isHeuristicAssessment(?array $assessment): bool
    {
        if ($assessment === null) {
            return false;
        }
        $src = (string) ($assessment['scoring_source'] ?? '');
        if ($src === self::SOURCE || str_contains($src, 'heuristic')) {
            return true;
        }

        return trim((string) ($assessment['model'] ?? '')) === 'heuristic';
    }

    public function scoreOffer(array $offer): array
    {
        $unknowns = [];
        $hasBudget = ($offer['budget_from'] ?? null) !== null || ($offer['budget_to'] ?? null) !== null
            || trim((string) ($offer['salary_text'] ?? '')) !== '';
        if (!$hasBudget) {
            $unknowns[] = 'оплата не указана';
        }
        if (($offer['effort_hours'] ?? null) === null) {
            $unknowns[] = 'трудозатраты не указаны';
        }
        if (($offer['first_pay_at'] ?? null) === null) {
            $unknowns[] = 'срок первой оплаты не указан';
        }

        $economics = $hasBudget ? 0.55 : 0.35;
        $hourly = $offer['hourly_rate'] ?? null;
        if (is_numeric($hourly) && (float) $hourly >= 1500) {
            $economics = 0.75;
        } elseif (is_numeric($hourly) && (float) $hourly >= 800) {
            $economics = 0.6;
        }

        $paySpeed = $hasBudget ? 0.5 : 0.3;
        $period = strtolower(trim((string) ($offer['pay_period'] ?? '')));
        if ($period === 'hour' || $period === 'day') {
            $paySpeed = 0.7;
        } elseif ($period === 'project') {
            $paySpeed = 0.45;
        }

        $title = mb_strtolower(trim((string) ($offer['title'] ?? '') . ' ' . (string) ($offer['description'] ?? '')));
        $competence = 0.45;
        foreach (['php', 'bitrix', 'project manager', 'delivery', 'python', 'интеграц', 'аналитик', 'llm', 'api'] as $kw) {
            if (str_contains($title, $kw)) {
                $competence = 0.65;
                break;
            }
        }

        $scores = [
            'competence' => $competence,
            'economics' => $economics,
            'pay_speed' => $paySpeed,
            'effort' => ($offer['effort_hours'] ?? null) !== null ? 0.6 : 0.4,
            'feasibility' => $competence,
            'compatibility' => 0.55,
            'risks' => $hasBudget ? 0.55 : 0.35,
            'prospects' => 0.4,
        ];
        $weights = $this->profile->weights();
        $sum = 0.0;
        $wsum = 0.0;
        foreach ($weights as $k => $w) {
            $sum += ($scores[$k] ?? 0) * $w;
            $wsum += $w;
        }
        $composite = $wsum > 0 ? round($sum / $wsum, 4) : 0.0;
        $confidence = $hasBudget ? 0.45 : 0.3;

        $recommendation = 'MAYBE';
        if ($composite >= $this->profile->applyMinScore() && $confidence >= $this->profile->minConfidenceForApply()) {
            $recommendation = 'APPLY';
        } elseif ($composite < $this->profile->maybeMinScore()) {
            $recommendation = 'SKIP';
        }

        return [
            'scoring_source' => self::SOURCE,
            'prompt_version' => $this->profile->promptVersion() . '+heuristic',
            'profile_id' => $this->profile->profileId(),
            'source' => trim((string) ($offer['source'] ?? 'hh')),
            'external_id' => trim((string) ($offer['external_id'] ?? '')),
            'recommendation' => $recommendation,
            'composite_score' => $composite,
            'competence_fit' => $competence,
            'economic_attractiveness' => $economics,
            'pay_urgency' => $paySpeed,
            'confidence' => $confidence,
            'scores' => $scores,
            'reason' => 'Эвристика без LLM (DevAI недоступен). Оценка только по фактам объявления.',
            'unknowns' => $unknowns,
            'questions_to_client' => array_values(array_filter([
                !$hasBudget ? 'Какой бюджет и формат оплаты?' : null,
                'Когда возможна первая оплата?',
                'Оценка трудозатрат в часах?',
            ])),
            'assumptions' => ['LLM недоступен — использован heuristic fallback'],
            'hourly_rate' => $offer['hourly_rate'] ?? null,
            'model' => 'heuristic',
        ];
    }
}
