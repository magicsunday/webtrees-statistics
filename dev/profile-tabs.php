<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

/*
 * Live per-tab / per-card performance harness.
 *
 * Boots webtrees against the running site's own database and times every
 * Statistic method a tab template calls, reporting wall-clock milliseconds and
 * the SQL query count per card, and the memory peak of the process per tab. A
 * card that runs few queries but burns many milliseconds is doing the work in
 * the database (or PHP), which is the signature of an optimiser trap such as a
 * LATERAL-re-evaluated derived join.
 *
 * Run it inside the PHP container that serves the site (it reads that site's
 * data/config.ini.php), e.g.:
 *
 *     php dev/profile-tabs.php [options] <TreeName> [tab]
 *
 *   <TreeName>  required — the tree to profile (matched by gedcom name)
 *   [tab]       optional — one of: overview names life-span family places tree-health
 *
 * Options:
 *
 *   --guest           run without a login, so the privacy paths of a visitor
 *                     are measured. Without it the first administrator logs in.
 *   --card=NAME       run only the named card. NAME is the label of a row, with
 *                     or without its argument list (getTopSurnames or
 *                     getTopSurnames(15)). Repeat the option for several cards.
 *   --skip=NAME       leave the named card out, the same spelling as --card.
 *                     Repeat the option for several cards.
 *   --timeout=SECONDS limit each card to SECONDS of database time. A card over
 *                     the limit is reported as not finished and the run goes on.
 *                     The limit is a statement limit of the database (MariaDB
 *                     max_statement_time, MySQL max_execution_time of a
 *                     SELECT), so time spent in PHP is not covered.
 *
 * Each tab also reports wall time and PHP process CPU time (user + system)
 * over the same profiling loop. CPU time does not include work in the
 * database server, wall time includes waiting for it and profiler overhead.
 * Bootstrapping, routing and template rendering are not measured. This CLI
 * diagnostic does not establish a web worker's effective execution timeout.
 *
 * The memory peak is the peak of this process since the start of the tab, so
 * run one tab per process to read the peak of that tab alone. The reader that
 * the tabs share per request lives for the whole run and counts into it.
 *
 * Override the webtrees root with WEBTREES_ROOT=/path when the layout differs
 * from the default `<root>/vendor/magicsunday/webtrees-statistics/dev`.
 *
 * Dev tooling only — never executed by the module runtime or by CI, but linted
 * and type-checked by it (ci:test:php:lint, ci:test:php:phpstan:glue).
 */

use Aura\Router\RouterContainer;
use Fisharebest\Webtrees\Auth;
use Fisharebest\Webtrees\Contracts\UserInterface;
use Fisharebest\Webtrees\DB;
use Fisharebest\Webtrees\Gedcom;
use Fisharebest\Webtrees\Http\Routes\WebRoutes;
use Fisharebest\Webtrees\I18N;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Services\ModuleService;
use Fisharebest\Webtrees\Services\TreeService;
use Fisharebest\Webtrees\Services\UserService;
use Fisharebest\Webtrees\Tree;
use Fisharebest\Webtrees\Webtrees;
use MagicSunday\Webtrees\Statistic\Module;
use MagicSunday\Webtrees\Statistic\Statistic;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\ServerRequestInterface;

// This dev script lives in the global namespace, so `use function` for global
// built-ins (count, sprintf, …) would be a no-op and trigger a PHP warning;
// the built-ins are called unqualified instead.

$root = is_string(getenv('WEBTREES_ROOT')) && (getenv('WEBTREES_ROOT') !== '')
    ? getenv('WEBTREES_ROOT')
    : dirname(__DIR__, 4);

$core = $root . '/vendor/fisharebest/webtrees';

require $root . '/vendor/autoload.php';

(new Webtrees())->bootstrap();
I18N::init('en-US', true);

$config = parse_ini_file($core . '/data/config.ini.php');

if ($config === false) {
    fwrite(STDERR, "Cannot read data/config.ini.php under {$core}.\n");
    exit(1);
}

