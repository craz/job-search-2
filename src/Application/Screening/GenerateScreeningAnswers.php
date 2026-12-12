<?php
declare(strict_types=1);

namespace JobSearch\Application\Screening;

use JobSearch\Domain\Applicant\ScreeningTask;
use JobSearch\Domain\DevAi\DevAi;
use JobSearch\Domain\DevAi\DevAiException;

/**
 * Черновик ответов на анкету HH: корпус learned Q&A → DevAI → map номер→ответ.
 */
final class GenerateScreeningAnswers
{
    public function __construct(
        private readonly DevAi $devAi,
        private readonly ScreeningAnswerStore $memory,
        private readonly string $templatePath,
        private readonly string $model,
        private readonly int $historyLimit = 120,
    ) {}

    public static function fromProjectRoot(
        string $projectRoot,
        DevAi $devAi,
        ScreeningAnswerStore $memory,
        string $model = 'devai/auto',
    ): self {
        $root = rtrim($projectRoot, '/');
        $model = trim($model) !== '' ? trim($model) : 'devai/auto';

        return new self(
            $devAi,
            $memory,
            $root . '/config/screening/prompt.txt',
            $model,
        );
    }

    /**
     * @param list<ScreeningTask> $tasks
     *
     * @return array{ok: bool, answers: array<int, string>, raw?: string, error?: string}
     */
    public function generate(
        array $tasks,
        string $vacancyId = '',
        string $vacancyTitle = '',
    ): array {
        if ($tasks === []) {
            return ['ok' => true, 'answers' => []];
        }

        $template = is_readable($this->templatePath)
            ? (string) file_get_contents($this->templatePath)
            : '';
        if (trim($template) === '') {
            return ['ok' => false, 'answers' => [], 'error' => 'нет prompt screening'];
        }

        $history = $this->formatHistory($this->memory->corpus($this->historyLimit));
        if ($history === '') {
            $history = '(история ответов пуста — отвечай максимально осторожно, без выдуманных фактов)';
        }

        $prompt = strtr($template, [
            '{{vacancy_title}}' => self::clip($vacancyTitle, 200),
            '{{vacancy_id}}' => self::clip($vacancyId, 40),
            '{{history}}' => self::clip($history, 14000),
            '{{questions}}' => self::formatQuestions($tasks),
        ]);

        try {
            $chat = $this->devAi->chatCompletions($this->model, [
                [
                    'role' => 'system',
                    'content' => 'Ты заполняешь анкеты HH JSON-ом. Не выдумывай факты вне истории кандидата. Только JSON.',
                ],
                ['role' => 'user', 'content' => $prompt],
            ]);
        } catch (DevAiException $e) {
            return ['ok' => false, 'answers' => [], 'error' => $e->getMessage()];
        }

        $raw = self::extractContent($chat);
        $answers = self::parseAnswersJson($raw, count($tasks));
        if ($answers === []) {
            return ['ok' => false, 'answers' => [], 'raw' => $raw, 'error' => 'DevAI не вернул разборчивые ответы'];
        }

        return ['ok' => true, 'answers' => $answers, 'raw' => $raw];
    }

    /**
     * @param list<ScreeningTask> $tasks
     */
    public static function formatQuestions(array $tasks): string
    {
        $letters = 'abcdefghijklmnopqrstuvwxyz';
        $lines = [];
        foreach ($tasks as $i => $task) {
            $n = $i + 1;
            $q = trim($task->question) !== '' ? $task->question : "вопрос {$n}";
            $q = preg_replace('/\s+/u', ' ', $q) ?? $q;
            $lines[] = $n . '. ' . self::clip($q, 400);
            $opts = $task->options;
            if ($opts === []) {
                $lines[] = '   → свободный текст';
                continue;
            }
            foreach (array_slice($opts, 0, 12) as $j => $opt) {
                $label = trim($opt->label);
                if ($label === '') {
                    continue;
                }
                $letter = $j < strlen($letters) ? $letters[$j] : (string) ($j + 1);
                $lines[] = '   ' . $letter . ') ' . self::clip($label, 220);
            }
        }

        return implode("\n", $lines);
    }

    /**
     * @param list<array{question?: string, answer?: string}> $items
     */
    private function formatHistory(array $items): string
    {
        $lines = [];
        foreach ($items as $it) {
            $q = trim((string) ($it['question'] ?? ''));
            $a = trim((string) ($it['answer'] ?? ''));
            if ($q === '' || $a === '') {
                continue;
            }
            $lines[] = 'Q: ' . self::clip($q, 320) . "\nA: " . self::clip($a, 800);
        }

        return implode("\n\n", $lines);
    }

    /**
     * @param array<string, mixed> $chat
     */
    private static function extractContent(array $chat): string
    {
        $choices = $chat['choices'] ?? null;
        if (!is_array($choices) || $choices === []) {
            return '';
        }
        $msg = $choices[0]['message'] ?? null;
        if (!is_array($msg)) {
            return '';
        }

        return trim((string) ($msg['content'] ?? ''));
    }

    /**
     * @return array<int, string>
     */
    private static function parseAnswersJson(string $raw, int $n): array
    {
        $raw = trim($raw);
        if ($raw === '') {
            return [];
        }
        if (preg_match('/\{[\s\S]*\}/u', $raw, $m) === 1) {
            $raw = $m[0];
        }
        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return self::parseLineAnswers($raw, $n);
        }
        if (!is_array($decoded)) {
            return [];
        }

        return self::normalizeAnswerMap($decoded, $n);
    }

    /**
     * Fallback: «1: b» / «2 текст» без Telegram-парсера (слой Application).
     *
     * @return array<int, string>
     */
    private static function parseLineAnswers(string $raw, int $n): array
    {
        $out = [];
        foreach (preg_split('/\R/u', $raw) ?: [] as $line) {
            $line = trim((string) $line);
            if ($line === '') {
                continue;
            }
            if (preg_match('/^(\d+)\s*[:.)]\s*(.+)$/u', $line, $m) === 1) {
                $num = (int) $m[1];
                $val = trim($m[2]);
                if ($num >= 1 && $num <= $n && $val !== '') {
                    $out[$num] = $val;
                }
            }
        }

        return $out;
    }

    /**
     * @param array<mixed, mixed> $decoded
     * @return array<int, string>
     */
    private static function normalizeAnswerMap(array $decoded, int $n): array
    {
        $out = [];
        foreach ($decoded as $k => $v) {
            $num = is_int($k) ? $k : (int) trim((string) $k);
            if ($num < 1 || $num > max(1, $n)) {
                continue;
            }
            $val = trim((string) $v);
            if ($val === '') {
                continue;
            }
            $out[$num] = $val;
        }

        return $out;
    }

    private static function clip(string $s, int $max): string
    {
        $s = trim($s);
        if (mb_strlen($s) <= $max) {
            return $s;
        }

        return mb_substr($s, 0, $max - 1) . '…';
    }
}
