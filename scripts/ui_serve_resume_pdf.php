<?php
declare(strict_types=1);

/**
 * Обход однопоточного php -S: отдать PDF из Core Postgres в stdout.
 * Usage: php scripts/ui_serve_resume_pdf.php <id>
 * stderr: первая строка — ASCII-имя файла для Content-Disposition.
 */

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

use JobSearch\Infrastructure\Resume\PgsqlResumePdfVersionStore;

$id = isset($argv[1]) && ctype_digit((string) $argv[1]) ? (int) $argv[1] : 0;
if ($id <= 0) {
    fwrite(STDERR, "bad id\n");
    exit(2);
}

try {
    $store = PgsqlResumePdfVersionStore::fromProjectRoot($root);
    $meta = $store->get($id);
    $bytes = $store->getBytes($id);
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}

if ($meta === null || $bytes === null || $bytes === '') {
    fwrite(STDERR, "not found\n");
    exit(1);
}

$filename = $meta->originalFilename !== '' ? $meta->originalFilename : ('resume-' . $meta->id . '.pdf');
$filename = str_replace(["\r", "\n", '"'], '', $filename);
// stderr: UTF-8 имя (прокси кладёт в filename*); ASCII-fallback — короткое resume-{id}.pdf
fwrite(STDERR, $filename . "\n");
fwrite(STDOUT, $bytes);
exit(0);