DB::connect(
    driver: $config['dbtype'] ?? DB::MYSQL,
    host: (string) $config['dbhost'],
    port: (string) $config['dbport'],
    database: (string) $config['dbname'],
    username: (string) $config['dbuser'],
    password: (string) $config['dbpass'],
    prefix: (string) $config['tblpfx'],
    key: '',
    certificate: '',
    ca: '',
    verify_certificate: false,
);

I18N::init('en-US');
(new Gedcom())->registerTags(Registry::elementFactory(), true);

/**
 * Reads a repeatable long option of getopt() as a list of strings.
 *
 * @param array<string, string|false|list<string|false>> $options The result of getopt()
 * @param string                                          $name    The option name
 *
 * @return list<string>
 */
function listOption(array $options, string $name): array
{
    $value = $options[$name] ?? [];
    $items = is_array($value) ? $value : [$value];
    $list  = [];

    foreach ($items as $item) {
        if (is_string($item) && ($item !== '')) {
            $list[] = $item;
        }
    }

    return $list;
}

/**
 * Applies the per-card statement limit and says how it was set.
 *
 * @param int $seconds The limit in seconds, 0 for none
 *
 * @return string The note to print, empty when no limit was asked for
 */
function applyTimeLimit(int $seconds): string
{
    if ($seconds <= 0) {
        return '';
    }

    $connection = DB::connection();
    $row        = $connection->selectOne('SELECT VERSION() AS version');
    $version    = is_object($row) ? (string) ($row->version ?? '') : '';

    if (stripos($version, 'MariaDB') !== false) {
        $connection->statement('SET SESSION max_statement_time = ' . $seconds);

        return sprintf('time limit %d s per card (MariaDB max_statement_time)', $seconds);
    }

    if ($connection->getDriverName() === 'mysql') {
        $connection->statement('SET SESSION max_execution_time = ' . ($seconds * 1000));

        return sprintf('time limit %d s per card (MySQL max_execution_time, SELECT only)', $seconds);
    }

    return 'time limit ignored, this database has no statement limit';
}

/**
 * Tells whether an error is the database cutting a statement at the time limit.
 *
 * @param Throwable $exception The error of a card
 *
 * @return bool
 */
function isTimeLimitError(Throwable $exception): bool
{
    $message = strtolower($exception->getMessage());

    return str_contains($message, 'query was interrupted')
        || str_contains($message, 'maximum statement execution time')
        || str_contains($message, 'query execution was interrupted');
}

/**
 * Reduces a card label to its method name, so `getTopSurnames(15)` matches
 * `getTopSurnames`.
 *
 * @param string $label The label of a row or a name given on the command line
 *
 * @return string
 */
function cardName(string $label): string
{
    $position = strpos($label, '(');

    return ($position === false) ? $label : substr($label, 0, $position);
}

/**
 * Cumulative user and system CPU time of this PHP process, in microseconds.
 * A missing or unavailable counter must not be reported as zero CPU time.
 *
 * @return int|null The CPU time, or null when it is not available
 */
function processCpuMicroseconds(): ?int
{
    if (!function_exists('getrusage')) {
        return null;
    }

    $usage = getrusage();

    if ($usage === false) {
        return null;
    }

    $userSeconds   = $usage['ru_utime.tv_sec'] ?? null;
    $systemSeconds = $usage['ru_stime.tv_sec'] ?? null;
    $userMicros    = $usage['ru_utime.tv_usec'] ?? null;
    $systemMicros  = $usage['ru_stime.tv_usec'] ?? null;

    if (
        !is_int($userSeconds)
        || !is_int($systemSeconds)
        || !is_int($userMicros)
        || !is_int($systemMicros)
    ) {
        return null;
    }

    return ($userSeconds + $systemSeconds) * 1_000_000 + $userMicros + $systemMicros;
}

