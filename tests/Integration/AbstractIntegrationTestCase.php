<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Test\Integration;

use Aura\Router\RouterContainer;
use DOMDocument;
use Fisharebest\Webtrees\Auth;
use Fisharebest\Webtrees\Contracts\UserInterface;
use Fisharebest\Webtrees\DB;
use Fisharebest\Webtrees\Gedcom;
use Fisharebest\Webtrees\GuestUser;
use Fisharebest\Webtrees\Http\Routes\WebRoutes;
use Fisharebest\Webtrees\I18N;
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Services\GedcomImportService;
use Fisharebest\Webtrees\Services\MigrationService;
use Fisharebest\Webtrees\Services\TreeService;
use Fisharebest\Webtrees\Services\UserService;
use Fisharebest\Webtrees\Session;
use Fisharebest\Webtrees\Site;
use Fisharebest\Webtrees\StatisticsData;
use Fisharebest\Webtrees\Tree;
use Fisharebest\Webtrees\User;
use Fisharebest\Webtrees\View;
use Fisharebest\Webtrees\Webtrees;
use Illuminate\Database\Capsule\Manager as Capsule;
use MagicSunday\Webtrees\ModuleBase\Support\Locale\IsoCountryMap;
use MagicSunday\Webtrees\Statistic\Normalization\Contract\OccupationNormalizerInterface;
use MagicSunday\Webtrees\Statistic\Repository\ChildrenRepository;
use MagicSunday\Webtrees\Statistic\Repository\FamilyRepository;
use MagicSunday\Webtrees\Statistic\Repository\LifeSpanRepository;
use MagicSunday\Webtrees\Statistic\Repository\VisibleMarriageRepository;
use MagicSunday\Webtrees\Statistic\Statistic;
use MagicSunday\Webtrees\Statistic\Support\Database\DatedEvents;
use MagicSunday\Webtrees\Statistic\Support\Database\LivingIds;
use MagicSunday\Webtrees\Statistic\Support\Database\NonBirthLinks;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\VisibleDeathYears;
use MagicSunday\Webtrees\Statistic\Test\Support\Normalization\StubOccupationNormalizer;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;

use function basename;
use function file_get_contents;
use function getenv;
use function http_build_query;
use function libxml_clear_errors;
use function libxml_use_internal_errors;
use function preg_split;
use function realpath;
use function view;

