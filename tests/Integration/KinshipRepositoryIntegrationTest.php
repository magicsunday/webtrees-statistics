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
use MagicSunday\Webtrees\Statistic\Repository\KinshipRepository;
use MagicSunday\Webtrees\Statistic\Repository\ParentMapRepository;
use MagicSunday\Webtrees\Statistic\Support\Database\NonBirthLinks;
use PHPUnit\Framework\Attributes\Test;

use function array_sum;
use function count;
use function implode;

/**
 * Integration test for {@see KinshipRepository}. Fixture has 6 individuals
 * across 3 generations:
 *
 *   Grossvater @G1@ + Grossmutter @G2@ — generation 0 (no parents)
 *   Vater @V@      — son of G1+G2 — generation 1 (2 known ancestors)
 *   Mutter @M@     — generation 0 (no parents)
 *   Kind @C@       — son of V+M  — generation 2 (V, M, G1, G2 = 4)
 *   Solo @S@       — generation 0 (no parents at all)
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final class KinshipRepositoryIntegrationTest extends AbstractIntegrationTestCase
{
    private function repository(Tree $tree): KinshipRepository
    {
        return new KinshipRepository($tree, new ParentMapRepository($tree, new NonBirthLinks($tree)));
    }

    /**
     * Ancestor-count distribution gives each of 0, 1 and 2 known ancestors its
     * own bar, so the many individuals without a recorded parent do not hide
     * the rest. The four bottom-of-the-tree individuals (G1, G2, M, Solo) have
     * none, Vater has two, and Kind (4 known) lands in the 3-5 bucket.
     */
    #[Test]
    public function ancestorCountDistributionBucketsByKnownAncestors(): void
    {
        $tree   = $this->importFixtureTree('kinship.ged');
        $result = $this->repository($tree)->ancestorCountDistribution();

        // Six individuals total.
        self::assertSame(6, array_sum($result));
        // G1, G2, M and S have no known ancestor, V has two, nobody has one.
        self::assertSame(4, $result[0] ?? null);
        self::assertSame(0, $result[1] ?? null);
        self::assertSame(1, $result[2] ?? null);
        self::assertArrayNotHasKey('0–2', $result);
        // Kind has 4 known ancestors → bucket 3-5
        self::assertSame(1, $result['3–5'] ?? null);
    }

    /**
     * Carl has three known ancestors (Franz, Maria and Gustav), which is the
     * first count of the grouped buckets, Franz has exactly one known ancestor
     * (Gustav) and Maria and Gustav have none.
     */
    #[Test]
    public function ancestorCountDistributionPlacesOneAndThreeKnownAncestors(): void
    {
        $tree   = $this->importFixtureTree('kinship-one-and-three.ged');
        $result = $this->repository($tree)->ancestorCountDistribution();

        self::assertSame(4, array_sum($result));
        self::assertSame(2, $result[0] ?? null);
        self::assertSame(1, $result[1] ?? null);
        self::assertSame(0, $result[2] ?? null);
        self::assertSame(1, $result['3–5'] ?? null);
    }

    /**
     * Average pedigree completeness across the fixture individuals. Vater
     * contributes 2/2 at gen 1 + 0 elsewhere = 1/4 = 0.25. Kind contributes 2/2
     * at gen 1 + 2/4 at gen 2 + 0 elsewhere = 0.25 + 0.125 = 0.375. The other
     * individuals have 0.0, so the average is (0.25 + 0.375) / 6, which is
     * about 0.1042 after rounding.
     */
    #[Test]
    public function averagePedigreeCompletenessAggregatesAcrossPopulation(): void
    {
        $tree   = $this->importFixtureTree('kinship.ged');
        $result = $this->repository($tree)->averagePedigreeCompleteness();

        // (0.25 + 0.375) / 6 = 0.104166..., rounded the way the source rounds it.
        self::assertSame(0.1042, $result);
    }

    /**
     * The grandparents are the parents of both parents, so they fill four places of
     * their generation and count as two known ancestors. One great-grandparent is known
     * as well, and each generation counts against its own number of places.
     */
    #[Test]
    public function anAncestorReachedOnTwoPathsOfOneGenerationCountsOnce(): void
    {
        $tree = $this->importGedcomTree('kinship-collapse', implode("\n", [
            '0 HEAD',
            '1 CHAR UTF-8',
            '0 @GG@ INDI',
            '1 FAMS @F0@',
            '0 @GF@ INDI',
            '1 FAMC @F0@',
            '1 FAMS @F1@',
            '0 @GM@ INDI',
            '1 FAMS @F1@',
            '0 @S@ INDI',
            '1 FAMC @F1@',
            '1 FAMS @F2@',
            '0 @D@ INDI',
            '1 FAMC @F1@',
            '1 FAMS @F2@',
            '0 @C@ INDI',
            '1 FAMC @F2@',
            '0 @F0@ FAM',
            '1 HUSB @GG@',
            '1 CHIL @GF@',
            '0 @F1@ FAM',
            '1 HUSB @GF@',
            '1 WIFE @GM@',
            '1 CHIL @S@',
            '1 CHIL @D@',
            '0 @F2@ FAM',
            '1 HUSB @S@',
            '1 WIFE @D@',
            '1 CHIL @C@',
            '0 TRLR',
        ]) . "\n");

        $repository = $this->repository($tree);

        // The child has five known ancestors, each of the two parents has three.
        self::assertSame(3, $repository->ancestorCountDistribution()['3–5'] ?? null);

        // Shares: child 1/4 + 2/16 + 1/32, each parent 1/4 + 1/16, grandfather 1/8,
        // together 1.15625 for six individuals.
        self::assertSame(0.1927, $repository->averagePedigreeCompleteness());
    }

    /**
     * An uncle marries his niece. Their child reaches the grandparents of the niece
     * once through the uncle and once more, a generation earlier, through the niece.
     */
    #[Test]
    public function anAncestorInTwoGenerationsCountsOnce(): void
    {
        $lines = [
            '0 HEAD',
            '1 CHAR UTF-8',
            '0 @G@ INDI',
            '1 FAMS @F1@',
            '0 @H@ INDI',
            '1 FAMS @F1@',
            '0 @U@ INDI',
            '1 FAMC @F1@',
            '1 FAMS @F3@',
            '0 @S@ INDI',
            '1 FAMC @F1@',
            '1 FAMS @F2@',
            '0 @N@ INDI',
            '1 FAMC @F2@',
            '1 FAMS @F3@',
            '0 @C@ INDI',
            '1 FAMC @F3@',
            '0 @F1@ FAM',
            '1 HUSB @G@',
            '1 WIFE @H@',
            '1 CHIL @U@',
            '1 CHIL @S@',
            '0 @F2@ FAM',
            '1 HUSB @S@',
            '1 CHIL @N@',
            '0 @F3@ FAM',
            '1 HUSB @U@',
            '1 WIFE @N@',
            '1 CHIL @C@',
            '0 TRLR',
        ];

        $repository   = $this->repository($this->importGedcomTree('kinship-uncle-niece', implode("\n", $lines) . "\n"));
        $distribution = $repository->ancestorCountDistribution();

        // The child has five known ancestors and the niece has three.
        self::assertSame(2, $distribution['3–5'] ?? null);
        self::assertSame(0, $distribution['6–8'] ?? null);

        // Shares: child 1/4 + 3/16 + 2/32, niece 1/8 + 2/16, uncle and brother 1/4 each,
        // together 1.25 for six individuals.
        self::assertSame(0.2083, $repository->averagePedigreeCompleteness());
    }

    /**
     * The youngest of a line of six people has five recorded ancestors, the walk ends
     * after four generations.
     */
    #[Test]
    public function theWalkEndsAfterFourGenerations(): void
    {
        $lines = ['0 HEAD', '1 CHAR UTF-8'];

        for ($person = 1; $person <= 6; ++$person) {
            $lines[] = '0 @P' . $person . '@ INDI';

            if ($person > 1) {
                $lines[] = '1 FAMC @F' . ($person - 1) . '@';
            }

            if ($person < 6) {
                $lines[] = '1 FAMS @F' . $person . '@';
            }
        }

        for ($family = 1; $family < 6; ++$family) {
            $lines[] = '0 @F' . $family . '@ FAM';
            $lines[] = '1 HUSB @P' . $family . '@';
            $lines[] = '1 CHIL @P' . ($family + 1) . '@';
        }

        $lines[] = '0 TRLR';

        $repository = $this->repository($this->importGedcomTree('kinship-line', implode("\n", $lines) . "\n"));

        // Shares per generation 1/8, 1/16, 1/32 and 1/64, reached by five, four, three and
        // two people, together 1.0 for six individuals.
        self::assertSame(0.1667, $repository->averagePedigreeCompleteness());
    }

    /**
     * A tree without individuals has a completeness of zero and empty bars.
     */
    #[Test]
    public function aTreeWithoutIndividualsHasNoCompleteness(): void
    {
        $repository = $this->repository($this->importGedcomTree('kinship-empty', "0 HEAD\n1 CHAR UTF-8\n0 TRLR\n"));

        self::assertSame(0.0, $repository->averagePedigreeCompleteness());
        self::assertSame(0, array_sum($repository->ancestorCountDistribution()));
    }

    /**
     * Both cards read the same sums, so the second card costs no query.
     */
    #[Test]
    public function theSecondCardReadsNothingFromTheDatabase(): void
    {
        $repository = $this->repository($this->importFixtureTree('kinship.ged'));

        $repository->averagePedigreeCompleteness();

        DB::connection()->flushQueryLog();
        DB::connection()->enableQueryLog();

        $distribution = $repository->ancestorCountDistribution();
        $queries      = count(DB::connection()->getQueryLog());

        DB::connection()->disableQueryLog();

        self::assertSame(0, $queries);
        self::assertSame(6, array_sum($distribution));
    }
}
