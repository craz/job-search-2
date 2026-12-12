<?php
declare(strict_types=1);

namespace JobSearch\Application\Cache;

use JobSearch\Infrastructure\Cache\FileCache;
use JobSearch\Infrastructure\Cache\PgsqlBlobStore;
use JobSearch\Infrastructure\Cache\PostgresCache;
use JobSearch\Infrastructure\Postgres\PgsqlCli;

/**
 * Одноразовая миграция data/cache/*.json (+ job.status + png) → js2_cache / js2_blobs.
 *
 * @return array{migrated:int, skipped:int, blobs:int, keys:list<string>, errors:list<string>}
 */
final class MigrateFileCacheToPostgres
{
    public function __construct(
        private readonly string $cacheDir,
        private readonly PostgresCache $dest,
        private readonly ?PgsqlBlobStore $blobs = null,
    ) {}

    public static function fromProjectRoot(string $root): self
    {
        $pg = PgsqlCli::fromProjectRoot($root);

        return new self(
            rtrim($root, '/') . '/data/cache',
            new PostgresCache($pg),
            new PgsqlBlobStore($pg),
        );
    }

    /** @return array{migrated:int, skipped:int, blobs:int, keys:list<string>, errors:list<string>} */
    public function run(): array
    {
        $migrated = 0;
        $skipped = 0;
        $blobs = 0;
        $keys = [];
        $errors = [];

        $dir = $this->cacheDir;
        if (!is_dir($dir)) {
            return [
                'migrated' => 0,
                'skipped' => 0,
                'blobs' => 0,
                'keys' => [],
                'errors' => ['нет каталога ' . $dir],
            ];
        }

        $source = new FileCache($dir);
        foreach (glob($dir . '/*.json') ?: [] as $path) {
            $base = basename($path, '.json');
            if ($base === 'job.status') {
                $raw = @file_get_contents($path);
                $data = is_string($raw) ? json_decode($raw, true) : null;
                if (!is_array($data)) {
                    $errors[] = 'job.status: повреждён JSON';
                    $skipped++;
                    continue;
                }
                try {
                    $this->dest->set('job_status', $data);
                    $keys[] = 'job_status';
                    $migrated++;
                } catch (\Throwable $e) {
                    $errors[] = 'job_status: ' . $e->getMessage();
                    $skipped++;
                }
                continue;
            }

            if (!preg_match('/^[a-z][a-z0-9_-]*$/i', $base)) {
                $errors[] = $base . ': ключ не подходит под Cache';
                $skipped++;
                continue;
            }

            // dashboard_*: сырой JSON без обёртки FileCache
            if (str_starts_with($base, 'dashboard_')) {
                $raw = @file_get_contents($path);
                $data = is_string($raw) ? json_decode($raw, true) : null;
                if ($data === null && $raw !== 'null') {
                    $errors[] = $base . ': повреждён JSON';
                    $skipped++;
                    continue;
                }
                try {
                    $this->dest->set($base, $data);
                    $keys[] = $base;
                    $migrated++;
                } catch (\Throwable $e) {
                    $errors[] = $base . ': ' . $e->getMessage();
                    $skipped++;
                }
                continue;
            }

            $entry = $source->get($base);
            if ($entry === null) {
                // Файл есть, но без payload — попробуем как сырой JSON
                $raw = @file_get_contents($path);
                $data = is_string($raw) ? json_decode($raw, true) : null;
                if (!is_array($data) || !array_key_exists('payload', $data)) {
                    $errors[] = $base . ': нет payload';
                    $skipped++;
                    continue;
                }
                try {
                    $this->dest->set($base, $data['payload']);
                    $keys[] = $base;
                    $migrated++;
                } catch (\Throwable $e) {
                    $errors[] = $base . ': ' . $e->getMessage();
                    $skipped++;
                }
                continue;
            }

            try {
                $this->dest->set($base, $entry->payload);
                $keys[] = $base;
                $migrated++;
            } catch (\Throwable $e) {
                $errors[] = $base . ': ' . $e->getMessage();
                $skipped++;
            }
        }

        if ($this->blobs !== null) {
            foreach (glob($dir . '/*.{png,jpg,jpeg,webp}', GLOB_BRACE) ?: [] as $img) {
                $name = basename($img);
                $key = 'cache_' . preg_replace('/[^a-z0-9]+/i', '_', pathinfo($name, PATHINFO_FILENAME));
                $key = strtolower(trim($key, '_'));
                if ($key === '' || !preg_match('/^[a-z][a-z0-9_-]*$/i', $key)) {
                    $errors[] = $name . ': плохой blob key';
                    continue;
                }
                $bytes = @file_get_contents($img);
                if (!is_string($bytes) || $bytes === '') {
                    $errors[] = $name . ': пустой файл';
                    continue;
                }
                $ctype = match (strtolower(pathinfo($name, PATHINFO_EXTENSION))) {
                    'png' => 'image/png',
                    'jpg', 'jpeg' => 'image/jpeg',
                    'webp' => 'image/webp',
                    default => 'application/octet-stream',
                };
                try {
                    $this->blobs->put($key, $bytes, $ctype);
                    $keys[] = 'blob:' . $key;
                    $blobs++;
                } catch (\Throwable $e) {
                    $errors[] = $name . ': ' . $e->getMessage();
                }
            }
        }

        return [
            'migrated' => $migrated,
            'skipped' => $skipped,
            'blobs' => $blobs,
            'keys' => $keys,
            'errors' => $errors,
        ];
    }
}
