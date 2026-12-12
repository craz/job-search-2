<?php
declare(strict_types=1);

namespace JobSearch\Infrastructure\Resume;

use JobSearch\Domain\Resume\ResumePdfVersion;
use JobSearch\Domain\Resume\ResumePdfVersionStore;
use JobSearch\Infrastructure\Config\Config;

/**
 * Журнал PDF в Core Postgres (BYTEA). Доступ через psql CLI —
 * в PHP CLI нет pdo_pgsql / pgsql.
 */
final class PgsqlResumePdfVersionStore implements ResumePdfVersionStore
{
    public function __construct(
        private readonly string $host,
        private readonly int $port,
        private readonly string $user,
        private readonly string $password,
        private readonly string $database,
        private readonly string $psqlBin = '/usr/bin/psql',
    ) {
        if (!is_executable($this->psqlBin)) {
            throw new \RuntimeException('psql binary not found: ' . $this->psqlBin);
        }
        $this->ensureSchema();
    }

    public static function fromConfig(Config $config): self
    {
        $host = trim((string) ($config->get('CORE_PGHOST')
            ?? (getenv('LIVE_PGHOST') ?: null)
            ?? '172.20.0.7'));
        $port = (int) ($config->get('CORE_PGPORT')
            ?? (getenv('LIVE_PGPORT') ?: null)
            ?? 5432);
        $user = trim((string) ($config->get('CORE_PGUSER')
            ?? (getenv('LIVE_PGUSER') ?: null)
            ?? 'job_search'));
        $password = (string) ($config->get('CORE_PGPASSWORD')
            ?? (getenv('LIVE_PGPASSWORD') ?: null)
            ?? 'job_search');
        $database = trim((string) ($config->get('CORE_PGDATABASE')
            ?? (getenv('LIVE_PGDATABASE') ?: null)
            ?? 'job_search'));

        return new self($host, $port > 0 ? $port : 5432, $user, $password, $database);
    }

    public static function fromProjectRoot(string $root): self
    {
        $envFile = rtrim($root, '/') . '/.env';
        if (!is_readable($envFile)) {
            // Дефолты как у grafana sync_live_jobs (Core Postgres).
            return new self('172.20.0.7', 5432, 'job_search', 'job_search', 'job_search');
        }

        return self::fromConfig(\JobSearch\Infrastructure\Config\Env::load($envFile));
    }

    public function put(
        string $resumeExternalId,
        string $title,
        string $pdfBytes,
        string $source = 'hh_converter_pdf',
        string $originalFilename = '',
    ): array {
        $resumeExternalId = trim($resumeExternalId);
        if ($resumeExternalId === '' || $pdfBytes === '') {
            throw new \InvalidArgumentException('resume id / pdf empty');
        }
        if (!str_starts_with($pdfBytes, '%PDF')) {
            throw new \RuntimeException('Not a PDF payload (missing %PDF header)');
        }

        $sha = hash('sha256', $pdfBytes);
        $existing = $this->queryRows(
            'SELECT id, resume_external_id, title, sha256, size_bytes,'
            . ' captured_at::text AS captured_at, source, original_filename'
            . ' FROM resume_pdf_versions'
            . ' WHERE resume_external_id = ' . $this->q($resumeExternalId)
            . ' AND sha256 = ' . $this->q($sha)
            . ' LIMIT 1',
        );
        if ($existing !== []) {
            return ['version' => $this->map($existing[0]), 'created' => false];
        }

        $filename = trim($originalFilename);
        if ($filename === '') {
            $safe = preg_replace('/[^\p{L}\p{N}\-_ .]+/u', '_', $title) ?: 'resume';
            $filename = trim($safe, '._ ') . '.pdf';
        }
        $captured = gmdate('c');
        $hex = bin2hex($pdfBytes);
        $sql = 'INSERT INTO resume_pdf_versions'
            . ' (resume_external_id, title, sha256, size_bytes, captured_at, source, original_filename, pdf)'
            . ' VALUES ('
            . $this->q($resumeExternalId) . ', '
            . $this->q($title) . ', '
            . $this->q($sha) . ', '
            . strlen($pdfBytes) . ', '
            . $this->q($captured) . '::timestamptz, '
            . $this->q($source) . ', '
            . $this->q($filename) . ', '
            . "decode(" . $this->q($hex) . ", 'hex')"
            . ') RETURNING id;';
        $out = trim($this->execSql($sql));
        $id = (int) $out;
        if ($id <= 0) {
            throw new \RuntimeException('Postgres insert did not return id');
        }

        return [
            'version' => new ResumePdfVersion(
                $id,
                $resumeExternalId,
                $title,
                $sha,
                strlen($pdfBytes),
                $captured,
                $source,
                $filename,
            ),
            'created' => true,
        ];
    }

    public function listForResume(string $resumeExternalId): array
    {
        $rows = $this->queryRows(
            'SELECT id, resume_external_id, title, sha256, size_bytes,'
            . ' captured_at::text AS captured_at, source, original_filename'
            . ' FROM resume_pdf_versions'
            . ' WHERE resume_external_id = ' . $this->q(trim($resumeExternalId))
            . ' ORDER BY captured_at DESC, id DESC',
        );
        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->map($row);
        }

