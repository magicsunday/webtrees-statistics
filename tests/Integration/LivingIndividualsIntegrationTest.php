<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Test\Integration;

use Fisharebest\Webtrees\DB;
use Fisharebest\Webtrees\Tree;
use MagicSunday\Webtrees\ModuleBase\Support\Locale\IsoCountryMap;
use MagicSunday\Webtrees\Statistic\Model\Ranking\RankingEntry;
use MagicSunday\Webtrees\Statistic\Repository\FamilyRepository;
use MagicSunday\Webtrees\Statistic\Repository\LifeSpanRepository;
use MagicSunday\Webtrees\Statistic\Repository\TreeHealthRepository;
use MagicSunday\Webtrees\Statistic\Support\Database\DatedEvents;
use MagicSunday\Webtrees\Statistic\Support\Database\LivingIds;
use MagicSunday\Webtrees\Statistic\Support\Database\LivingIndividuals;
use MagicSunday\Webtrees\Statistic\Support\Database\NonBirthLinks;
use MagicSunday\Webtrees\Statistic\Support\Database\TreeScope;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\VisibleDeathYears;
use PHPUnit\Framework\Attributes\Test;

use function array_column;
use function array_map;
use function array_sum;
use function date;
use function implode;
use function in_array;
use function is_string;
use function sort;
use function strval;

use const SORT_STRING;

