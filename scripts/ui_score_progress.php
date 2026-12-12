<?php
declare(strict_types=1);

/**
 * Прогресс DevAI без Core: ui_home_summary + live scoring_watch.
 * Usage: php scripts/ui_score_progress.php <resumeId>
 */

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

use JobSearch\Infrastructure\Cache\CacheFactory;

$resumeId = trim((string) ($argv[1] ?? ''));
if ($resumeId === '') {
    echo json_encode(['ok' => false, 'message' => 'Укажите resume.'], JSON_UNESCAPED_UNICODE);
    echo "\n";
    exit(0);
}

$cache = CacheFactory::fromProjectRoot($root);
$summaryEntry = $cache->get('ui_home_summary');
$byResume = is_array($summaryEntry?->payload['vacancies_by_resume'] ?? null)
    ? $summaryEntry->payload['vacancies_by_resume']
    : [];
$meta = is_array($byResume[$resumeId] ?? null) ? $byResume[$resumeId] : null;
$skip = (int) ($meta['skip_count'] ?? 0);
$consider = (int) ($meta['consider_count'] ?? 0);
$unscored = (int) ($meta['unscored_count'] ?? 0);
$total = max(0, $skip + $consider + $unscored);
if ($total === 0) {
    $total = (int) ($meta['count'] ?? 0);
}
$done = $skip + $consider;
$pct = $total > 0 ? (int) min(100, round(100 * $done / $total)) : 0;
$active = $unscored > 0;
$message = $meta === null
    ? 'Нет сводки пачки в кеше — обнови главную или «Качать suitable».'
    : ($active
        ? "DevAI по этому резюме: {$done}/{$total}, ждём {$unscored}…"
        : ($total > 0
            ? "По этому резюме оценка пачки: {$done}/{$total} (skip {$skip}, смотрим {$consider})."
            : 'Нет скачанной пачки для этого резюме.'));

$watchEntry = $cache->get('scoring_watch');
$watch = is_array($watchEntry?->payload) ? $watchEntry->payload : [];
$watchIds = is_array($watch['resume_ids'] ?? null) ? $watch['resume_ids'] : [];
$watchAt = (int) ($watch['at'] ?? 0);
$watchTotal = (int) ($watch['total'] ?? 0);
$watchDone = (int) ($watch['done'] ?? 0);
$watchLive = $watchTotal > 0
    && $watchAt > 0
    && (time() - $watchAt) < 900
    && in_array($resumeId, array_map('strval', $watchIds), true);
if ($watchLive) {
    $active = $watchDone < $watchTotal;
    $pct = (int) min(100, round(100 * $watchDone / max(1, $watchTotal)));
    $message = $active
        ? "DevAI сейчас: {$watchDone}/{$watchTotal} в этой пачке, ещё без оценки: {$unscored}."
        : "Пачка DevAI: {$watchDone}/{$watchTotal} готово.";
}

echo json_encode([
    'ok' => true,
    'resume_id' => $resumeId,
    'total' => $total,
    'done' => $done,
    'waiting' => $unscored,
    'skip' => $skip,
    'consider' => $consider,
    'unscored' => $unscored,
    'pct' => $pct,
    'active' => $active,
    'message' => $message,
    'from_cache' => true,
    'live' => $watchLive,
    'live_done' => $watchDone,
    'live_total' => $watchTotal,
], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
echo "\n";
exit(0);
