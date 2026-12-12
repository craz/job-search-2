<?php
declare(strict_types=1);

namespace JobSearch\Infrastructure\Scoring;

use JobSearch\Application\SideGig\HeuristicSideGigScoring;
use JobSearch\Application\SideGig\SideGigScoringProfile;
use JobSearch\Application\SideGig\SideGigVerdictParser;
use JobSearch\Domain\DevAi\DevAi;
use JobSearch\Domain\DevAi\DevAiException;
use JobSearch\Domain\SideGig\SideGigScoringApi;
use JobSearch\Infrastructure\Config\Config;
use JobSearch\Infrastructure\DevAi\CurlDevAiClient;

/**
 * DevAI-оценка подработок. Пишет только вызывающий store (не Core assessments).
 */
final class LocalDevAiSideGigScoring implements SideGigScoringApi
{
    public const SOURCE = 'job-search-2-sidegigs';

    public function __construct(
        private readonly DevAi $devAi,
        private readonly SideGigScoringProfile $profile,
        private readonly SideGigVerdictParser $parser,
        private readonly string $promptTemplate,
        private readonly string $model,
    ) {}

    public static function fromConfig(Config $config, string $projectRoot, ?DevAi $devAi = null): self
    {
        $promptPath = rtrim($projectRoot, '/') . '/config/sidegigs/scoring/prompts/score_sidegig.txt';
        $tpl = is_file($promptPath) ? (string) file_get_contents($promptPath) : '';
        if (trim($tpl) === '') {
            throw new \RuntimeException('Missing sidegig scoring prompt');
        }
        $model = trim((string) ($config->get('DEVAI_MODEL', 'devai/auto') ?? 'devai/auto'));

        return new self(
            $devAi ?? CurlDevAiClient::fromConfig($config),
            SideGigScoringProfile::load($projectRoot),
            new SideGigVerdictParser(),
            $tpl,
            $model !== '' ? $model : 'devai/auto',
        );
    }

    public function scoreOffer(array $offer): array
    {
        try {
            $prompt = $this->renderPrompt($offer);
            $chat = $this->devAi->chatCompletions(
                $this->model,
                [
                    ['role' => 'system', 'content' => 'You score side-gig / project offers. Reply with JSON only.'],
                    ['role' => 'user', 'content' => $prompt],
                ],
            );
            $content = '';
            $choices = $chat['choices'] ?? null;
            if (is_array($choices) && isset($choices[0]) && is_array($choices[0])) {
                $msg = $choices[0]['message'] ?? null;
                if (is_array($msg)) {
                    $content = trim((string) ($msg['content'] ?? ''));
                }
            }
            if ($content === '') {
                throw new \RuntimeException('sidegig_devai_empty_content');
            }
            $parsed = $this->parser->parse($content);
            $composite = $this->compositeScore($parsed['scores']);
            $recommendation = $this->applyThresholds(
                (string) $parsed['recommendation'],
                $composite,
                (float) $parsed['confidence'],
            );

            return [
                'scoring_source' => self::SOURCE,
                'prompt_version' => $this->profile->promptVersion(),
                'profile_id' => $this->profile->profileId(),
                'source' => trim((string) ($offer['source'] ?? 'hh')),
                'external_id' => trim((string) ($offer['external_id'] ?? '')),
                'recommendation' => $recommendation,
                'composite_score' => $composite,
                'competence_fit' => $parsed['competence_fit'],
                'economic_attractiveness' => $parsed['economic_attractiveness'],
                'pay_urgency' => $parsed['pay_urgency'],
                'confidence' => $parsed['confidence'],
                'scores' => $parsed['scores'],
                'reason' => $parsed['reason'],
                'unknowns' => $parsed['unknowns'],
                'questions_to_client' => $parsed['questions_to_client'],
                'assumptions' => $parsed['assumptions'],
                'hourly_rate' => $offer['hourly_rate'] ?? null,
                'model' => $this->model,
            ];
        } catch (DevAiException | \RuntimeException $e) {
            // Fail-open на эвристику: модуль usable при исчерпании DevAI.
            $fallback = (new HeuristicSideGigScoring($this->profile))->scoreOffer($offer);
            $fallback['devai_error'] = $e->getMessage();

            return $fallback;
        }
    }