/**
 * Pins the one definition of a living individual that every living-based card
 * shares. A person is living unless a death event is recorded, or the birth is
 * older than the maximum age that the tree allows for a living person. The
 * dates of the fixture are relative to today, so the test does not age.
 *
 * Fixture, with Y the current year:
 *  - I1 born 1850, no death record            deceased by age
 *  - I2 born Y-30                              living
 *  - I3 born Y-40, `1 DEAT Y` without a date  deceased by the death event
 *  - I4 born Y-50, a burial                    deceased by the burial event
 *  - I5 no date at all                         living, nothing shows otherwise
 *  - I6 born between 1850 and 1860            deceased, the whole range is old
 *  - I7 born Y-118                             living, inside the default ceiling
 *  - I8 born between 1850 and Y-30            living, the range ends after the horizon
 *  - I9 no birth, an occupation dated 1700     living, only the birth counts as evidence
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final class LivingIndividualsIntegrationTest extends AbstractIntegrationTestCase
{
    /**
     * A death event and a birth older than the ceiling make a person deceased,
     * and a person without any evidence stays living.
     */
    #[Test]
    public function aPersonIsLivingUnlessAnEventShowsOtherwise(): void
    {
        $tree = $this->livingTree();

        self::assertSame(['I2', 'I5', 'I7', 'I8', 'I9'], $this->livingXrefs($tree));
    }

    /**
     * The maximum age is the preference of the tree, so a lower ceiling turns
     * the person born more than that long ago into a deceased one.
     */
    #[Test]
    public function theMaximumAgeOfTheTreeMovesTheHorizon(): void
    {
        $tree = $this->livingTree();
        $tree->setPreference('MAX_ALIVE_AGE', '50');

        self::assertSame(['I2', 'I5', 'I8', 'I9'], $this->livingXrefs($tree));
    }

    /**
     * The marital status counts every living person of the shared set once,
     * whatever the partner state.
     */
    #[Test]
    public function theMaritalStatusClassifiesTheSharedLivingSet(): void
    {
        $tree = $this->livingTree();

        $buckets = self::familyRepository($tree)->classifyLivingIndividuals();

        self::assertSame(5, array_sum($buckets));
    }

    /**
     * The living and deceased counts split the individuals of the tree along
     * the shared definition.
     */
    #[Test]
    public function theCountsSplitTheTreeAlongTheSharedSet(): void
    {
        $tree = $this->livingTree();

        self::assertSame(
            ['living' => 5, 'deceased' => 4],
            self::familyRepository($tree)->countLivingAndDeceased(),
        );
    }

    /**
     * The life-stage donut bands the living persons that carry a birth date,
     * so the person born in 1850 does not appear in the oldest band.
     */
    #[Test]
    public function theLifeStageDonutBandsOnlyTheSharedLivingSet(): void
    {
        $tree = $this->livingTree();

        $slices = self::lifeSpanRepository($tree)->livingByAgeBand();

        self::assertSame(
            3,
            array_sum(array_map(static fn (array $slice): int => $slice['value'], $slices)),
        );
    }

    /**
     * The oldest living list names the living persons by birth, and neither the
     * ancestor without a death record nor the range that starts before the
     * horizon appears in it.
     */
    #[Test]
    public function theOldestLivingListSkipsThePersonsWhoAreDeceasedByAge(): void
    {
        $tree = $this->livingTree();

        $entries = self::lifeSpanRepository($tree)->topOldestLiving(10);

        self::assertSame(
            ['I7', 'I2'],
            array_map(static fn (RankingEntry $entry): string => $entry->xref, $entries),
        );
    }

    /**
     * A spouse who is deceased by age without a death record makes the living
     * partner a widow or widower. The married couple is the only family of the
     * tree, the husband was born in 1850 and the wife is a living woman.
     */
    #[Test]
    public function aPartnerWhoIsDeceasedByAgeMakesTheSurvivorWidowed(): void
    {
        $year  = (int) date('Y');
        $lines = [
            '0 HEAD',
            '1 CHAR UTF-8',
            '1 GEDC',
            '2 VERS 5.5.1',
            '2 FORM LINEAGE-LINKED',
            '0 @I1@ INDI',
            '1 NAME Old /Husband/',
            '1 SEX M',
            '1 BIRT',
            '2 DATE 1850',
            '1 FAMS @F1@',
            '0 @I2@ INDI',
            '1 NAME Young /Wife/',
            '1 SEX F',
            '1 BIRT',
            '2 DATE 1 JAN ' . ($year - 60),
            '1 FAMS @F1@',
            '0 @F1@ FAM',
            '1 HUSB @I1@',
            '1 WIFE @I2@',
            '1 MARR',
            '0 TRLR',
        ];

        $tree = $this->importGedcomTree('living-partner-' . strval($year), implode("\n", $lines));

        self::assertSame(
            ['current' => 0, 'divorced' => 0, 'widowed' => 1, 'single' => 0, 'unknown' => 0],
            self::familyRepository($tree)->classifyLivingIndividuals(),
        );
    }

    /**
     * The life stage donut ages a living person with a ranged birth by the
     * lowest stored bound and leaves out a birth that lies in the future. The
     * range starts 70 years ago and ends 20 years ago, so only the lowest bound
     * puts the person into the oldest band, and the person born next year
     * counts in no band.
     */
    #[Test]
    public function theLifeStageDonutAgesByTheLowestBirthDayAndDropsAFutureBirth(): void
    {
        $year  = (int) date('Y');
        $lines = [
            '0 HEAD',
            '1 CHAR UTF-8',
            '1 GEDC',
            '2 VERS 5.5.1',
            '2 FORM LINEAGE-LINKED',
            '0 @R1@ INDI',
            '1 NAME Ranged /Birth/',
            '1 BIRT',
            '2 DATE BET 1 JAN ' . ($year - 70) . ' AND 1 JAN ' . ($year - 20),
            '0 @F1@ INDI',
            '1 NAME Future /Birth/',
            '1 BIRT',
            '2 DATE 1 JAN ' . ($year + 1),
            '0 @K1@ INDI',
            '1 NAME Young /Child/',
            '1 BIRT',
            '2 DATE 1 JAN ' . ($year - 10),
            '0 TRLR',
        ];

        $tree = $this->importGedcomTree('living-bands-' . strval($year), implode("\n", $lines));

        $slices = self::lifeSpanRepository($tree)->livingByAgeBand();

        self::assertSame(
            ['0–17' => 1, '18–35' => 0, '36–65' => 0, '66+' => 1],
            array_column($slices, 'value', 'label'),
        );
    }

    /**
     * The cards that need the living individuals share one set, so the
     * restriction on the death events runs once for all of them and not once
     * per card.
     */
    #[Test]
    public function theLivingSetIsReadOnceForAllCards(): void
    {
        $tree = $this->livingTree();

        self::assertSame(1, $this->countLivingSetReads($tree, shareLivingIds: true));
        self::assertSame(3, $this->countLivingSetReads($tree, shareLivingIds: false));
    }

    /**
     * An XREF that PHP reads as an integer, such as 10, is an integer key of the id map. The list
     * for a bound query holds every id as a string.
     */
    #[Test]
    public function theLivingIdsAreListedAsStringsAlsoForDigitOnlyXrefs(): void
    {
        $xrefs = (new LivingIds($this->importFixtureTree('oldest-ties-numeric-xrefs.ged')))->xrefs();

        sort($xrefs, SORT_STRING);

        self::assertSame(['10', '11', '12', '9'], $xrefs);
    }

    /**
     * Counts how often the cards read the living set from the database.
     *
     * @param Tree $tree           The tree the cards are computed for
     * @param bool $shareLivingIds Whether the repositories share one reader
     *
     * @return int The number of queries that carry the death event restriction
     */
    private function countLivingSetReads(Tree $tree, bool $shareLivingIds): int
    {
        $datedEvents = new DatedEvents($tree);
        $deathYears  = new VisibleDeathYears($tree, $datedEvents);
        $livingIds   = new LivingIds($tree);
        $lifeSpanIds = $shareLivingIds ? $livingIds : new LivingIds($tree);
        $healthIds   = $shareLivingIds ? $livingIds : new LivingIds($tree);
        $family      = new FamilyRepository($tree, $deathYears, $livingIds, new NonBirthLinks($tree));
        $lifeSpan    = new LifeSpanRepository(
            $tree,
            self::statisticsData($tree),
            new IsoCountryMap(),
            $datedEvents,
            $lifeSpanIds,
            $deathYears,
        );
        $health     = new TreeHealthRepository($tree, $datedEvents, $healthIds);
        $connection = DB::connection();

        $connection->flushQueryLog();
        $connection->enableQueryLog();

        try {
            $family->countLivingAndDeceased();
            $family->classifyLivingIndividuals();

            $lifeSpan->livingByAgeBand();
            $lifeSpan->topOldestLiving(10);

            $health->missingEventGaps();

            $queries = $connection->getQueryLog();
        } finally {
            $connection->disableQueryLog();
        }

        $reads = 0;

        foreach ($queries as $query) {
            if (in_array("%\n1 DEAT%", $query['bindings'], true)) {
                ++$reads;
            }
        }

        return $reads;
    }

    /**
     * Pin the host decision separately from the module's current SQL predicate.
     * This fixture is the parity reference for adding event and relative evidence.
     */
    #[Test]
    public function theHostDistinguishesConclusiveEventsFromRelativeEvidence(): void
    {
        $tree = $this->importFixtureTree('living-core-parity.ged');
        $tree->setPreference('MAX_ALIVE_AGE', '120');

        $expected = [
            'I_OCCUPATION'    => true,
            'I_MARRIAGE'      => true,
            'I_CHILD'         => true,
            'I_RECENT_BIRTH'  => false,
            'I_BARE_BURIAL'   => false,
            'I_PLACED_BURIAL' => true,
            'I_NO_EVIDENCE'   => false,
        ];

        foreach ($expected as $xref => $isDead) {
            self::assertSame($isDead, $this->individual($tree, $xref)->isDead(), $xref);
        }
    }

    /**
     * Import the fixture tree with dates relative to the current year.
     */
    private function livingTree(): Tree
    {
        $year = (int) date('Y');

        $lines = [
            '0 HEAD',
            '1 CHAR UTF-8',
            '1 GEDC',
            '2 VERS 5.5.1',
            '2 FORM LINEAGE-LINKED',
            '0 @I1@ INDI',
            '1 NAME Old /Ancestor/',
            '1 BIRT',
            '2 DATE 1850',
            '0 @I2@ INDI',
            '1 NAME Young /Living/',
            '1 BIRT',
            '2 DATE 1 JAN ' . ($year - 30),
            '0 @I3@ INDI',
            '1 NAME With /Death/',
            '1 BIRT',
            '2 DATE 1 JAN ' . ($year - 40),
            '1 DEAT Y',
            '0 @I4@ INDI',
            '1 NAME Only /Burial/',
            '1 BIRT',
            '2 DATE 1 JAN ' . ($year - 50),
            '1 BURI',
            '0 @I5@ INDI',
            '1 NAME Undated /Person/',
            '0 @I6@ INDI',
            '1 NAME Old /Range/',
            '1 BIRT',
            '2 DATE BET 1850 AND 1860',
            '0 @I7@ INDI',
            '1 NAME Near /Ceiling/',
            '1 BIRT',
            '2 DATE 1 JAN ' . ($year - 118),
            '0 @I8@ INDI',
            '1 NAME Open /Range/',
            '1 BIRT',
            '2 DATE BET 1850 AND ' . ($year - 30),
            '0 @I9@ INDI',
            '1 NAME Old /Occupation/',
            '1 OCCU Farmer',
            '2 DATE 1700',
            '0 TRLR',
        ];

        return $this->importGedcomTree('living-definition-' . strval($year), implode("\n", $lines));
    }

    /**
     * XREFs of the individuals that the shared definition keeps as living.
     *
     * @return list<string>
     */
    private function livingXrefs(Tree $tree): array
    {
        $query = LivingIndividuals::restrict(TreeScope::table($tree, 'individuals'), $tree);
        $xrefs = [];

        foreach ($query->orderBy('i_id')->pluck('i_id') as $xref) {
            if (is_string($xref)) {
                $xrefs[] = $xref;
            }
        }

        return $xrefs;
    }
}