$options  = getopt('', ['guest', 'card:', 'skip:', 'timeout:'], $firstOperand);
$operands = array_slice($argv ?? [], $firstOperand);
$treeName = $operands[0] ?? '';
$only     = $operands[1] ?? '';

if ($treeName === '') {
    fwrite(STDERR, "Usage: php dev/profile-tabs.php [--guest] [--card=NAME] [--skip=NAME] [--timeout=SECONDS] <TreeName> [tab]\n");
    exit(1);
}

$guest        = array_key_exists('guest', $options);
$onlyCards    = array_map(cardName(...), listOption($options, 'card'));
$skipCards    = array_map(cardName(...), listOption($options, 'skip'));
$timeoutValue = listOption($options, 'timeout')[0] ?? '0';
$timeout      = ctype_digit($timeoutValue) ? (int) $timeoutValue : 0;

if (!$guest) {
    // Log in as an administrator so the profiled methods see the same privacy
    // universe the viewing maintainer does.
    foreach ((new UserService())->all() as $user) {
        if ($user->getPreference(UserInterface::PREF_IS_ADMINISTRATOR) === '1') {
            Auth::login($user);
            break;
        }
    }
}

$tree = null;

foreach (Registry::container()->get(TreeService::class)->all() as $candidate) {
    if ($candidate->name() === $treeName) {
        $tree = $candidate;
        break;
    }
}

if ($tree === null) {
    fwrite(STDERR, "Tree '{$treeName}' not found.\n");
    exit(1);
}

// Container-resolved repositories read the current tree from the container.
Registry::container()->set(Tree::class, $tree);

$individuals = DB::table('individuals')->where('i_file', '=', $tree->id())->count();
$families    = DB::table('families')->where('f_file', '=', $tree->id())->count();

fwrite(STDERR, sprintf("Tree: %s  individuals=%d families=%d\n", $tree->name(), $individuals, $families));

$userId = Auth::id();

fwrite(
    STDERR,
    sprintf("User: %s\n", ($userId === null) ? 'guest (no login)' : Auth::user()->userName() . ' (id ' . $userId . ')')
);

// Run the boot code of the module, so the harness binds exactly what the site
// binds and cannot drift from it (the normalizer binding, the view namespace).
$module = null;

foreach ((new ModuleService())->all() as $candidate) {
    if ($candidate instanceof Module) {
        $module = $candidate;
        break;
    }
}

if ($module === null) {
    fwrite(STDERR, "The statistics module is not installed in this webtrees.\n");
    exit(1);
}

// Wire the CLI request like the web middleware, so records can generate
// route URLs. The URL is a placeholder, the profiler does not send requests.
$routerContainer = new RouterContainer();
(new WebRoutes())->load($routerContainer->getMap());
Registry::container()->set(RouterContainer::class, $routerContainer);

$request = Registry::container()->get(ServerRequestFactoryInterface::class)
    ->createServerRequest('GET', 'https://webtrees.test/index.php')
    ->withAttribute('base_url', 'https://webtrees.test')
    ->withAttribute('client-ip', '127.0.0.1')
    ->withAttribute('user', Auth::user())
    ->withAttribute('tree', $tree);

Registry::container()->set(ServerRequestInterface::class, $request);

$module->boot();

$limitNote = applyTimeLimit($timeout);

if ($limitNote !== '') {
    fwrite(STDERR, $limitNote . "\n");
}

$statistic = Registry::container()->get(Statistic::class);

