<?php
declare(strict_types=1);

namespace JobSearch\Application\SideGig;

use JobSearch\Domain\DevAi\DevAi;
use JobSearch\Domain\DevAi\DevAiException;
use JobSearch\Infrastructure\Config\Config;
use JobSearch\Infrastructure\DevAi\CurlDevAiClient;

/**
 * Черновик первого сообщения по подработке через DevAI (не шаблон из scoring reason).
 */
final class GenerateSideGigReply
{
    public function __construct(
        private readonly DevAi $devAi,
        private readonly string $promptTemplate,
        private readonly string $model,
    ) {}

    public static function fromConfig(Config $config, string $projectRoot, ?DevAi $devAi = null): self
    {
        $path = rtrim($projectRoot, '/') . '/config/sidegigs/reply_prompt.txt';
        $tpl = is_file($path) ? (string) file_get_contents($path) : '';
        if (trim($tpl) === '') {
            throw new \RuntimeException('Missing sidegig reply prompt: ' . $path);
        }
        $model = trim((string) ($config->get('DEVAI_MODEL', 'devai/auto') ?? 'devai/auto'));

        return new self(
            $devAi ?? CurlDevAiClient::fromConfig($config),
            $tpl,
            $model !== '' ? $model : 'devai/auto',
        );
    }

    /**
     * @param array<string, mixed> $offer
     * @param array<string, mixed>|null $assessment
     */
    public function generate(array $offer, ?array $assessment): string
    {
        $prompt = $this->renderPrompt($offer, $assessment);
        $chat = $this->devAi->chatCompletions(
            $this->model,
            [
                [
                    'role' => 'system',
                    'content' => 'Ты пишешь короткие деловые сообщения заказчику по подработке/проекту на русском. '
                        . 'Только текст сообщения, без Markdown и без служебных пометок.',
                ],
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
        $content = $this->cleanLetter($content);
        if ($content === '') {
            throw new DevAiException('sidegig_reply: empty model response');
        }

        return $content;
    }

    /**
     * @param array<string, mixed> $offer
     * @param array<string, mixed>|null $assessment
     */
    private function renderPrompt(array $offer, ?array $assessment): string
    {
        $reason = '';
        $recommendation = '';
        $questions = '';
        $unknowns = '';
        if (is_array($assessment) && !HeuristicSideGigScoring::isHeuristicAssessment($assessment)) {
            $reason = trim((string) ($assessment['reason'] ?? ''));
            $recommendation = trim((string) ($assessment['recommendation'] ?? ''));
            $q = $assessment['questions_to_client'] ?? null;
            if (is_array($q) && $q !== []) {
                $questions = implode('; ', array_map(static fn ($v) => trim((string) $v), $q));
            }
            $u = $assessment['unknowns'] ?? null;
            if (is_array($u) && $u !== []) {
                $unknowns = implode('; ', array_map(static fn ($v) => trim((string) $v), $u));
            }
        }

        $map = [
            '{{TITLE}}' => (string) ($offer['title'] ?? ''),
            '{{EMPLOYER}}' => (string) ($offer['employer'] ?? ''),
            '{{EMPLOYMENT}}' => $this->joinOrText($offer['employment_form'] ?? null, $offer['employment_text'] ?? null),
            '{{WORK_FORMAT}}' => $this->joinOrText($offer['work_format'] ?? null, $offer['work_format_text'] ?? null),
            '{{BUDGET}}' => $this->budgetLine($offer),
            '{{CURRENCY}}' => (string) ($offer['currency'] ?? ''),
            '{{PAY_PERIOD}}' => (string) ($offer['pay_period'] ?? ''),
            '{{EFFORT_HOURS}}' => isset($offer['effort_hours']) && $offer['effort_hours'] !== null
                ? (string) $offer['effort_hours']
                : 'не указано',
            '{{HOURLY_RATE}}' => isset($offer['hourly_rate']) && $offer['hourly_rate'] !== null
                ? (string) $offer['hourly_rate']
                : 'неизвестно',
            '{{DESCRIPTION}}' => mb_substr(trim((string) ($offer['description'] ?? '')), 0, 8000),
            '{{RECOMMENDATION}}' => $recommendation !== '' ? $recommendation : 'нет',
            '{{SCORE_REASON}}' => $reason !== '' ? $reason : 'нет (опирайся только на объявление)',
            '{{QUESTIONS}}' => $questions !== '' ? $questions : 'нет',
            '{{UNKNOWNS}}' => $unknowns !== '' ? $unknowns : 'нет',
        ];

        return str_replace(array_keys($map), array_values($map), $this->promptTemplate);
    }

    private function joinOrText(mixed $arr, mixed $text): string
    {
        if (is_array($arr) && $arr !== []) {
            return implode(', ', array_map(static fn ($v) => (string) $v, $arr));
        }
        $t = trim((string) $text);

        return $t !== '' ? $t : 'не указано';
    }

    /** @param array<string, mixed> $offer */
    private function budgetLine(array $offer): string
    {
        $from = $offer['budget_from'] ?? null;
        $to = $offer['budget_to'] ?? null;
        if ($from === null && $to === null) {
            $salary = trim((string) ($offer['salary_text'] ?? ''));

            return $salary !== '' ? $salary : 'не указан';
        }
        if ($from !== null && $to !== null) {
            return $from . '–' . $to;
        }

        return (string) ($from ?? $to);
    }

    private function cleanLetter(string $raw): string
    {
        $t = trim($raw);
        $t = preg_replace('/^```(?:text|markdown)?\s*/u', '', $t) ?? $t;
        $t = preg_replace('/\s*```$/u', '', $t) ?? $t;
        $t = trim($t);
        // Срезаем случайные служебные префиксы модели.
        $t = preg_replace('/^(?:черновик|вот текст|сообщение)\s*[:\-–]?\s*/iu', '', $t) ?? $t;
        // Хвост роутера DevAI / quota — не в письмо заказчику.
        $t = preg_replace('/\n*---\s*\n\s*\[devai route\][\s\S]*$/u', '', $t) ?? $t;
        $t = preg_replace('/\n*\[devai route\][\s\S]*$/u', '', $t) ?? $t;
        $t = preg_replace('/\n*quota:\s*codex[\s\S]*$/iu', '', $t) ?? $t;

        return trim($t);
    }
}
