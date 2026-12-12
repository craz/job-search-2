<?php
declare(strict_types=1);

namespace JobSearch\Application\SideGig;

/**
 * Парсер JSON-ответа DevAI для подработок.
 */
final class SideGigVerdictParser
{
    /**
     * @return array<string, mixed>
     */
    public function parse(string $raw): array
    {
        $text = trim($raw);
        if (preg_match('/\{.*\}/s', $text, $m)) {
            $text = $m[0];
        }
        $data = json_decode($text, true);
        if (!is_array($data)) {
            throw new \RuntimeException('Sidegig scoring: invalid JSON from DevAI');
        }
        $rec = strtoupper(trim((string) ($data['recommendation'] ?? $data['verdict'] ?? 'MAYBE')));
        if (!in_array($rec, ['APPLY', 'MAYBE', 'SKIP'], true)) {
            $rec = 'MAYBE';
        }
        $scores = is_array($data['scores'] ?? null) ? $data['scores'] : [];
        $normScores = [];
        foreach (['competence', 'economics', 'pay_speed', 'effort', 'feasibility', 'compatibility', 'risks', 'prospects'] as $k) {
            $normScores[$k] = $this->clamp01($scores[$k] ?? null);
        }

        return [
            'recommendation' => $rec,
            'competence_fit' => $this->clamp01($data['competence_fit'] ?? $normScores['competence']),
            'economic_attractiveness' => $this->clamp01($data['economic_attractiveness'] ?? $normScores['economics']),
            'pay_urgency' => $this->clamp01($data['pay_urgency'] ?? $normScores['pay_speed']),
            'confidence' => $this->clamp01($data['confidence'] ?? 0.5),
            'scores' => $normScores,
            'reason' => trim((string) ($data['reason'] ?? '')),
            'unknowns' => $this->stringList($data['unknowns'] ?? []),
            'questions_to_client' => $this->stringList($data['questions_to_client'] ?? []),
            'assumptions' => $this->stringList($data['assumptions'] ?? []),
        ];
    }

    private function clamp01(mixed $v): float
    {
        if (!is_numeric($v)) {
            return 0.0;
        }
        $f = (float) $v;
        if ($f < 0) {
            return 0.0;
        }
        if ($f > 1) {
            return 1.0;
        }

        return $f;
    }

    /**
     * @return list<string>
     */
    private function stringList(mixed $v): array
    {
        if (!is_array($v)) {
            return [];
        }
        $out = [];
        foreach ($v as $item) {
            $s = trim((string) $item);
            if ($s !== '') {
                $out[] = $s;
            }
        }

        return $out;
    }
}