// One closure per Statistic call a tab template makes. Keep in lockstep with
// resources/views/modules/statistics-chart/tabs/*.phtml — a renamed method
// surfaces here as a visible error rather than silent under-coverage.
// getLivingDefinition() returns a text alone and is not listed.
$tabs = [
    'overview' => [
        'getTotalIndividuals'          => fn () => $statistic->getTotalIndividuals(),
        'getTotalIndividualsData'      => fn () => $statistic->getTotalIndividualsData(),
        'getTotalLivingDeceasedData'   => fn () => $statistic->getTotalLivingDeceasedData(),
        'getFamilyStatusData'          => fn () => $statistic->getFamilyStatusData(),
        'getCumulativeBirthsByDecade'  => fn () => $statistic->getCumulativeBirthsByDecade(),
        'getTreeRecords'               => fn () => $statistic->getTreeRecords(),
        'getTotalOccupations'          => fn () => $statistic->getTotalOccupations(),
        'getTopOccupations(10)'        => fn () => $statistic->getTopOccupations(10),
        'getOccupationInheritance()'   => fn () => $statistic->getOccupationInheritance(),
        'getTotalReligions'            => fn () => $statistic->getTotalReligions(),
        'getTopReligions(10)'          => fn () => $statistic->getTopReligions(10),
    ],
    'names' => [
        'getTotalSurnames'                => fn () => $statistic->getTotalSurnames(),
        'getTotalMaleGivenNames'          => fn () => $statistic->getTotalMaleGivenNames(),
        'getTotalFemaleGivenNames'        => fn () => $statistic->getTotalFemaleGivenNames(),
        'getTopSurnames(15)'              => fn () => $statistic->getTopSurnames(15),
        'getTopMaleGivenNames(15)'        => fn () => $statistic->getTopMaleGivenNames(15),
        'getTopFemaleGivenNames(15)'      => fn () => $statistic->getTopFemaleGivenNames(15),
        'getGivenNameTrends(10)'          => fn () => $statistic->getGivenNameTrends(10),
        'getGivenNameLastYear(10)'        => fn () => $statistic->getGivenNameLastYear(10),
        'getSurnameMarriageMatrix(8)'     => fn () => $statistic->getSurnameMarriageMatrix(8),
        'getSameSexNamePassdownByCentury' => fn () => $statistic->getSameSexNamePassdownByCentury(),
    ],
    'life-span' => [
        'getBirthsByDecade'                 => fn () => $statistic->getBirthsByDecade(),
        'getBirthsByCentury'                => fn () => $statistic->getBirthsByCentury(),
        'getBirthsByMonth'                  => fn () => $statistic->getBirthsByMonth(),
        'getBirthsByZodiacSign'             => fn () => $statistic->getBirthsByZodiacSign(),
        'getBirthHeatmapByPeriodMonth'      => fn () => $statistic->getBirthHeatmapByPeriodMonth(),
        'getDeathsByCentury'                => fn () => $statistic->getDeathsByCentury(),
        'getDeathsByMonth'                  => fn () => $statistic->getDeathsByMonth(),
        'getDeathHeatmapByPeriodMonth'      => fn () => $statistic->getDeathHeatmapByPeriodMonth(),
        'getDeathsByCenturyAgeBandSex'      => fn () => $statistic->getDeathsByCenturyAgeBandSex(),
        'getDeathAgeDistributionByCentury'  => fn () => $statistic->getDeathAgeDistributionByCentury(),
        'getDeathWinterPeakScore'           => fn () => $statistic->getDeathWinterPeakScore(),
        'getAgeAtDeathDistribution'         => fn () => $statistic->getAgeAtDeathDistribution(),
        'getAverageLifespanBySexAndCentury' => fn () => $statistic->getAverageLifespanBySexAndCentury(),
        'getSurvivalCurveByCentury'         => fn () => $statistic->getSurvivalCurveByCentury(),
        'getLivingByAgeBand'                => fn () => $statistic->getLivingByAgeBand(),
        'getChildMortalitySummary'          => fn () => $statistic->getChildMortalitySummary(),
        'getChildMortalityByBirthCentury'   => fn () => $statistic->getChildMortalityByBirthCentury(),
        'getMortalityAnomalies'             => fn () => $statistic->getMortalityAnomalies(),
        'getSiblingDeathClusters'           => fn () => $statistic->getSiblingDeathClusters(),
        'getTotalDeathCauses'               => fn () => $statistic->getTotalDeathCauses(),
        'getTopDeathCauses(10)'             => fn () => $statistic->getTopDeathCauses(10),
        'getTopOldestDeceased(10)'          => fn () => $statistic->getTopOldestDeceased(10),
        'getTopOldestLiving(10)'            => fn () => $statistic->getTopOldestLiving(10),
    ],
    'family' => [
        'getAverageChildrenPerFamily'            => fn () => $statistic->getAverageChildrenPerFamily(),
        'getAverageFamilySizeByCentury'          => fn () => $statistic->getAverageFamilySizeByCentury(),
        'getChildrenPerFamilyDistribution'       => fn () => $statistic->getChildrenPerFamilyDistribution(),
        'getChildlessFamiliesDistribution'       => fn () => $statistic->getChildlessFamiliesDistribution(),
        'getFamilySizeStackedByDecade'           => fn () => $statistic->getFamilySizeStackedByDecade(),
        'getCoupleAgeGapDistribution'            => fn () => $statistic->getCoupleAgeGapDistribution(),
        'getSiblingAgeGapDistribution'           => fn () => $statistic->getSiblingAgeGapDistribution(),
        'getAgeAtFirstChildMeanByDecade'         => fn () => $statistic->getAgeAtFirstChildMeanByDecade(),
        'getMultipleBirthRateByCentury'          => fn () => $statistic->getMultipleBirthRateByCentury(),
        'getSexRatioAnomalies'                   => fn () => $statistic->getSexRatioAnomalies(),
        'getWeddingsByCentury'                   => fn () => $statistic->getWeddingsByCentury(),
        'getWeddingsByMonth'                     => fn () => $statistic->getWeddingsByMonth(),
        'getFirstChildrenByMonth'                => fn () => $statistic->getFirstChildrenByMonth(),
        'getMarriageDurationDistribution'        => fn () => $statistic->getMarriageDurationDistribution(),
        'getMarriageDurationExtremes'            => fn () => $statistic->getMarriageDurationExtremes(),
        'getTrimmedAgeAtMarriageDistributions'   => fn () => $statistic->getTrimmedAgeAtMarriageDistributions(),
        'getTrimmedAgeAtFirstChildDistributions' => fn () => $statistic->getTrimmedAgeAtFirstChildDistributions(),
        'getTrimmedAgeAtDivorceDistributions'    => fn () => $statistic->getTrimmedAgeAtDivorceDistributions(),
        'getDivorcesByCentury'                   => fn () => $statistic->getDivorcesByCentury(),
        'getDivorcesByMonth'                     => fn () => $statistic->getDivorcesByMonth(),
        'getDivorceRateByMarriageCohort'         => fn () => $statistic->getDivorceRateByMarriageCohort(),
        'getRemarriageIntervalDistribution'      => fn () => $statistic->getRemarriageIntervalDistribution(),
        'getWidowhoodYearsDistribution'          => fn () => $statistic->getWidowhoodYearsDistribution(),
        'getTopLargestFamilies(10)'              => fn () => $statistic->getTopLargestFamilies(10),
        'getTopGrandchildFamilies(10)'           => fn () => $statistic->getTopGrandchildFamilies(10),
    ],
    'places' => [
        'getBirthsByCountry'               => fn () => $statistic->getBirthsByCountry(),
        'getDeathsByCountry'               => fn () => $statistic->getDeathsByCountry(),
        'getResidencesByCountry'           => fn () => $statistic->getResidencesByCountry(),
        'getMigrationDistanceDistribution' => fn () => $statistic->getMigrationDistanceDistribution(),
        'getMigrationFlows(20)'            => fn () => $statistic->getMigrationFlows(20),
        'getPlaceDispersionSummary'        => fn () => $statistic->getPlaceDispersionSummary(),
    ],
    'tree-health' => [
        'getTotalIndividuals'                  => fn () => $statistic->getTotalIndividuals(),
        'getRecordInventory'                   => fn () => $statistic->getRecordInventory(),
        'getMediaByType'                       => fn () => $statistic->getMediaByType(),
        'getSourceCitationCoverage'            => fn () => $statistic->getSourceCitationCoverage(),
        'getSourceCitationCoverageByCentury'   => fn () => $statistic->getSourceCitationCoverageByCentury(),
        'getGenerationDepthSummary'            => fn () => $statistic->getGenerationDepthSummary(),
        'getPartnershipReachSummary'           => fn () => $statistic->getPartnershipReachSummary(),
        'getAverageGenerationLength'           => fn () => $statistic->getAverageGenerationLength(),
        'getAveragePedigreeCompleteness'       => fn () => $statistic->getAveragePedigreeCompleteness(),
        'getAncestorCountDistribution'         => fn () => $statistic->getAncestorCountDistribution(),
        'getTopAncestorsByDescendantCount(10)' => fn () => $statistic->getTopAncestorsByDescendantCount(10),
        'getConnectedComponents(10)'           => fn () => $statistic->getConnectedComponents(10),
        'getEndogamySummary'                   => fn () => $statistic->getEndogamySummary(),
        'getMissingEventGaps'                  => fn () => $statistic->getMissingEventGaps(),
    ],
];

