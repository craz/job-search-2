<?php
declare(strict_types=1);

/**
 * Обход однопоточного php -S: JSON статуса job для busy-poll.
 * Usage: php scripts/ui_job_status.php
 */

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

use JobSearch\Infrastructure\Job\JobBusy;

$busy = JobBusy::fromProjectRoot($root);
$snap = $busy->read();
$snap['busy'] = $busy->isBusy();
echo json_encode($snap, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
echo "\n";
exit(0);
