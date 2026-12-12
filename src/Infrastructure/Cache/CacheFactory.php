<?php
declare(strict_types=1);

namespace JobSearch\Infrastructure\Cache;

use JobSearch\Infrastructure\Config\Config;
use JobSearch\Infrastructure\Config\Env;

/**
 * Точка сборки операционного кеша: Core Postgres (JSONB).
 * FileCache остаётся только как источник для одноразовой миграции.
 */
final class CacheFactory
{
    public static function fromProjectRoot(string $root): Cache
    {
        $envFile = rtrim($root, '/') . '/.env';
        if (is_readable($envFile)) {
            return self::fromConfig(Env::load($envFile));
        }

        return PostgresCache::fromProjectRoot($root);
    }

    public static function fromConfig(Config $config): Cache
    {
        $driver = strtolower(trim((string) ($config->get('JS2_CACHE_DRIVER') ?? 'postgres')));
        if ($driver === 'file') {
            $dir = trim((string) ($config->get('JS2_CACHE_DIR') ?? ''));
            if ($dir === '') {
                throw new \RuntimeException('JS2_CACHE_DRIVER=file требует JS2_CACHE_DIR');
            }

            return new FileCache($dir);
        }

        return PostgresCache::fromConfig($config);
    }
}
