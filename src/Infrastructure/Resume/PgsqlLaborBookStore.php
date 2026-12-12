<?php
declare(strict_types=1);

namespace JobSearch\Infrastructure\Resume;

use JobSearch\Infrastructure\Config\Config;

/**
 * Официальная выписка СТД-Р (электронная трудовая) в Core Postgres.
 * Документ: labor_book_extracts (BYTEA + путь к файлу).
 * Записи: labor_book_records (std-события + периоды до 31.12.2019).
 */
final class PgsqlLaborBookStore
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
            return new self('172.20.0.7', 5432, 'job_search', 'job_search', 'job_search');
        }

        return self::fromConfig(\JobSearch\Infrastructure\Config\Env::load($envFile));
    }

    /**
     * @param array{
     *   last_name: string,
     *   first_name: string,
     *   middle_name?: string,
     *   birth_date?: string|null,
     *   snils?: string|null,
     *   electronic_labor_statement_on?: string|null,
     *   issued_on?: string|null
     * } $person
     * @param list<array<string, mixed>> $stdRecords
     * @param list<array<string, mixed>> $historyPeriods
     *
     * @return array{ok: bool, created: bool, extract_id: int, sha256: string, records: int, file_path: string}
     */
    public function importExtract(
        string $filePath,
        string $pdfBytes,
        array $person,
        array $stdRecords,
        array $historyPeriods,
    ): array {
        if ($pdfBytes === '' || !str_starts_with($pdfBytes, '%PDF')) {
            throw new \InvalidArgumentException('Not a PDF payload');
        }

        $sha = hash('sha256', $pdfBytes);
        $existing = $this->queryRows(
            'SELECT id FROM labor_book_extracts WHERE sha256 = ' . $this->q($sha) . ' LIMIT 1',
        );
        if ($existing !== []) {
            $id = (int) ($existing[0]['id'] ?? 0);

            return [
                'ok' => true,
                'created' => false,
                'extract_id' => $id,
                'sha256' => $sha,
                'records' => $this->countRecords($id),
                'file_path' => $filePath,
                'message' => 'Такой PDF уже в БД (sha256) — повторно не писал.',
            ];
        }

        $hex = bin2hex($pdfBytes);
        $sql = 'INSERT INTO labor_book_extracts ('
            . 'source_filename, file_path, sha256, size_bytes, issued_on,'
            . ' last_name, first_name, middle_name, birth_date, snils,'
            . ' electronic_labor_statement_on, pdf'
            . ') VALUES ('
            . $this->q(basename($filePath)) . ', '
            . $this->q($filePath) . ', '
            . $this->q($sha) . ', '
            . strlen($pdfBytes) . ', '
            . $this->dateOrNull($person['issued_on'] ?? null) . ', '
            . $this->q((string) ($person['last_name'] ?? '')) . ', '
            . $this->q((string) ($person['first_name'] ?? '')) . ', '
            . $this->q((string) ($person['middle_name'] ?? '')) . ', '
            . $this->dateOrNull($person['birth_date'] ?? null) . ', '
            . $this->q((string) ($person['snils'] ?? '')) . ', '
            . $this->dateOrNull($person['electronic_labor_statement_on'] ?? null) . ', '
            . 'decode(' . $this->q($hex) . ", 'hex')"
            . ') RETURNING id;';
        $extractId = (int) trim($this->execSql($sql));
        if ($extractId <= 0) {
            throw new \RuntimeException('labor_book_extracts insert failed');
        }

        $n = 0;
        foreach ($stdRecords as $row) {
            $this->insertStd($extractId, $row);
            $n++;
        }
        foreach ($historyPeriods as $row) {
            $this->insertHistory($extractId, $row);
            $n++;
        }

        return [
            'ok' => true,
            'created' => true,
            'extract_id' => $extractId,
            'sha256' => $sha,
            'records' => $n,
            'file_path' => $filePath,
            'message' => "Импортировано: extract #{$extractId}, записей {$n}.",
        ];
    }

    /** @param array<string, mixed> $row */
    private function insertStd(int $extractId, array $row): void
    {
        $sql = 'INSERT INTO labor_book_records ('
            . 'extract_id, section, seq_no, employer_name, sfr_reg_number,'
            . ' event_date, event_type, position_text, function_code, dismissal_reason,'
            . ' document_name, document_date, document_number'
            . ') VALUES ('
            . $extractId . ', '
            . $this->q('std') . ', '
            . (int) ($row['seq_no'] ?? 0) . ', '
            . $this->q((string) ($row['employer_name'] ?? '')) . ', '
            . $this->nullableText($row['sfr_reg_number'] ?? null) . ', '
            . $this->dateOrNull($row['event_date'] ?? null) . ', '
            . $this->nullableText($row['event_type'] ?? null) . ', '
            . $this->nullableText($row['position_text'] ?? null) . ', '
            . $this->nullableText($row['function_code'] ?? null) . ', '
            . $this->nullableText($row['dismissal_reason'] ?? null) . ', '
            . $this->nullableText($row['document_name'] ?? null) . ', '
            . $this->dateOrNull($row['document_date'] ?? null) . ', '
            . $this->nullableText($row['document_number'] ?? null)
            . ');';
        $this->execSql($sql);
    }

    /** @param array<string, mixed> $row */
    private function insertHistory(int $extractId, array $row): void
    {
        $sql = 'INSERT INTO labor_book_records ('
            . 'extract_id, section, seq_no, employer_name, sfr_reg_number,'
            . ' period_from, period_to'
            . ') VALUES ('
            . $extractId . ', '
            . $this->q('history') . ', '
            . (int) ($row['seq_no'] ?? 0) . ', '
            . $this->q((string) ($row['employer_name'] ?? '')) . ', '
            . $this->nullableText($row['sfr_reg_number'] ?? null) . ', '
            . $this->dateOrNull($row['period_from'] ?? null) . ', '
            . $this->dateOrNull($row['period_to'] ?? null)
            . ');';
        $this->execSql($sql);
    }

    private function countRecords(int $extractId): int
    {
        $out = trim($this->execSql(
            'SELECT COUNT(*) FROM labor_book_records WHERE extract_id = ' . $extractId,
        ));

        return (int) $out;
    }

    private function ensureSchema(): void
    {
        $this->execSql(
            "CREATE TABLE IF NOT EXISTS labor_book_extracts (\n"
            . "  id bigserial PRIMARY KEY,\n"
            . "  source_filename varchar(512) NOT NULL,\n"
            . "  file_path text NOT NULL,\n"
            . "  sha256 char(64) NOT NULL,\n"
            . "  size_bytes bigint NOT NULL,\n"
            . "  issued_on date,\n"
            . "  last_name text NOT NULL DEFAULT '',\n"
            . "  first_name text NOT NULL DEFAULT '',\n"
            . "  middle_name text NOT NULL DEFAULT '',\n"
            . "  birth_date date,\n"
            . "  snils text NOT NULL DEFAULT '',\n"
            . "  electronic_labor_statement_on date,\n"
            . "  pdf bytea NOT NULL,\n"
            . "  imported_at timestamptz NOT NULL DEFAULT now(),\n"
            . "  CONSTRAINT uq_labor_book_extracts_sha UNIQUE (sha256)\n"
            . ");\n"
            . "CREATE TABLE IF NOT EXISTS labor_book_records (\n"
            . "  id bigserial PRIMARY KEY,\n"
            . "  extract_id bigint NOT NULL REFERENCES labor_book_extracts(id) ON DELETE CASCADE,\n"
            . "  section text NOT NULL CHECK (section IN ('std', 'history')),\n"
            . "  seq_no int NOT NULL,\n"
            . "  employer_name text NOT NULL,\n"
            . "  sfr_reg_number text,\n"
            . "  event_date date,\n"
            . "  event_type text,\n"
            . "  position_text text,\n"
            . "  function_code text,\n"
            . "  dismissal_reason text,\n"
            . "  document_name text,\n"
            . "  document_date date,\n"
            . "  document_number text,\n"
            . "  period_from date,\n"
            . "  period_to date,\n"
            . "  raw_note text,\n"
            . "  CONSTRAINT uq_labor_book_records_extract_section_seq UNIQUE (extract_id, section, seq_no)\n"
            . ");\n"
            . "CREATE INDEX IF NOT EXISTS ix_labor_book_records_extract\n"
            . "  ON labor_book_records (extract_id, section, seq_no);\n"
            . "CREATE INDEX IF NOT EXISTS ix_labor_book_records_employer\n"
            . "  ON labor_book_records (employer_name);\n",
        );
    }

    private function q(string $value): string
    {
        return "'" . str_replace("'", "''", $value) . "'";
    }

    private function nullableText(mixed $value): string
    {
        if ($value === null) {
            return 'NULL';
        }
        $s = trim((string) $value);

        return $s === '' ? 'NULL' : $this->q($s);
    }

    private function dateOrNull(mixed $value): string
    {
        if ($value === null) {
            return 'NULL';
        }
        $s = trim((string) $value);
        if ($s === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) {
            return 'NULL';
        }

        return $this->q($s) . '::date';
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

    /** @param list<string> $extraArgs */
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
}