    /** @param array<string, mixed> $offer */
    private function renderPrompt(array $offer): string
    {
        $map = [
            '{{PROFILE_ID}}' => $this->profile->profileId(),
            '{{PROMPT_VERSION}}' => $this->profile->promptVersion(),
            '{{SOURCE}}' => (string) ($offer['source'] ?? ''),
            '{{EXTERNAL_ID}}' => (string) ($offer['external_id'] ?? ''),
            '{{TITLE}}' => (string) ($offer['title'] ?? ''),
            '{{EMPLOYER}}' => (string) ($offer['employer'] ?? ''),
            '{{EMPLOYMENT}}' => $this->joinOrText($offer['employment_form'] ?? null, $offer['employment_text'] ?? null),
            '{{WORK_FORMAT}}' => $this->joinOrText($offer['work_format'] ?? null, $offer['work_format_text'] ?? null),
            '{{BUDGET}}' => $this->budgetLine($offer),
            '{{CURRENCY}}' => (string) ($offer['currency'] ?? 'unknown'),
            '{{PAY_PERIOD}}' => (string) ($offer['pay_period'] ?? 'unknown'),
            '{{EFFORT_HOURS}}' => isset($offer['effort_hours']) && $offer['effort_hours'] !== null
                ? (string) $offer['effort_hours']
                : 'unknown',
            '{{PUBLISHED_AT}}' => (string) ($offer['published_at'] ?? ''),
            '{{SEARCH_PROFILE}}' => (string) ($offer['profile_title'] ?? $offer['profile_id'] ?? ''),
            '{{HOURLY_RATE}}' => isset($offer['hourly_rate']) && $offer['hourly_rate'] !== null
                ? (string) $offer['hourly_rate']
                : 'null',
            '{{DESCRIPTION}}' => mb_substr(trim((string) ($offer['description'] ?? '')), 0, 12000),
        ];

        return str_replace(array_keys($map), array_values($map), $this->promptTemplate);
    }

    private function joinOrText(mixed $arr, mixed $text): string
    {
        if (is_array($arr) && $arr !== []) {
            return implode(',', array_map(static fn ($v) => (string) $v, $arr));
        }
        $t = trim((string) $text);

        return $t !== '' ? $t : 'unknown';
    }

    /** @param array<string, mixed> $offer */
    private function budgetLine(array $offer): string
    {
        $from = $offer['budget_from'] ?? null;
        $to = $offer['budget_to'] ?? null;
        if ($from === null && $to === null) {
            $salary = trim((string) ($offer['salary_text'] ?? ''));

            return $salary !== '' ? $salary : 'unknown';
        }
        if ($from !== null && $to !== null) {
            return $from . '-' . $to;
        }

        return (string) ($from ?? $to);
    }

    /** @param array<string, float> $scores */
    private function compositeScore(array $scores): float
    {
        $weights = $this->profile->weights();
        $sum = 0.0;
        $wsum = 0.0;
        foreach ($weights as $k => $w) {
            if (!isset($scores[$k])) {
                continue;
            }
            $sum += (float) $scores[$k] * $w;
            $wsum += $w;
        }
        if ($wsum <= 0) {
            return 0.0;
        }

        return round($sum / $wsum, 4);
    }

    private function applyThresholds(string $llmRec, float $composite, float $confidence): string
    {
        // LLM — основа; пороги лишь понижают APPLY при слабом score/confidence.
        if ($llmRec === 'APPLY') {
            if ($composite < $this->profile->applyMinScore()
                || $confidence < $this->profile->minConfidenceForApply()) {
                return 'MAYBE';
            }

            return 'APPLY';
        }
        if ($llmRec === 'SKIP') {
            return 'SKIP';
        }
        if ($composite < $this->profile->maybeMinScore()) {
            return 'SKIP';
        }

        return 'MAYBE';
    }
}
