<?php
declare(strict_types=1);

namespace JobSearch\Application\SideGig;

/**
 * Веса/пороги config/sidegigs/scoring/profile.json.
 */
final class SideGigScoringProfile
{
    /** @param array<string, mixed> $raw */
    public function __construct(private readonly array $raw) {}

    public static function load(string $projectRoot): self
    {
        $path = rtrim($projectRoot, '/') . '/config/sidegigs/scoring/profile.json';
        $json = is_file($path) ? (string) file_get_contents($path) : '{}';
        $data = json_decode($json, true);
        if (!is_array($data)) {
            throw new \RuntimeException('Invalid sidegigs scoring profile.json');
        }

        return new self($data);
    }

    public function profileId(): string
    {
        return trim((string) ($this->raw['profile_id'] ?? 'job-search-2-sidegigs'));
    }

    public function promptVersion(): string
    {
        return trim((string) ($this->raw['prompt_version'] ?? 'sidegigs-v1'));
    }

    /** @return array<string, float> */
    public function weights(): array
    {
        $w = is_array($this->raw['weights'] ?? null) ? $this->raw['weights'] : [];
        $out = [];
        foreach ($w as $k => $v) {
            $out[(string) $k] = (float) $v;
        }

        return $out;
    }

    public function applyMinScore(): float
    {
        return (float) (($this->raw['thresholds']['apply_min_score'] ?? 0.68));
    }

    public function maybeMinScore(): float
    {
        return (float) (($this->raw['thresholds']['maybe_min_score'] ?? 0.45));
    }

    public function minConfidenceForApply(): float
    {
        return (float) (($this->raw['thresholds']['min_confidence_for_apply'] ?? 0.40));
    }
}
