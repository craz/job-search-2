<?php
declare(strict_types=1);

namespace JobSearch\Application\SideGig;

use JobSearch\Domain\SideGig\SideGigOfferStatus;
use JobSearch\Infrastructure\Cache\Cache;

/**
 * Overlay предложений подработок в js2_cache (не SearchRun suitable).
 */
final class SideGigOfferStore
{
    public const CACHE_KEY = 'sidegigs_offers';

    public function __construct(private readonly Cache $cache) {}

    /**
     * @return array<string, array<string, mixed>> key = source\0external_id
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
            $out[$this->key($source, $ext)] = $row;
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    public function list(): array
    {
        return array_values($this->all());
    }

    /** @return array<string, mixed>|null */
    public function get(string $source, string $externalId): ?array
    {
        $all = $this->all();
        $k = $this->key($source, $externalId);

        return $all[$k] ?? null;
    }

    /**
     * @param array<string, mixed> $offer
     */
    public function upsert(array $offer): void
    {
        $source = trim((string) ($offer['source'] ?? ''));
        $ext = trim((string) ($offer['external_id'] ?? ''));
        if ($source === '' || $ext === '') {
            return;
        }
        $all = $this->all();
        $k = $this->key($source, $ext);
        $prev = $all[$k] ?? [];
        $merged = array_merge(is_array($prev) ? $prev : [], $offer);
        $merged['source'] = $source;
        $merged['external_id'] = $ext;
        $merged['status'] = SideGigOfferStatus::normalize((string) ($merged['status'] ?? SideGigOfferStatus::FOUND));
        $merged['updated_at'] = gmdate('c');
        if (empty($merged['discovered_at'])) {
            $merged['discovered_at'] = $merged['updated_at'];
        }
        $all[$k] = $merged;
        $this->cache->set(self::CACHE_KEY, ['items' => array_values($all)]);
    }

    public function setStatus(
        string $source,
        string $externalId,
        string $status,
        ?float $agreedAmount = null,
        ?string $expectedPayAt = null,
        ?string $paidAt = null,
    ): bool {
        $row = $this->get($source, $externalId);
        if ($row === null) {
            return false;
        }
        $row['status'] = SideGigOfferStatus::normalize($status);
        if ($agreedAmount !== null) {
            $row['agreed_amount'] = $agreedAmount;
        }
        if ($expectedPayAt !== null) {
            $row['expected_pay_at'] = $expectedPayAt;
        }
        if ($paidAt !== null) {
            $row['paid_at'] = $paidAt;
        }
        $this->upsert($row);

        return true;
    }

    public function key(string $source, string $externalId): string
    {
        return trim($source) . "\0" . trim($externalId);
    }
}