        return $out;
    }

    public function countsByResume(): array
    {
        $rows = $this->queryRows(
            'SELECT resume_external_id, COUNT(*)::text AS n'
            . ' FROM resume_pdf_versions GROUP BY resume_external_id',
        );
        $out = [];
        foreach ($rows as $row) {
            $id = (string) ($row['resume_external_id'] ?? '');
            if ($id !== '') {
                $out[$id] = (int) ($row['n'] ?? 0);
            }
        }

        return $out;
    }

    public function get(int $id): ?ResumePdfVersion
    {
        $rows = $this->queryRows(
            'SELECT id, resume_external_id, title, sha256, size_bytes,'
            . ' captured_at::text AS captured_at, source, original_filename'
            . ' FROM resume_pdf_versions WHERE id = ' . $id . ' LIMIT 1',
        );

        return $rows === [] ? null : $this->map($rows[0]);
    }

    public function getBytes(int $id): ?string
    {
        $sql = 'SELECT encode(pdf, \'hex\') FROM resume_pdf_versions WHERE id = ' . $id . ' LIMIT 1;';
        $hex = trim($this->execSql($sql));
        if ($hex === '' || !ctype_xdigit($hex)) {
            return null;
        }
        $bytes = hex2bin($hex);

        return ($bytes !== false && $bytes !== '') ? $bytes : null;
    }

    private function ensureSchema(): void
    {
        $this->execSql(
            "CREATE TABLE IF NOT EXISTS resume_pdf_versions (\n"
            . "  id bigserial PRIMARY KEY,\n"
            . "  resume_external_id varchar(64) NOT NULL,\n"
            . "  title varchar(512) NOT NULL DEFAULT '',\n"
            . "  sha256 char(64) NOT NULL,\n"
            . "  size_bytes bigint NOT NULL,\n"
            . "  captured_at timestamptz NOT NULL,\n"
            . "  source varchar(64) NOT NULL DEFAULT 'hh_converter_pdf',\n"
            . "  original_filename varchar(512) NOT NULL DEFAULT '',\n"
            . "  pdf bytea NOT NULL,\n"
            . "  CONSTRAINT uq_resume_pdf_versions_resume_sha UNIQUE (resume_external_id, sha256)\n"
            . ");\n"
            . "CREATE INDEX IF NOT EXISTS ix_resume_pdf_versions_resume_captured\n"
            . "  ON resume_pdf_versions (resume_external_id, captured_at DESC);\n",
        );
    }

    private function q(string $value): string
    {
        return "'" . str_replace("'", "''", $value) . "'";
    }

    /** @return array<string, string> */
    private function psqlEnv(): array
    {
        $env = [];
        foreach (getenv() ?: [] as $k => $v) {
            if (is_string($k) && is_string($v)) {
                $env[$k] = $v;
            }
        }
        $env['PGPASSWORD'] = $this->password;
        $env['PGOPTIONS'] = '-c client_min_messages=warning';

        return $env;
    }

    /**
     * SQL через stdin — большие BYTEA/hex не упираются в ARG_MAX.
     *
     * @param list<string> $extraArgs
     */
    private function runPsql(string $sql, array $extraArgs = []): string
    {
        $cmd = array_merge([
            $this->psqlBin,
            '-h', $this->host,
            '-p', (string) $this->port,
            '-U', $this->user,
            '-d', $this->database,
            '-v', 'ON_ERROR_STOP=1',
        ], $extraArgs);
        $desc = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open($cmd, $desc, $pipes, null, $this->psqlEnv());
        if (!is_resource($proc)) {
            throw new \RuntimeException('Cannot start psql');
        }
        fwrite($pipes[0], $sql);
        if (!str_ends_with($sql, "\n")) {
            fwrite($pipes[0], "\n");
        }
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]) ?: '';
        $stderr = stream_get_contents($pipes[2]) ?: '';
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        if ($code !== 0) {
            throw new \RuntimeException('psql failed: ' . trim($stderr !== '' ? $stderr : $stdout));
        }

        return $stdout;
    }

    private function execSql(string $sql): string
    {
        return $this->runPsql($sql, ['-At']);
    }

    /** @return list<array<string, string>> */
    private function queryRows(string $sql): array
    {
        $stdout = $this->runPsql($sql, ['--csv']);
        $lines = preg_split("/\r\n|\n|\r/", trim($stdout)) ?: [];
        if ($lines === [] || $lines[0] === '') {
            return [];
        }
        $headers = str_getcsv($lines[0]);
        $rows = [];
        for ($i = 1, $n = count($lines); $i < $n; $i++) {
            if ($lines[$i] === '') {
                continue;
            }
            $cols = str_getcsv($lines[$i]);
            $row = [];
            foreach ($headers as $j => $h) {
                $row[$h] = (string) ($cols[$j] ?? '');
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /** @param array<string, string> $row */
    private function map(array $row): ResumePdfVersion
    {
        return new ResumePdfVersion(
            (int) $row['id'],
            (string) $row['resume_external_id'],
            (string) $row['title'],
            (string) $row['sha256'],
            (int) $row['size_bytes'],
            (string) $row['captured_at'],
            (string) $row['source'],
            (string) $row['original_filename'],
        );
    }
}