$grand       = 0.0;
$notFinished = 0;

foreach ($tabs as $tabName => $methods) {
    if (($only !== '') && ($only !== $tabName)) {
        continue;
    }

    fwrite(STDERR, sprintf("\n=== TAB: %s ===\n", $tabName));

    $tabMs = 0.0;

    memory_reset_peak_usage();

    $tabCpuStart  = processCpuMicroseconds();
    $tabWallStart = microtime(true);

    foreach ($methods as $label => $method) {
        $name = cardName($label);

        if (($onlyCards !== []) && !in_array($name, $onlyCards, true)) {
            continue;
        }

        if (in_array($name, $skipCards, true)) {
            fwrite(STDERR, sprintf("  %-42s skipped\n", $label));
            continue;
        }

        DB::connection()->flushQueryLog();
        DB::connection()->enableQueryLog();

        $start = microtime(true);

        try {
            $method();
            $error = '';
        } catch (Throwable $exception) {
            if (isTimeLimitError($exception)) {
                ++$notFinished;
                $error = sprintf(' NOT FINISHED (over %d s)', $timeout);
            } else {
                $error = ' ERR: ' . $exception->getMessage();
            }
        }

        $milliseconds = (microtime(true) - $start) * 1000;
        $queries      = count(DB::connection()->getQueryLog());

        DB::connection()->disableQueryLog();

        $tabMs += $milliseconds;

        // Flag any card that crosses the perceptible-latency threshold so a
        // long tab stands out without reading every row.
        $flag = ($milliseconds >= 200.0) ? ' <<<' : '';

        fwrite(STDERR, sprintf("  %-42s %9.1f ms  %4d q%s%s\n", $label, $milliseconds, $queries, $flag, $error));
    }

    $tabWallMs = (microtime(true) - $tabWallStart) * 1000;
    $tabCpuEnd = processCpuMicroseconds();
    $tabCpu    = ($tabCpuStart !== null) && ($tabCpuEnd !== null)
        ? sprintf('%.1f ms', ($tabCpuEnd - $tabCpuStart) / 1000)
        : 'unavailable';

    $grand += $tabMs;

    fwrite(STDERR, sprintf("  %-42s %9.1f ms (TAB TOTAL)\n", '', $tabMs));
    fwrite(STDERR, sprintf("  TAB LOOP: %.1f ms wall, %s PHP CPU\n", $tabWallMs, $tabCpu));
    fwrite(STDERR, sprintf("  %-42s %9.1f MB (MEMORY PEAK)\n", '', memory_get_peak_usage(true) / 1048576));
}

fwrite(STDERR, sprintf("\nGRAND TOTAL: %.1f ms\n", $grand));

if ($notFinished > 0) {
    fwrite(STDERR, sprintf("NOT FINISHED: %d card(s) over the time limit\n", $notFinished));
}
