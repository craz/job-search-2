<?php
declare(strict_types=1);

namespace JobSearch\Infrastructure\Job;

/**
 * Операционный хвост для Grafana: timestamped строки в data/cache/ops_events.log.
 * Пишут apply (pace/captcha/прогресс) и sync_live_jobs заливает в ui_ops_log.
 */
final class OpsEventLog
{
    private const MAX_BYTES = 2_000_000;

    public static function pathFromProjectRoot(string $projectRoot): string
    {
        return rtrim($projectRoot, '/') . '/data/cache/ops_events.log';
    }

    /** Корень репо относительно этого файла: src/Infrastructure/Job → ../../.. */
    public static function defaultPath(): string
    {
        return self::pathFromProjectRoot(dirname(__DIR__, 3));
    }

    public static function append(string $source, string $line): void
    {
        $source = trim($source) !== '' ? trim($source) : 'ops';
        $text = trim(preg_replace('/\s+/u', ' ', $line) ?? $line);
        if ($text === '') {
            return;
        }
        $path = self::defaultPath();
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return;
        }
        $stamp = gmdate('Y-m-d H:i:s') . 'Z';
        $row = '[' . $stamp . '] ' . $source . ' ' . mb_substr($text, 0, 1500) . "\n";
        @file_put_contents($path, $row, FILE_APPEND | LOCK_EX);
        self::trimIfHuge($path);
    }

    private static function trimIfHuge(string $path): void
    {
        $size = @filesize($path);
        if ($size === false || $size < self::MAX_BYTES) {
            return;
        }
        $fh = @fopen($path, 'cb+');
        if ($fh === false) {
            return;
        }
        try {
            if (!flock($fh, LOCK_EX)) {
                return;
            }
            $raw = stream_get_contents($fh);
            if (!is_string($raw) || strlen($raw) < self::MAX_BYTES) {
                return;
            }
            $keep = substr($raw, -intdiv(self::MAX_BYTES, 2));
            $nl = strpos($keep, "\n");
            if ($nl !== false) {
                $keep = substr($keep, $nl + 1);
            }
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, $keep);
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }
}