/**
 * Bootstrap for tests that exercise repositories against a real GEDCOM tree.
 * Mirrors the production schema (no test-only fixtures) so the assertions read
 * the same tables the live module reads.
 *
 * The database engine is selected via the `WT_TEST_DB_DRIVER` environment
 * variable and defaults to in-memory SQLite, which keeps the common test run
 * dependency-free. Setting it to `mysql` (with the matching `WT_TEST_DB_HOST` /
 * `_PORT` / `_NAME` / `_USER` / `_PASSWORD`) points the suite at a real MySQL
 * server instead. webtrees sets `sql_mode = 'ANSI,STRICT_ALL_TABLES'` on
 * connect, and on MySQL ANSI implies `ONLY_FULL_GROUP_BY` with functional-
 * dependency detection — so the MySQL run is the gate for the whole
 * `ONLY_FULL_GROUP_BY` class of bugs (error 1055), which SQLite silently
 * tolerates and therefore cannot catch. MySQL (not MariaDB) is the target: it
 * matches the reporting environment, and MariaDB's ANSI omits
 * `ONLY_FULL_GROUP_BY` while its OFGB lacks MySQL's functional-dependency
 * detection, so it would false-positive the standard full-PK `GROUP BY` idiom.
 *
 * A server run drops every table of the configured database, so it needs
 * `WT_TEST_DB_ALLOW_DESTRUCTIVE=1`, an explicit `WT_TEST_DB_USER` and a database
 * that is empty or carries the marker table of {@see DisposableDatabaseGuard}.
 * The suite never changes global settings of the server.
 *
 * Each test gets a fresh schema via {@see setUp()} and an importer that loads
 * any GEDCOM file from `tests/fixtures/`.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
abstract class AbstractIntegrationTestCase extends TestCase
{
    /**
     * Whether the persistent-server schema has already been built this process.
     * A real MySQL / MariaDB keeps its schema across tests, so the expensive
     * migration runs once and every later test only truncates the data; the
     * throwaway in-memory SQLite database is rebuilt per test instead, which is
     * effectively free.
     */
    private static bool $persistentSchemaReady = false;

    /**
     * Put a freshly-seeded production schema in front of each test, then log in
     * an administrator so the GEDCOM import path stores real names.
     */
    protected function setUp(): void
    {
        parent::setUp();

        // Drop any site preferences cached from a previous test —
        // MigrationService reads WT_SCHEMA_VERSION from this static and
        // a stale value would skip the schema build.
        Site::$preferences = [];

        // Boot webtrees' DI container so Registry::container() resolves —
        // every service the import path touches (Log, Site, Gedcom factory)
        // looks the container up statically.
        (new Webtrees())->bootstrap();
        I18N::init('en-US', true);

        $this->prepareDatabase();

        // Reset the query-log state every test. The SQLite path reconnects per
        // test and so always starts with an empty, disabled log; the persistent
        // MySQL / MariaDB connection survives across tests, so a prior test that
        // left logging on (or rows in the log) would otherwise leak into the
        // next test's getQueryLog() read — making a SQL-inspecting assertion
        // match a query emitted by a different test.
        DB::connection()->flushQueryLog();
        DB::connection()->disableQueryLog();

        I18N::init('en-US');

        // Element factory normally bound by webtrees' RoutingMiddleware.
        (new Gedcom())->registerTags(Registry::elementFactory(), true);

        // Bind the routing table and a base server request the way the web
        // middleware would, so a record's `url()` (which generates a named-route
        // URL from the request's `base_url` attribute) resolves under the CLI
        // harness instead of failing to instantiate the absent request.
        $this->bindRoutingAndRequest();

        // Webtrees treats the visitor (guest) user as no-access by default,
        // so name records imported via GedcomImportService are stored with
        // n_givn = "Private". Log in as an admin so the import path sees
        // the real names — production trees run the same code path for
        // their own admin during import.
        $admin = self::createUser('admin', 'Admin');
        $admin->setPreference(UserInterface::PREF_IS_ADMINISTRATOR, '1');
        Auth::login($admin);
    }

    /**
     * Register the web routing table and a base server request in the container,
     * exactly as webtrees' routing middleware would in a real request. A record's
     * `url()` generates a named-route URL from the request's `base_url`
     * attribute, so without this binding the CLI harness cannot resolve any
     * `Individual::url()` / `Family::url()` call (the absent request fails to
     * instantiate). Mirrors `Fisharebest\Webtrees\TestCase::setUp()`.
     *
     * The request's `user` attribute is intentionally a {@see GuestUser} and is
     * a routing placeholder only — tests must NOT read it for authorization.
     * Access checks go through `Auth::user()` (the session principal), which
     * each test sets up independently; a future test that drives authz off the
     * request attribute would need to bind it from that same principal instead.
     */
    private function bindRoutingAndRequest(): void
    {
        $routerContainer = new RouterContainer('/');
        (new WebRoutes())->load($routerContainer->getMap());
        Registry::container()->set(RouterContainer::class, $routerContainer);

        $requestFactory = Registry::container()->get(ServerRequestFactoryInterface::class);
        self::assertInstanceOf(ServerRequestFactoryInterface::class, $requestFactory);

        $request = $requestFactory
            ->createServerRequest('GET', 'https://webtrees.test/index.php?' . http_build_query([]))
            ->withAttribute('base_url', 'https://webtrees.test')
            ->withAttribute('client-ip', '127.0.0.1')
            ->withAttribute('user', new GuestUser());

        Registry::container()->set(ServerRequestInterface::class, $request);
    }

    /**
     * Hand the test a freshly-seeded schema. The throwaway SQLite path connects
     * and migrates anew per test (cheap, in-memory). The persistent MySQL /
     * MariaDB path migrates once per process and afterwards only truncates and
     * re-seeds, because re-running the full migration against a real server
     * costs roughly twenty seconds per test.
     */
    private function prepareDatabase(): void
    {
        if ($this->resolvedDriver() === DB::SQLITE) {
            $this->connectDatabase();
            $this->migrateAndSeed();

            return;
        }

        if (!self::$persistentSchemaReady) {
            $this->connectDatabase();

            // Clear any schema left behind by an earlier run before the
            // one-time migration rebuilds it from scratch. The guard refuses
            // the reset unless the run opted in and the database is empty or
            // was marked as disposable by an earlier run of this suite.
            $guard = new DisposableDatabaseGuard();
            $guard->resetSchema(
                DB::connection(),
                $this->databaseEnv('WT_TEST_DB_ALLOW_DESTRUCTIVE', '') === '1',
            );
            $this->migrateAndSeed();
            $guard->markDisposable(DB::connection());

            self::$persistentSchemaReady = true;

            return;
        }

        $this->emptyAllTables();

        // Restore the sentinel DEFAULT_USER / DEFAULT_TREE / default_resn rows
        // the wipe removed (all three seeders are idempotent upserts).
        (new MigrationService())->seedDatabase();
    }

    /**
     * Run every webtrees migration and seed the default data.
     */
    private function migrateAndSeed(): void
    {
        $migrationService = new MigrationService();
        $migrationService->updateSchema('\Fisharebest\Webtrees\Schema', 'WT_SCHEMA_VERSION', Webtrees::SCHEMA_VERSION);
        $migrationService->seedDatabase();
    }

    /**
     * Empty every table on the persistent connection so the next test starts
     * from a clean slate without paying for a full schema rebuild. Foreign-key
     * checks are suspended for the duration so the order does not matter.
     *
     * Uses `DELETE` rather than `TRUNCATE`: the fixtures are tiny, and on MySQL
     * each `TRUNCATE` recreates the table's tablespace file — orders of
     * magnitude slower than deleting a handful of rows across the suite.
     */
    private function emptyAllTables(): void
    {
        $connection    = DB::connection();
        $schemaBuilder = $connection->getSchemaBuilder();
        $tables        = $schemaBuilder->getTableListing($schemaBuilder->getCurrentSchemaListing(), false);

        $connection->statement('SET FOREIGN_KEY_CHECKS = 0');

        try {
            foreach ($tables as $table) {
                $connection->statement('DELETE FROM `' . $table . '`');
            }
        } finally {
            // Restore enforcement even if a DELETE throws: the persistent
            // connection is reused across the whole suite (never reconnected
            // on the MySQL path), so a leaked `FOREIGN_KEY_CHECKS = 0` would
            // silently disable referential-integrity for every later test —
            // masking the very engine-strictness bugs this lane exists to
            // catch.
            $connection->statement('SET FOREIGN_KEY_CHECKS = 1');
        }
    }

    /**
     * Open the configured test connection. Defaults to a throwaway in-memory
     * SQLite database; honours `WT_TEST_DB_DRIVER` (plus the matching
     * `WT_TEST_DB_HOST` / `_PORT` / `_NAME` / `_USER` / `_PASSWORD`) to target a
     * real MySQL / MariaDB server instead.
     */
    private function connectDatabase(): void
    {
        $driver = $this->resolvedDriver();

        if ($driver === DB::SQLITE) {
            DB::connect(
                driver: DB::SQLITE,
                host: '',
                port: '',
                database: ':memory:',
                username: '',
                password: '',
                prefix: 'wt_',
                key: '',
                certificate: '',
                ca: '',
                verify_certificate: false,
            );

            return;
        }

        $username = $this->databaseEnv('WT_TEST_DB_USER', '');

        if ($username === '') {
            throw new RuntimeException(
                'WT_TEST_DB_USER is required for a persistent test database. Use an account that is restricted to the test database, never root.',
            );
        }

        DB::connect(
            driver: $driver,
            host: $this->databaseEnv('WT_TEST_DB_HOST', '127.0.0.1'),
            port: $this->databaseEnv('WT_TEST_DB_PORT', '3306'),
            database: $this->databaseEnv('WT_TEST_DB_NAME', 'webtrees_test'),
            username: $username,
            password: $this->databaseEnv('WT_TEST_DB_PASSWORD', ''),
            prefix: 'wt_',
            key: '',
            certificate: '',
            ca: '',
            verify_certificate: false,
        );
    }

    /**
     * Resolve the configured database driver, defaulting to SQLite when the
     * `WT_TEST_DB_DRIVER` environment variable is unset or empty.
     */
    private function resolvedDriver(): string
    {
        return $this->databaseEnv('WT_TEST_DB_DRIVER', DB::SQLITE);
    }

    /**
     * Skip the calling test unless the suite runs against SQLite. Tests that
     * assert on the exact compiled-SQL string are tied to SQLite's identifier
     * quoting (double quotes vs MySQL's backticks); the engine-portable runtime
     * behaviour is covered by the other tests on every driver.
     *
     * @param string $reason Why the test only applies to the SQLite grammar
     */
    final protected function skipUnlessSqlite(string $reason): void
    {
        if ($this->resolvedDriver() !== DB::SQLITE) {
            self::markTestSkipped($reason);
        }
    }

    /**
     * Read a database connection setting from the environment, falling back to
     * the supplied default when the variable is unset or empty.
     *
     * @param string $name    Name of the environment variable to read
     * @param string $default Value to use when the variable is unset or empty
     */
    private function databaseEnv(string $name, string $default): string
    {
        $value = getenv($name);

        if (($value === false) || ($value === '')) {
            return $default;
        }

        return $value;
    }

    /**
     * Reset the per-test auth/session state and drop only the throwaway SQLite
     * connection; the persistent MySQL / MariaDB connection and its one-time
     * schema survive for the next test.
     */
    protected function tearDown(): void
    {
        Auth::logout();
        Session::clear();

        // Keep the persistent connection (and its one-time schema) alive for
        // the next test; only the throwaway SQLite database is dropped per run.
        if ($this->resolvedDriver() === DB::SQLITE) {
            DB::connection()->disconnect();
        }

        // Wipe the static site-preferences cache so the next test does not see
        // this run's schema version.
        Site::$preferences = [];

        parent::tearDown();
    }

    /**
     * Import a GEDCOM file from this module's `tests/fixtures/` directory into
     * a fresh tree and return the resulting Tree.
     *
     * @param string $fixture Filename relative to `tests/fixtures/`
     */
    final protected function importFixtureTree(string $fixture): Tree
    {
        $gedcom = file_get_contents(__DIR__ . '/../fixtures/' . $fixture);

        if ($gedcom === false) {
            throw new RuntimeException('Fixture not readable: ' . $fixture);
        }

        return $this->importGedcomTree(basename($fixture, '.ged'), $gedcom);
    }

    /**
     * Import GEDCOM text into a fresh tree of the given name and return the
     * resulting Tree. Importing a further tree next to an earlier one gives a
     * test a database with more than one tree.
     *
     * @param string $name   Tree name, unique within the database
     * @param string $gedcom GEDCOM records separated by newlines
     */
    final protected function importGedcomTree(string $name, string $gedcom): Tree
    {
        $gedcomImportService = new GedcomImportService();
        $treeService         = new TreeService($gedcomImportService);
        $tree                = $treeService->create($name, $name);

        // TreeService::create seeds a placeholder header + INDI — wipe
        // before importing the fixture so the assertions are deterministic.
        $treeId = $tree->id();

        foreach (
            [
                'individuals' => 'i_file',
                'families'    => 'f_file',
                'sources'     => 's_file',
                'other'       => 'o_file',
                'places'      => 'p_file',
                'placelinks'  => 'pl_file',
                'name'        => 'n_file',
                'dates'       => 'd_file',
                'change'      => 'gedcom_id',
                'link'        => 'l_file',
                'media_file'  => 'm_file',
                'media'       => 'm_file',
            ] as $table => $column
        ) {
            Capsule::table($table)
                ->where($column, '=', $treeId)
                ->delete();
        }

        $splitRecords = preg_split('/\n(?=0)/', $gedcom);
        $records      = ($splitRecords !== false) ? $splitRecords : [];

        foreach ($records as $record) {
            $gedcomImportService->importRecord($record, $tree, false);
        }

        return $tree;
    }

    /**
     * Hide living individuals from everyone who is not allowed to see them. An
     * individual without a death event who was born long enough ago to be taken
     * as deceased stays visible to a visitor. The viewer stays the logged-in
     * administrator until {@see Auth::logout()} is called, which lets a test
     * read a control result before it drops to a visitor.
     *
     * @param Tree $tree Tree whose privacy preferences are set
     */
    final protected function hideLivingPeople(Tree $tree): void
    {
        $tree->setPreference('HIDE_LIVE_PEOPLE', '1');
        $tree->setPreference('SHOW_DEAD_PEOPLE', (string) Auth::PRIV_PRIVATE);
    }

    /**
     * Insert a default fact restriction for a tag and return a tree object that
     * reads the default restriction rows afresh, because a tree caches them on
     * first use.
     *
     * @param Tree        $tree The imported fixture tree
     * @param string      $tag  The fact tag to restrict
     * @param string      $resn The restriction notice (privacy, confidential or hidden)
     * @param string|null $xref The individual the default names, or null for the whole tree
     *
     * @return Tree The tree object that sees the new default
     */
    final protected function treeWithDefault(Tree $tree, string $tag, string $resn, ?string $xref = null): Tree
    {
        DB::table('default_resn')->insert([
            'gedcom_id' => $tree->id(),
            'xref'      => $xref,
            'tag_type'  => $tag,
            'resn'      => $resn,
        ]);

        Registry::cache()->array()->forget('all-trees');

        return (new TreeService(new GedcomImportService()))->find($tree->id());
    }

    /**
     * The orders in which one event can hold its Julian and its Gregorian date.
     *
     * @return array<string, array{bool}>
     */
    final public static function calendarOrderProvider(): array
    {
        return [
            'Julian date first'    => [true],
            'Gregorian date first' => [false],
        ];
    }

    /**
     * The GEDCOM lines of one event that holds the first day of a year twice, once
     * in each calendar. The Julian date of that day still names the year before.
     * This holds for the years 1901 to 2100.
     *
     * @param string $tag         The event tag
     * @param int    $year        The Gregorian year
     * @param bool   $julianFirst Whether the Julian date stands first
     * @param string $details     Further lines that each of the two events gets
     *
     * @return string The lines of both events
     */
    final protected static function eventInBothCalendars(
        string $tag,
        int $year,
        bool $julianFirst,
        string $details = '',
    ): string {
        $julian    = "1 {$tag}\n2 DATE @#DJULIAN@ 19 DEC " . ($year - 1) . "\n" . $details;
        $gregorian = "1 {$tag}\n2 DATE 1 JAN {$year}\n" . $details;

        return $julianFirst ? ($julian . $gregorian) : ($gregorian . $julian);
    }

    /**
     * Parse rendered markup into a document. The parser does not know the elements
     * of HTML5, so its messages are dropped, and the error handling of libxml is
     * the one of the caller afterwards.
     *
     * @param string $html The rendered markup, encoded as UTF-8
     *
     * @return DOMDocument The parsed document
     */
    final protected static function parseHtml(string $html): DOMDocument
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);

        try {
            $document->loadHTML('<?xml encoding="UTF-8">' . $html);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return $document;
    }

    /**
     * Add a change that waits for approval, made by the current user.
     *
     * @param Tree   $tree     The tree the record belongs to
     * @param string $xref     The XREF of the changed record
     * @param string $accepted The accepted GEDCOM record
     * @param string $pending  The record after the change, empty for a deletion
     */
    final protected function addPendingChange(Tree $tree, string $xref, string $accepted, string $pending): void
    {
        DB::table('change')->insert([
            'gedcom_id'  => $tree->id(),
            'xref'       => $xref,
            'old_gedcom' => $accepted,
            'new_gedcom' => $pending,
            'status'     => 'pending',
            'user_id'    => Auth::id(),
        ]);
    }

    /**
     * Hide living individuals and continue as an anonymous visitor.
     *
     * @param Tree $tree Tree whose privacy preferences are set
     */
    final protected function actAsVisitorWithLivingHidden(Tree $tree): void
    {
        $this->hideLivingPeople($tree);

        Auth::logout();
    }

    /**
     * Resolve one individual of the imported tree through the registry as the
     * current viewer.
     *
     * @param Tree   $tree The tree the individual belongs to
     * @param string $xref The XREF of the individual
     *
     * @return Individual The individual record
     */
    final protected function individual(Tree $tree, string $xref): Individual
    {
        $individual = Registry::individualFactory()->make($xref, $tree);
        self::assertInstanceOf(Individual::class, $individual);

        return $individual;
    }

    /**
     * Log in a user whose role in the tree is member, which is the access level
     * of a `RESN privacy` restriction but below a `RESN confidential` one.
     *
     * @param Tree $tree The imported fixture tree
     */
    final protected function loginAsMember(Tree $tree): void
    {
        $member = self::createUser('member', 'Member');
        $tree->setUserPreference($member, UserInterface::PREF_TREE_ROLE, UserInterface::ROLE_MEMBER);
        Auth::login($member);
    }

    /**
     * Log in a user whose role in the tree is editor and who is no
     * administrator, so a test measures what an ordinary editor sees.
     *
     * @param Tree $tree The imported fixture tree
     */
    final protected function loginAsEditor(Tree $tree): void
    {
        $editor = self::createUser('editor', 'Editor');
        $tree->setUserPreference($editor, UserInterface::PREF_TREE_ROLE, UserInterface::ROLE_EDITOR);
        Auth::login($editor);
    }

    /**
     * Build a {@see StatisticsData} accessor of the host for the imported tree.
     *
     * @param Tree $tree The tree the statistics are computed for
     *
     * @return StatisticsData The statistics accessor of the host
     */
    final protected static function statisticsData(Tree $tree): StatisticsData
    {
        return new StatisticsData($tree, new UserService());
    }

    /**
     * Create a user without a usable password. The tests log a user in directly, and
     * the password hash of the host is slow on purpose, which every test would pay for.
     *
     * @param string $name     The login name
     * @param string $realName The real name
     *
     * @return User The user
     */
    private static function createUser(string $name, string $realName): User
    {
        $email = $name . '@example.test';

        DB::table('user')->insert([
            'user_name' => $name,
            'real_name' => $realName,
            'email'     => $email,
            'password'  => '',
        ]);

        return new User(DB::lastInsertId(), $name, $realName, $email);
    }

    /**
     * Build a {@see FamilyRepository} with collaborators of its own.
     *
     * @param Tree $tree The tree the statistics are computed for
     *
     * @return FamilyRepository The repository
     */
    final protected static function familyRepository(Tree $tree): FamilyRepository
    {
        return new FamilyRepository(
            $tree,
            new VisibleDeathYears($tree, new DatedEvents($tree)),
            new LivingIds($tree),
            new NonBirthLinks($tree),
        );
    }

    /**
     * The repository of the cards about the children of a family.
     *
     * @param Tree $tree The tree the statistics are computed for
     *
     * @return ChildrenRepository The repository
     */
    final protected static function childrenRepository(Tree $tree): ChildrenRepository
    {
        return new ChildrenRepository(new VisibleMarriageRepository($tree), new NonBirthLinks($tree));
    }

    /**
     * Build a {@see LifeSpanRepository} with collaborators of its own.
     *
     * @param Tree                $tree The tree the statistics are computed for
     * @param StatisticsData|null $data The statistics accessor of the host, null for a new one
     *
     * @return LifeSpanRepository The repository
     */
    final protected static function lifeSpanRepository(
        Tree $tree,
        ?StatisticsData $data = null,
    ): LifeSpanRepository {
        return new LifeSpanRepository(
            $tree,
            $data ?? self::statisticsData($tree),
            new IsoCountryMap(),
            new DatedEvents($tree),
            new LivingIds($tree),
            new VisibleDeathYears($tree, new DatedEvents($tree)),
        );
    }

    /**
     * Import a tree with one person for each of the given death records, and two more
     * people without a place of death for each of the baseline years.
     *
     * @param string       $name          The name of the tree
     * @param list<string> $deaths        The GEDCOM lines of the death of each person
     * @param list<int>    $baselineYears The years with two more deaths each
     *
     * @return Tree The imported tree
     */
    final protected function treeWithDeaths(
        string $name,
        array $deaths,
        array $baselineYears = [],
    ): Tree {
        foreach ($baselineYears as $year) {
            $deaths[] = "1 DEAT\n2 DATE {$year}\n";
            $deaths[] = "1 DEAT\n2 DATE {$year}\n";
        }

        $gedcom = "0 HEAD\n1 CHAR UTF-8\n";

        foreach ($deaths as $index => $death) {
            $gedcom .= "0 @I{$index}@ INDI\n" . $death;
        }

        return $this->importGedcomTree($name, $gedcom . "0 TRLR\n");
    }

    /**
     * Render one tab of the statistics page for a tree, with the module views
     * registered under a fixed namespace because a bare module has no resolved
     * name.
     *
     * @param Tree   $tree The tree to render the tab for
     * @param string $tab  The tab view, for example `tree-health`
     *
     * @return string The rendered HTML
     */
    final protected function renderStatisticTab(Tree $tree, string $tab): string
    {
        Registry::container()->set(Tree::class, $tree);

        // The occupation normalizer is an interface with no autowirable
        // implementation, so the container needs an explicit binding before it can
        // build the Statistic facade.
        Registry::container()->set(OccupationNormalizerInterface::class, new StubOccupationNormalizer([]));

        View::registerNamespace(
            'webtrees-statistics',
            realpath(__DIR__ . '/../../resources/views/') . '/'
        );

        $statistic = Registry::container()->get(Statistic::class);
        self::assertInstanceOf(Statistic::class, $statistic);

        return view(
            'webtrees-statistics::modules/statistics-chart/tabs/' . $tab,
            [
                'module'    => 'webtrees-statistics',
                'statistic' => $statistic,
            ]
        );
    }
}
