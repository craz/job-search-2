<?php
declare(strict_types=1);

namespace JobSearch\Infrastructure\Cache;

use JobSearch\Infrastructure\Config\Config;
use JobSearch\Infrastructure\Postgres\PgsqlCli;

/**
 * Операционный кеш job_search_2 в Core Postgres (JSONB).
 * Замена FileCache: тот же контракт Cache, ключи без точек.
 */
final class PostgresCache implements Cache
{
    private bool $schemaReady = false;

    public function __construct(private readonly PgsqlCli $pg) {}

    public static function fromConfig(Config $config): self
    {
        return new self(PgsqlCli::fromConfig($config));
    }

    public static function fromProjectRoot(string $root): self
    {
        return new self(PgsqlCli::fromProjectRoot($root));
    }

    public function get(string $key): ?CacheEntry
    {
        $this->assertKey($key);
        $this->ensureSchema();
        $sql = 'SELECT saved_at::text AS saved_at,'
            . ' encode(convert_to(payload::text, \'UTF8\'), \'hex\') AS payload_hex'
            . ' FROM js2_cache WHERE cache_key = ' . $this->pg->quote($key)
            . ' LIMIT 1;';
        $rows = $this->pg->queryRows($sql);
        if ($rows === []) {
            return null;
        }
        $hex = (string) ($rows[0]['payload_hex'] ?? '');
        if ($hex === '' || !ctype_xdigit($hex)) {
            return null;
        }
        $json = hex2bin($hex);
        if ($json === false || $json === '') {
            return null;
        }
        $payload = json_decode($json, true);
        if ($payload === null && $json !== 'null') {
            return null;
        }
        $savedAt = (int) ($rows[0]['saved_at'] ?? 0);

        return new CacheEntry($payload, $savedAt);
    }

    public function set(string $key, mixed $payload): void
    {
        $this->assertKey($key);
        $this->ensureSchema();
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) {
            throw new \RuntimeException('Не удалось сериализовать кеш: ' . $key);
        }
        $savedAt = time();
        $hex = bin2hex($json);
        $sql = 'INSERT INTO js2_cache (cache_key, payload, saved_at)'
            . ' VALUES ('
            . $this->pg->quote($key) . ', '
            . 'convert_from(decode(' . $this->pg->quote($hex) . ', \'hex\'), \'UTF8\')::jsonb, '
            . $savedAt
            . ') ON CONFLICT (cache_key) DO UPDATE SET'
            . ' payload = EXCLUDED.payload,'
            . ' saved_at = EXCLUDED.saved_at,'
            . ' updated_at = now();';
        $this->pg->exec($sql);
    }

    public function delete(string $key): void
    {
        $this->assertKey($key);
        $this->ensureSchema();
        $this->pg->exec(
            'DELETE FROM js2_cache WHERE cache_key = ' . $this->pg->quote($key) . ';',
        );
    }

    /** Список ключей (для миграции / диагностики). @return list<string> */
    public function keys(): array
    {
        $this->ensureSchema();
        $rows = $this->pg->queryRows('SELECT cache_key FROM js2_cache ORDER BY cache_key;');
        $out = [];
        foreach ($rows as $row) {
            $k = (string) ($row['cache_key'] ?? '');
            if ($k !== '') {
                $out[] = $k;
            }
        }

        return $out;
    }

    private function ensureSchema(): void
    {
        if ($this->schemaReady) {
            return;
        }
        $this->pg->exec(
            "CREATE TABLE IF NOT EXISTS js2_cache (\n"
            . "  cache_key varchar(128) PRIMARY KEY,\n"
            . "  payload jsonb NOT NULL,\n"
            . "  saved_at bigint NOT NULL,\n"
            . "  updated_at timestamptz NOT NULL DEFAULT now()\n"
            . ");\n"
            . "CREATE TABLE IF NOT EXISTS js2_blobs (\n"
            . "  blob_key varchar(128) PRIMARY KEY,\n"
            . "  content_type varchar(128) NOT NULL DEFAULT 'application/octet-stream',\n"
            . "  sha256 char(64) NOT NULL,\n"
            . "  size_bytes bigint NOT NULL,\n"
            . "  body bytea NOT NULL,\n"
            . "  saved_at bigint NOT NULL,\n"
            . "  updated_at timestamptz NOT NULL DEFAULT now()\n"
            . ");\n",
        );
        $this->schemaReady = true;
    }

    private function assertKey(string $key): void
    {
        if (!preg_match('/^[a-z][a-z0-9_-]*$/i', $key)) {
            throw new \InvalidArgumentException('Недопустимый ключ кеша: ' . $key);
        }
    }
}
