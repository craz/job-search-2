<?php
declare(strict_types=1);

namespace JobSearch\Application\SideGig;

use JobSearch\Infrastructure\Cache\Cache;

/**
 * Оценки подработок только в js2_cache — не в Core assessments.
 */
final class SideGigAssessmentStore
{
    public const CACHE_KEY = 'sidegigs_assessments';

    public function __construct(private readonly Cache $cache) {}

    /**
     * @return array<string, array<string, mixed>>
     */
    public function all(): array
    {
        $entry = $this->cache->get(self::CACHE_KEY);
        if ($entry === null || !is_array($entry->payload)) {
            return [];
        }
        $items = is_array($entry->payload['items'] ?? null) ? $entry->payload['items'] : $entry->payload;
        $out = [];
        foreach ($items as $row) {
            if (!is_array($row)) {
                continue;
            }
            $source = trim((string) ($row['source'] ?? ''));
            $ext = trim((string) ($row['external_id'] ?? ''));
            if ($source === '' || $ext === '') {
                continue;
            }
            $out[$source . "\0" . $ext] = $row;
        }

        return $out;
    }

    /** @return array<string, mixed>|null */
    public function get(string $source, string $externalId): ?array
    {
        return $this->all()[trim($source) . "\0" . trim($externalId)] ?? null;
    }

    /** @param array<string, mixed> $assessment */
    public function put(array $assessment): void
    {
        $source = trim((string) ($assessment['source'] ?? ''));
        $ext = trim((string) ($assessment['external_id'] ?? ''));
        if ($source === '' || $ext === '') {
            return;
        }
        $all = $this->all();
        $assessment['scored_at'] = gmdate('c');
        $all[$source . "\0" . $ext] = $assessment;
        $this->cache->set(self::CACHE_KEY, ['items' => array_values($all)]);
    }
}
