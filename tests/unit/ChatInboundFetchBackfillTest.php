<?php
declare(strict_types=1);

/**
 * Статичный DISCARD не должен вечно попадать в chat_data backfill.
 * Run: php tests/unit/ChatInboundFetchBackfillTest.php
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use JobSearch\Application\Chat\ChatInboundFetchedStore;
use JobSearch\Domain\Chat\ChatSummary;
use JobSearch\Infrastructure\Cache\Cache;
use JobSearch\Infrastructure\Cache\CacheEntry;

$failed = 0;
$assert = static function (bool $cond, string $msg) use (&$failed): void {
    if ($cond) {
        echo "OK  $msg\n";

        return;
    }
    $failed++;
    echo "FAIL $msg\n";
};

/** @var array<string, array<string, mixed>> $mem */
$mem = [];
$cache = new class ($mem) implements Cache {
    /** @param array<string, array<string, mixed>> $store */
    public function __construct(private array &$store) {}

    public function get(string $key): ?CacheEntry
    {
        if (!isset($this->store[$key])) {
            return null;
        }

        return new CacheEntry($this->store[$key], time());
    }

    public function set(string $key, mixed $payload): void
    {
        $this->store[$key] = is_array($payload) ? $payload : ['value' => $payload];
    }

    public function delete(string $key): void
    {
        unset($this->store[$key]);
    }
};

$store = new ChatInboundFetchedStore($cache);
$discard = new ChatSummary(
    chatId: '1',
    url: 'https://hh.ru/chat/1',
    vacancyExternalId: 'v1',
    vacancyTitle: 'T',
    companyName: 'C',
    applicantState: 'DISCARD',
    statusLabel: 'Отказ',
    lastActivityAt: '2026-12-01T10:00:00+00:00',
    lastMessageAt: '2026-12-01T10:00:00+00:00',
    lastMessagePreview: 'К сожалению, мы выбрали другого кандидата',
    unreadCount: 0,
);

$assert($store->alreadyFetched($discard) === false, 'fresh discard not fetched');
$store->remember($discard);
$assert($store->alreadyFetched($discard) === true, 'remembered discard fingerprint');

$changed = new ChatSummary(
    chatId: '1',
    url: 'https://hh.ru/chat/1',
    vacancyExternalId: 'v1',
    vacancyTitle: 'T',
    companyName: 'C',
    applicantState: 'DISCARD',
    statusLabel: 'Отказ',
    lastActivityAt: '2026-12-02T10:00:00+00:00',
    lastMessageAt: '2026-12-02T10:00:00+00:00',
    lastMessagePreview: 'К сожалению, мы выбрали другого кандидата',
    unreadCount: 0,
);
$assert($store->alreadyFetched($changed) === false, 'changed lastMessageAt invalidates fp');

echo $failed === 0 ? "ALL PASSED\n" : "FAILED=$failed\n";
exit($failed === 0 ? 0 : 1);
