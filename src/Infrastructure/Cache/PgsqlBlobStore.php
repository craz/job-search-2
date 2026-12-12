<?php
declare(strict_types=1);

namespace JobSearch\Infrastructure\Cache;

use JobSearch\Infrastructure\Postgres\PgsqlCli;

/**
 * Бинарные артефакты UI (скрин bot-wall и т.п.) в js2_blobs.
 */
final class PgsqlBlobStore
{
    private bool $schemaReady = false;

    public function __construct(private readonly PgsqlCli $pg) {}

    public static function fromProjectRoot(string $root): self
    {
        return new self(PgsqlCli::fromProjectRoot($root));
    }

    public function put(string $key, string $bytes, string $contentType = 'application/octet-stream'): void
    {
        $this->assertKey($key);
        $this->ensureSchema();
        if ($bytes === '') {
            throw new \InvalidArgumentException('empty blob');
        }
        $sha = hash('sha256', $bytes);
        $hex = bin2hex($bytes);
        $sql = 'INSERT INTO js2_blobs (blob_key, content_type, sha256, size_bytes, body, saved_at)'
            . ' VALUES ('
            . $this->pg->quote($key) . ', '
            . $this->pg->quote($contentType) . ', '
            . $this->pg->quote($sha) . ', '
            . strlen($bytes) . ', '
            . 'decode(' . $this->pg->quote($hex) . ', \'hex\'), '
            . time()
            . ') ON CONFLICT (blob_key) DO UPDATE SET'
            . ' content_type = EXCLUDED.content_type,'
            . ' sha256 = EXCLUDED.sha256,'
            . ' size_bytes = EXCLUDED.size_bytes,'
            . ' body = EXCLUDED.body,'
            . ' saved_at = EXCLUDED.saved_at,'
            . ' updated_at = now();';
        $this->pg->exec($sql);
    }

    public function get(string $key): ?array
    {
        $this->assertKey($key);
        $this->ensureSchema();
        $rows = $this->pg->queryRows(
            'SELECT content_type, sha256, size_bytes::text AS size_bytes, saved_at::text AS saved_at,'
            . ' encode(body, \'hex\') AS body_hex'
            . ' FROM js2_blobs WHERE blob_key = ' . $this->pg->quote($key)
            . ' LIMIT 1;',
        );
        if ($rows === []) {
            return null;
        }
        $hex = (string) ($rows[0]['body_hex'] ?? '');
        $bytes = ($hex !== '' && ctype_xdigit($hex)) ? hex2bin($hex) : false;
        if ($bytes === false) {
            return null;
        }

        return [
            'content_type' => (string) ($rows[0]['content_type'] ?? 'application/octet-stream'),
            'sha256' => (string) ($rows[0]['sha256'] ?? ''),
            'size_bytes' => (int) ($rows[0]['size_bytes'] ?? 0),
            'saved_at' => (int) ($rows[0]['saved_at'] ?? 0),
            'body' => $bytes,
        ];
    }

    private function ensureSchema(): void
    {
        if ($this->schemaReady) {
            return;
        }
        // Схему создаёт PostgresCache::ensureSchema; дублируем IF NOT EXISTS на случай standalone.
        $this->pg->exec(
            "CREATE TABLE IF NOT EXISTS js2_blobs (\n"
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
            throw new \InvalidArgumentException('Недопустимый ключ blob: ' . $key);
        }
    }
}
