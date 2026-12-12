<?php
declare(strict_types=1);

/**
 * Догон DevAI: все неоценённые по TPM/PM/PHP, мелкими пачками с логом.
 * Usage: php scripts/score_catchup_all.php
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use JobSearch\Application\Vacancy\ListForResume;
use JobSearch\Application\Vacancy\ScoreTen;
use JobSearch\Application\Vacancy\SyncResumeContext;
use JobSearch\Application\Vacancy\VacancyResumeOwnerStore;
use JobSearch\Application\Vacancy\VacancyTrashStore;
use JobSearch\Infrastructure\Cache\CacheFactory;
use JobSearch\Infrastructure\Config\Env;
use JobSearch\Infrastructure\Core\CurlCoreClient;
use JobSearch\Infrastructure\Scoring\LocalDevAiScoring;

$root = dirname(__DIR__);
$c = Env::load($root . '/.env');
$core = CurlCoreClient::fromConfig($c);
$cache = CacheFactory::fromProjectRoot($root);
$scoring = LocalDevAiScoring::fromConfig($c, $core, $root);
$st = new ScoreTen(
    $core,
    $scoring,
    new SyncResumeContext($core, $cache),
    new VacancyResumeOwnerStore($cache),
    new ListForResume($core, new VacancyTrashStore($cache)),
);

$labels = [
    'd511f1d1ff1145b22e0039ed1f4e6946685076' => 'TPM',
    'f3e5e5f7ff0f50d3e50039ed1f4436664d7338' => 'PM',
    'd7cf4e9eff11521f2e0039ed1f504a67754631' => 'PHP',
];

$total = 0;
$batch = 5;
$emptyPasses = 0;

echo date('H:i:s') . " start catch-up batch={$batch}\n";
flush();

while ($emptyPasses < 2) {
    $passScored = 0;
    foreach ($labels as $resumeId => $label) {
        $t0 = microtime(true);
        $r = $st->forResume($resumeId, $batch);
        $n = (int) ($r['enqueued'] ?? 0);
        $passScored += $n;
        $total += $n;
        $sec = round(microtime(true) - $t0, 1);
        $rawFailed = (int) (($r['raw']['failed'] ?? 0));
        echo date('H:i:s')
            . " {$label} enqueued={$n} failed={$rawFailed} total={$total} sec={$sec}"
            . ' ok=' . (int) !empty($r['ok'])
            . ' | ' . ($r['message'] ?? '')
            . "\n";
        flush();
        if ($n === 0 && empty($r['ok']) && $rawFailed > 0) {
            echo date('H:i:s') . " STOP: scoring failing ({$r['message']})\n";
            echo "DONE total_scored={$total} aborted=1\n";
            exit(1);
        }
    }
    if ($passScored === 0) {
        $emptyPasses++;
        echo date('H:i:s') . " empty pass {$emptyPasses}/2\n";
        flush();
    } else {
        $emptyPasses = 0;
    }
}

echo "DONE total_scored={$total}\n";
