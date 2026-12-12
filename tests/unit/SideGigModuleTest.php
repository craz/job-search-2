<?php
declare(strict_types=1);

/**
 * Регрессии модуля подработок T06.1 (без сети / DevAI / Playwright).
 * Run: php tests/unit/SideGigModuleTest.php
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use JobSearch\Application\SideGig\HeuristicSideGigScoring;
use JobSearch\Application\SideGig\HhSideGigSerpUrl;
use JobSearch\Application\SideGig\HourlyRateCalculator;
use JobSearch\Application\SideGig\ScoreSideGigs;
use JobSearch\Application\SideGig\SideGigAssessmentStore;
use JobSearch\Application\SideGig\SideGigOfferStore;
use JobSearch\Application\SideGig\SideGigProfileCatalog;
use JobSearch\Application\SideGig\SideGigSalaryFacts;
use JobSearch\Application\SideGig\SideGigVerdictParser;
use JobSearch\Domain\SideGig\SideGigOfferStatus;
use JobSearch\Domain\SideGig\SideGigQuery;
use JobSearch\Domain\SideGig\SideGigScoringApi;
use JobSearch\Infrastructure\Cache\Cache;
use JobSearch\Infrastructure\Cache\CacheEntry;

$failed = 0;
$assert = static function (bool $cond, string $msg) use (&$failed): void {
    if ($cond) {
        echo "OK  $msg\n";

        return;
    }
    $failed++;
    echo "FAIL $msg\n";
};

$root = dirname(__DIR__, 2);
$catalog = SideGigProfileCatalog::load($root);
$profiles = $catalog->list();
$assert(count($profiles) === 10, '10 search profiles');
$assert($catalog->get('pm_delivery') !== null, 'pm_delivery exists');

$q = $catalog->queryFor('php_web', 1);
$url = HhSideGigSerpUrl::build($q);
$assert(str_contains($url, 'employment_form=PROJECT'), 'URL has PROJECT');
$assert(str_contains($url, 'employment_form=PART'), 'URL has PART');
$assert(str_contains($url, 'work_format=REMOTE'), 'URL has REMOTE');
$assert(str_contains($url, 'order_by=publication_time'), 'URL order_by');
$assert(str_contains($url, 'page=1'), 'URL page=1');
$assert(!str_contains($url, 'resume='), 'URL without resume= (not suitable)');

$salary = new SideGigSalaryFacts();
$parsed = $salary->parse('от 2 000 до 3 500 ₽ за час, на руки');
$assert($parsed['currency'] === 'RUB', 'salary currency RUB');
$assert($parsed['pay_period'] === 'hour', 'salary pay_period hour');
$assert($parsed['tax'] === 'net', 'salary tax net');
$assert($parsed['budget_from'] !== null && $parsed['budget_to'] !== null, 'salary range');

$hourly = new HourlyRateCalculator();
$h1 = $hourly->calculate(2000.0, 3000.0, 'RUB', 'hour', null);
$assert($h1['hourly_rate'] === 2500.0, 'hourly from pay_period=hour midpoint');
$h2 = $hourly->calculate(50000.0, null, 'RUB', 'project', 40.0);
$assert($h2['hourly_rate'] === 1250.0, 'hourly budget/effort');
$h3 = $hourly->calculate(null, null, null, null, null);
$assert($h3['hourly_rate'] === null, 'hourly unknown without data');

$parser = new SideGigVerdictParser();
$verdict = $parser->parse('{"recommendation":"APPLY","competence_fit":0.8,"economic_attractiveness":0.7,"pay_urgency":0.6,"confidence":0.9,"scores":{"competence":0.8,"economics":0.7,"pay_speed":0.6,"effort":0.5,"feasibility":0.8,"compatibility":0.7,"risks":0.6,"prospects":0.5},"reason":"ok","unknowns":["budget"],"questions_to_client":["срок?"],"assumptions":[]}');
$assert($verdict['recommendation'] === 'APPLY', 'verdict APPLY');
$assert($verdict['unknowns'] === ['budget'], 'verdict unknowns');

/** @var array<string, array<string, mixed>> $mem */
$mem = [];
$cache = new class ($mem) implements Cache {
    /** @param array<string, array<string, mixed>> $store */
    public function __construct(private array &$store) {}

    public function get(string $key): ?CacheEntry
    {
        if (!isset($this->store[$key])) {
            return null;
        }

        return new CacheEntry($this->store[$key], time());
    }

    public function set(string $key, mixed $payload): void
    {
        $this->store[$key] = is_array($payload) ? $payload : ['value' => $payload];
    }

    public function delete(string $key): void
    {
        unset($this->store[$key]);
    }
};

$offers = new SideGigOfferStore($cache);
$offers->upsert([
    'source' => 'hh',
    'external_id' => '111',
    'title' => 'Test gig',
    'status' => 'found',
    'contour' => 'sidegig',
]);
$row = $offers->get('hh', '111');
$assert(is_array($row) && ($row['title'] ?? '') === 'Test gig', 'offer upsert');
$assert(SideGigOfferStatus::normalize('SCORED') === 'scored', 'status normalize');
$offers->setStatus('hh', '111', 'shortlisted', 100000.0, '2026-12-20', null);
$row2 = $offers->get('hh', '111');
$assert(($row2['status'] ?? '') === 'shortlisted', 'status shortlisted');
$assert((float) ($row2['agreed_amount'] ?? 0) === 100000.0, 'agreed_amount');

// Direct query builder defaults
$q2 = new SideGigQuery(text: 'PHP', page: 0);
$url2 = HhSideGigSerpUrl::build($q2);
$assert(str_contains($url2, 'text=PHP') || str_contains($url2, 'text='), 'query text');

$assert(HeuristicSideGigScoring::isHeuristicAssessment([
    'scoring_source' => HeuristicSideGigScoring::SOURCE,
]) === true, 'heuristic by scoring_source');
$assert(HeuristicSideGigScoring::isHeuristicAssessment([
    'scoring_source' => 'job-search-2-sidegigs',
    'model' => 'devai/auto',
]) === false, 'devai assessment not heuristic');

$assessments = new SideGigAssessmentStore($cache);
$assessments->put([
    'source' => 'hh',
    'external_id' => '111',
    'scoring_source' => HeuristicSideGigScoring::SOURCE,
    'model' => 'heuristic',
    'recommendation' => 'MAYBE',
]);
$fakeScoring = new class implements SideGigScoringApi {
    public int $calls = 0;

    public function scoreOffer(array $offer): array
    {
        $this->calls++;

        return [
            'source' => (string) ($offer['source'] ?? 'hh'),
            'external_id' => (string) ($offer['external_id'] ?? ''),
            'scoring_source' => 'job-search-2-sidegigs',
            'model' => 'devai/auto',
            'recommendation' => 'SKIP',
            'composite_score' => 0.2,
        ];
    }
};
$scoreUc = new ScoreSideGigs($offers, $assessments, $fakeScoring);
$rescore = $scoreUc->scorePending(5, false);
$assert($rescore['scored'] === 1, 'heuristic queued for DevAI rescore');
$assert($fakeScoring->calls === 1, 'scoring called once for heuristic');
$after = $assessments->get('hh', '111');
$assert(is_array($after) && ($after['recommendation'] ?? '') === 'SKIP', 'devai verdict stored');
$rescore2 = $scoreUc->scorePending(5, false);
$assert($rescore2['scored'] === 0 && $fakeScoring->calls === 1, 'devai verdict not rescored again');

echo $failed === 0 ? "ALL PASSED\n" : "FAILED=$failed\n";
exit($failed === 0 ? 0 : 1);
