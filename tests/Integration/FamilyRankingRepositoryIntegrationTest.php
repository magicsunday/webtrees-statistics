<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Test\Integration;

use Fisharebest\Webtrees\Auth;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Tree;
use Illuminate\Database\Capsule\Manager as Capsule;
use MagicSunday\Webtrees\Statistic\Model\Ranking\RankingEntry;
use MagicSunday\Webtrees\Statistic\Repository\FamilyRankingRepository;
use PHPUnit\Framework\Attributes\Test;

use function array_filter;
use function array_map;
use function preg_match;

/**
 * Integration tests for {@see FamilyRankingRepository} — the top-N largest
 * families and top-N grandchild rankings. `topLargestFamilies` rides on
 * `children.ged`; the grandchild ranking rides on `grandchild-families.ged`,
 * whose family layout is documented per test.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final class FamilyRankingRepositoryIntegrationTest extends AbstractIntegrationTestCase
{
    private function repository(Tree $tree): FamilyRankingRepository
    {
        return new FamilyRankingRepository($tree);
    }

    /**
     * Four families have the same number of children. The cut-off of the top
     * list keeps the lowest XREFs, whatever order the table returns the rows in.
     */
    #[Test]
    public function topLargestFamiliesBreakTiesByXref(): void
    {
        $tree   = $this->importFixtureTree('family-size-tie.ged');
        $result = $this->repository($tree)->topLargestFamilies(2);

        self::assertSame(
            ['F1', 'F2'],
            array_map(static fn (RankingEntry $entry): string => $entry->xref, $result),
        );
    }

    /**
     * The record holder among families of the same size is the one with the
     * lowest XREF.
     */
    #[Test]
    public function largestFamilyRecordBreaksTiesByXref(): void
    {
        $tree   = $this->importFixtureTree('family-size-tie.ged');
        $record = $this->repository($tree)->largestFamilyRecord();

        self::assertNotNull($record);
        self::assertSame('F1', $record->family->xref());
        self::assertSame(3, $record->count);
    }

    /**
     * The cut-off keeps the same families on every run only when equal sizes
     * are ordered by XREF in the query itself. The test reads the ORDER BY
     * clause of the executed query, so it turns red when that tie order is
     * missing.
     */
    #[Test]
    public function theLargestFamiliesQueryOrdersEqualSizesByXref(): void
    {
        $tree = $this->importFixtureTree('family-size-tie.ged');

        Capsule::connection()->enableQueryLog();
        $this->repository($tree)->topLargestFamilies(2);

        $statements = array_map(static fn (array $entry): string => (string) $entry['query'], Capsule::connection()->getQueryLog());

        Capsule::connection()->disableQueryLog();

        $ordered = array_filter(
            $statements,
            static fn (string $statement): bool => preg_match('/order by \S*f_numchil\S* desc,\s*\S*f_id\S*/i', $statement) === 1,
        );

        self::assertNotSame([], $ordered, 'the query orders equal family sizes by XREF');
    }

    /**
     * Top-N largest families list F1 first (3 children); F2 with 0 children
     * should still appear (the ranking sorts descending by child count, not
     * "only those > 0").
     */
    #[Test]
    public function topLargestFamiliesRanksByChildCount(): void
    {
        $tree   = $this->importFixtureTree('children.ged');
        $result = $this->repository($tree)->topLargestFamilies(10);

        // Two families in the fixture.
        self::assertCount(2, $result);
        // F1 wins with 3 children → first entry carries its XREF and count.
        self::assertSame('F1', $result[0]->xref);
        self::assertSame(3, $result[0]->value);
        // F2 with zero children still appears as a distinct row, not filtered out.
        self::assertSame('F2', $result[1]->xref);
        self::assertSame(0, $result[1]->value);
    }

    /**
     * Top-N families by grandchildren — the children of the family's own
     * children — matching webtrees core's `topTenGrandFamily`. The fixture has
     * three grandparent families with distinct counts whose ranking is
     * deliberately NOT in XREF order, so a result sorted by f_id instead of by
     * grandchild count would fail: G1 (children C1 + C2 with 3 + 2 children of
     * their own → 5), G2 (child C3 with 6 → 6), G3 (child C4 with 1 → 1). The
     * descending-count ranking is therefore G2, G1, G3 while the XREF order is
     * G1, G2, G3. A fourth family G4 has a child C5 who marries but stays
     * childless, so G4 has zero grandchildren and never surfaces (see
     * {@see topGrandchildFamiliesExcludesFamiliesWithoutGrandchildren}).
     */
    #[Test]
    public function topGrandchildFamiliesRanksByGrandchildCount(): void
    {
        $tree   = $this->importFixtureTree('grandchild-families.ged');
        $result = $this->repository($tree)->topGrandchildFamilies(10);

        self::assertCount(3, $result);
        self::assertSame('G2', $result[0]->xref);
        self::assertSame(6, $result[0]->value);
        self::assertSame('G1', $result[1]->xref);
        self::assertSame(5, $result[1]->value);
        self::assertSame('G3', $result[2]->xref);
        self::assertSame(1, $result[2]->value);
    }

    /**
     * The `$limit` caps the result to the highest-ranked families. With the
     * fixture's three qualifying families ranked 6 / 5 / 1, a limit of two keeps
     * G2 and G1 (the two highest by grandchild count) and drops G3.
     */
    #[Test]
    public function topGrandchildFamiliesRespectsTheLimit(): void
    {
        $tree   = $this->importFixtureTree('grandchild-families.ged');
        $result = $this->repository($tree)->topGrandchildFamilies(2);

        self::assertCount(2, $result);
        self::assertSame('G2', $result[0]->xref);
        self::assertSame('G1', $result[1]->xref);
    }

    /**
     * A grandparent family whose only child marries but stays childless (G4 /
     * child C5 / childless spouse-family C5F) contributes zero grandchildren and
     * must not appear at all — the families → CHIL → FAMS → CHIL inner join
     * yields no row for it. Guards against an accidental switch to a LEFT join
     * that would surface such families with a count of zero.
     */
    #[Test]
    public function topGrandchildFamiliesExcludesFamiliesWithoutGrandchildren(): void
    {
        $tree   = $this->importFixtureTree('grandchild-families.ged');
        $result = $this->repository($tree)->topGrandchildFamilies(10);

        // A LEFT-join regression would surface G4 as a fourth, count-zero row,
        // so anchor both the cardinality and the specific absence.
        self::assertCount(3, $result);

        $xrefs = array_map(static fn (RankingEntry $entry): string => $entry->xref, $result);

        self::assertNotContains('G4', $xrefs);
    }

    /**
     * When two families share the same grandchild count and the limit cuts
     * through the tie, the deterministic `f_id ASC` tie-break keeps the
     * lexicographically smaller XREF so the capped Top-N is stable across runs.
     * The fixture declares family FB before FA, both with exactly two
     * grandchildren, and a limit of one cuts the tie; the ASC ordering keeps FA.
     *
     * Note on engine coverage: this asserts the tie-break DIRECTION (flipping it
     * to `f_id DESC` surfaces FB and fails here). It cannot prove a fully removed
     * tie-break on the SQLite test engine, whose `GROUP BY` happens to emit rows
     * in grouping-key (`f_id`) order; on MySQL an absent `ORDER BY f_id` is the
     * real non-determinism the production clause guards against.
     */
    #[Test]
    public function topGrandchildFamiliesBreaksCountTiesByXref(): void
    {
        $tree   = $this->importFixtureTree('grandchild-families-tie.ged');
        $result = $this->repository($tree)->topGrandchildFamilies(1);

        self::assertCount(1, $result);
        self::assertSame('FA', $result[0]->xref, 'The f_id ASC tie-break keeps the smaller XREF despite FB being declared first');
        self::assertSame(2, $result[0]->value);
    }

    /**
     * A hidden family of a child hides the grandchildren in it. The visitor sees the
     * grandparents and their child, but no way to the grandchildren.
     */
    #[Test]
    public function theGrandchildrenOfAHiddenFamilyDoNotCount(): void
    {
        $tree = $this->importFixtureTree('grandchild-families-privacy.ged');
        $tree->setPreference('SHOW_PRIVATE_RELATIONSHIPS', '0');

        $asAdmin = $this->repository($tree)->topGrandchildFamilies(1);

        self::assertCount(1, $asAdmin);
        self::assertSame('GP', $asAdmin[0]->xref);
        self::assertSame(3, $asAdmin[0]->value);

        Auth::logout();

        self::assertTrue(Registry::familyFactory()->make('GP', $tree)?->canShow(), 'precondition: the grandparents stay visible');
        self::assertSame([], $this->repository($tree)->topGrandchildFamilies(1));
    }

    /**
     * The search ends at the first family below the last place, so the families have
     * to come with the highest number first. Here a family with fewer grandchildren
     * stands between the first one and the winner in XREF order.
     */
    #[Test]
    public function topGrandchildFamiliesFindsTheWinnerBehindASmallerFamily(): void
    {
        $records = '';

        foreach (['1' => 2, '2' => 1, '3' => 3] as $number => $grandchildren) {
            $children = '';

            for ($child = 1; $child <= $grandchildren; ++$child) {
                $xref = 'K' . $number . $child;
                $children .= '1 CHIL @' . $xref . "@\n";
                $records  .= '0 @' . $xref . "@ INDI\n1 FAMC @M" . $number . "@\n";
            }

            $records .= '0 @C' . $number . "@ INDI\n1 FAMC @G" . $number . "@\n1 FAMS @M" . $number . "@\n"
                . '0 @G' . $number . "@ FAM\n1 CHIL @C" . $number . "@\n"
                . '0 @M' . $number . "@ FAM\n1 HUSB @C" . $number . "@\n" . $children;
        }

        $tree   = $this->importGedcomTree('grandchild-order', "0 HEAD\n1 CHAR UTF-8\n" . $records . "0 TRLR\n");
        $result = $this->repository($tree)->topGrandchildFamilies(1);

        self::assertCount(1, $result);
        self::assertSame('G3', $result[0]->xref);
        self::assertSame(3, $result[0]->value);
    }

    /**
     * The person with the most children has them in two families that are smaller
     * than the largest one, and a person with fewer children stands in front of the
     * holder in XREF order.
     */
    #[Test]
    public function mostChildrenPerPersonAddsTheFamiliesOfAPerson(): void
    {
        $tree = $this->importGedcomTree(
            'most-children-sum',
            "0 HEAD\n1 CHAR UTF-8\n"
            . "0 @P1@ INDI\n1 FAMS @F1@\n"
            . "0 @P2@ INDI\n1 FAMS @F2@\n"
            . "0 @P3@ INDI\n1 FAMS @F3@\n1 FAMS @F4@\n"
            . "0 @F1@ FAM\n1 HUSB @P1@\n1 NCHI 3\n"
            . "0 @F2@ FAM\n1 HUSB @P2@\n1 NCHI 1\n"
            . "0 @F3@ FAM\n1 HUSB @P3@\n1 NCHI 2\n"
            . "0 @F4@ FAM\n1 HUSB @P3@\n1 NCHI 2\n"
            . "0 TRLR\n",
        );

        $holder = $this->repository($tree)->mostChildrenPerPersonRecord();

        self::assertSame('P3', $holder?->individual->xref());
        self::assertSame(4, $holder->count);
    }
}
