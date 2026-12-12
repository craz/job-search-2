<?php
declare(strict_types=1);

namespace JobSearch\Infrastructure\Postgres;

use JobSearch\Infrastructure\Config\Config;
use JobSearch\Infrastructure\Config\Env;

/**
 * Тонкий клиент Core Postgres через psql CLI (в PHP нет pdo_pgsql).
 * SQL — через stdin, чтобы большие JSON/BYTEA не упирались в ARG_MAX.
 */
final class PgsqlCli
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

        return self::fromConfig(Env::load($envFile));
    }

    public function quote(string $value): string
    {
        return "'" . str_replace("'", "''", $value) . "'";
    }

    /**
     * Выполнить SQL, вернуть stdout (trimmed).
     *
     * @param list<string> $extraArgs
     */
    public function exec(string $sql, array $extraArgs = []): string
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
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        if ($code !== 0) {
            $err = trim((string) $stderr);
            if ($err === '') {
                $err = trim((string) $stdout);
            }
            throw new \RuntimeException('psql failed: ' . ($err !== '' ? $err : 'exit ' . $code));
        }

        return is_string($stdout) ? $stdout : '';
    }

    /**
     * SELECT → строки ассоциативных массивов (CSV с заголовком).
     *
     * @return list<array<string, string>>
     */
    public function queryRows(string $sql): array
    {
        $out = $this->exec($sql, ['--csv']);
        $lines = preg_split("/\r\n|\n|\r/", trim($out)) ?: [];
        if ($lines === [] || $lines[0] === '') {
            return [];
        }
        $header = str_getcsv(array_shift($lines));
        $rows = [];
        foreach ($lines as $line) {
            if ($line === '') {
                continue;
            }
            $cols = str_getcsv($line);
            $row = [];
            foreach ($header as $i => $name) {
                $row[(string) $name] = (string) ($cols[$i] ?? '');
            }
            $rows[] = $row;
        }

        return $rows;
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
}
