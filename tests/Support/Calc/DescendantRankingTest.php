<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Test\Support\Calc;

use Generator;
use MagicSunday\Webtrees\Statistic\Support\Calc\DescendantRanking;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

use function array_pop;
use function array_slice;
use function array_unique;
use function array_values;
use function assert;
use function count;
use function is_int;
use function iterator_to_array;
use function mt_rand;
use function mt_srand;
use function strcmp;
use function usort;

/**
 * Unit coverage of {@see DescendantRanking}. The fixed graphs pin literal
 * rankings. The random graphs are compared with a brute-force count that
 * walks the descendants of every individual on its own, so a wrong count, a
 * wrong order and a node that is never reached all show up as a difference.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final class DescendantRankingTest extends TestCase
{
    /**
     * A chain ranks from the root down and leaves the leaf out.
     */
    #[Test]
    public function aChainRanksFromTheRootDown(): void
    {
        self::assertSame(
            [['xref' => 'A', 'count' => 3], ['xref' => 'B', 'count' => 2], ['xref' => 'C', 'count' => 1]],
            $this->ranking(['A' => ['B'], 'B' => ['C'], 'C' => ['D']]),
        );
    }

    /**
     * A descendant reached through two parents counts once for the common
     * ancestor, so the diamond root has three descendants and not four.
     */
    #[Test]
    public function aDiamondCountsTheSharedDescendantOnce(): void
    {
        self::assertSame(
            [
                ['xref' => 'A', 'count' => 3],
                ['xref' => 'B', 'count' => 1],
                ['xref' => 'C', 'count' => 1],
            ],
            $this->ranking(['A' => ['B', 'C'], 'B' => ['D'], 'C' => ['D']]),
        );
    }

    /**
     * Equal counts are ordered by the XREF in byte order, whatever the
     * order of the map is.
     */
    #[Test]
    public function equalCountsAreOrderedByXref(): void
    {
        self::assertSame(
            [['xref' => 'A', 'count' => 1], ['xref' => 'B', 'count' => 1], ['xref' => 'C', 'count' => 1]],
            $this->ranking(['C' => ['X'], 'B' => ['Y'], 'A' => ['Z']]),
        );
    }

    /**
     * Digit-only XREFs are integer keys of the map, they come back as
     * strings and sort in byte order, so "10" stands before "9".
     */
    #[Test]
    public function digitOnlyXrefsComeBackAsStringsInByteOrder(): void
    {
        self::assertSame(
            [['xref' => '10', 'count' => 1], ['xref' => '9', 'count' => 1]],
            $this->ranking([9 => ['1'], 10 => ['2']]),
        );
    }

    /**
     * Every member of a cycle reaches the other members and what hangs off
     * them, so all of them carry the same count. The leaf below the cycle has
     * no descendants and is not part of the ranking.
     */
    #[Test]
    public function aCycleGivesEveryMemberTheSameCount(): void
    {
        self::assertSame(
            [
                ['xref' => 'A', 'count' => 3],
                ['xref' => 'B', 'count' => 3],
                ['xref' => 'C', 'count' => 3],
            ],
            $this->ranking(['A' => ['B'], 'B' => ['C'], 'C' => ['A', 'D']]),
        );
    }

    /**
     * An individual who lists itself as its own child has no descendants,
     * and a cycle above a branch still ranks the branch correctly.
     */
    #[Test]
    public function aSelfLoopHasNoDescendantsAndACycleAboveABranchRanksTheBranch(): void
    {
        self::assertSame([], $this->ranking(['A' => ['A']]));

        self::assertSame(
            [
                ['xref' => 'A', 'count' => 3],
                ['xref' => 'B', 'count' => 3],
                ['xref' => 'C', 'count' => 1],
            ],
            $this->ranking(['A' => ['B'], 'B' => ['A', 'C'], 'C' => ['D'], 'D' => []]),
        );
    }

    /**
     * An empty map has no ranking, and a map of leaves only has none either.
     */
    #[Test]
    public function aMapWithoutDescendantsHasNoRanking(): void
    {
        self::assertSame([], $this->ranking([]));
        self::assertSame([], $this->ranking(['A' => []]));
    }

    /**
     * A caller that stops after the first rows gets the same rows as the start of
     * the complete ranking.
     */
    #[Test]
    public function theFirstRowsEqualThePrefixOfTheCompleteRanking(): void
    {
        $childrenOf = $this->randomForest(1, 60, 3);
        $complete   = $this->ranking($childrenOf);

        $first = [];

        foreach (DescendantRanking::inRankOrder($childrenOf) as $row) {
            $first[] = $row;

            if (count($first) === 5) {
                break;
            }
        }

        self::assertCount(5, $first);
        self::assertSame(array_slice($complete, 0, 5), $first);
    }

    /**
     * Suspending on a row must not yet count the child components. A cycle
     * expands only once, and its two paths to one leaf must queue that leaf once.
     */
    #[Test]
    public function childComponentsAreCountedOnlyAfterTheCallerAdvances(): void
    {
        $childrenOf = ['A' => ['B', 'C'], 'B' => ['A', 'D'], 'C' => ['E'], 'D' => ['E']];
        $count      = new ReflectionMethod(DescendantRanking::class, 'countDescendants');
        $counted    = [];

        /** @param array<string, list<string>> $adjacency */
        $countDescendants = static function (array $adjacency, string $xref) use ($count, &$counted): int {
            $counted[]   = (($xref === 'A') || ($xref === 'B')) ? 'cycle' : $xref;
            $descendants = $count->invoke(null, $adjacency, $xref);
            assert(is_int($descendants));

            return $descendants;
        };

        $ranking = new ReflectionMethod(DescendantRanking::class, 'rankWithCounter');
        $rows    = $ranking->invoke(null, $childrenOf, $countDescendants);
        assert($rows instanceof Generator);

        self::assertSame([], $counted);
        self::assertSame(['xref' => 'A', 'count' => 4], $rows->current());
        self::assertSame(['cycle'], $counted, 'Stopping at the first row need not count either child.');

        $rows->next();

        self::assertSame(['xref' => 'B', 'count' => 4], $rows->current());
        self::assertEqualsCanonicalizing(['cycle', 'C', 'D'], $counted);

        $rows->next();

        self::assertSame(['xref' => 'C', 'count' => 1], $rows->current());
        self::assertEqualsCanonicalizing(['cycle', 'C', 'D'], $counted, 'The cycle does not expand twice.');

        $rows->next();

        self::assertSame(['xref' => 'D', 'count' => 1], $rows->current());
        self::assertEqualsCanonicalizing(['cycle', 'C', 'D', 'E'], $counted);

        $rows->next();

        self::assertFalse($rows->valid());
        self::assertEqualsCanonicalizing(['cycle', 'C', 'D', 'E'], $counted, 'The shared leaf is only counted once.');
    }

    /**
     * Random acyclic graphs with many merging lines give the brute-force
     * ranking for each seed.
     */
    #[Test]
    public function randomDiamondGraphsEqualTheBruteForceRanking(): void
    {
        for ($seed = 1; $seed <= 40; ++$seed) {
            $childrenOf = $this->randomForest($seed, 40, 4);

            self::assertSame($this->bruteForce($childrenOf), $this->ranking($childrenOf), 'seed ' . $seed);
        }
    }

    /**
     * Random graphs that contain cycles, back edges and self loops give the
     * brute-force ranking as well.
     */
    #[Test]
    public function randomCyclicGraphsEqualTheBruteForceRanking(): void
    {
        for ($seed = 100; $seed <= 140; ++$seed) {
            $childrenOf = $this->randomGraph($seed, 30, 3);

            self::assertSame($this->bruteForce($childrenOf), $this->ranking($childrenOf), 'seed ' . $seed);
        }
    }

    /**
     * @param array<array-key, list<string>> $childrenOf
     *
     * @return list<array{xref: string, count: int}>
     */
    private function ranking(array $childrenOf): array
    {
        return array_values(iterator_to_array(DescendantRanking::inRankOrder($childrenOf), false));
    }

    /**
     * Counts the descendants of every individual with its own walk, drops the
     * individuals without descendants and sorts by count and XREF.
     *
     * @param array<array-key, list<string>> $childrenOf
     *
     * @return list<array{xref: string, count: int}>
     */
    private function bruteForce(array $childrenOf): array
    {
        $ids = [];

        foreach ($childrenOf as $parent => $children) {
            $ids[] = (string) $parent;

            foreach ($children as $child) {
                $ids[] = $child;
            }
        }

        $rows = [];

        foreach (array_unique($ids) as $id) {
            $visited = [$id => true];
            $queue   = [$id];

            while ($queue !== []) {
                $current = array_pop($queue);

                foreach ($childrenOf[$current] ?? [] as $child) {
                    if (!isset($visited[$child])) {
                        $visited[$child] = true;
                        $queue[]         = $child;
                    }
                }
            }

            $count = count($visited) - 1;

            if ($count > 0) {
                $rows[] = ['xref' => $id, 'count' => $count];
            }
        }

        usort(
            $rows,
            static function (array $left, array $right): int {
                $byCount = $right['count'] <=> $left['count'];

                return $byCount !== 0 ? $byCount : strcmp($left['xref'], $right['xref']);
            },
        );

        return $rows;
    }

    /**
     * Builds an acyclic graph: a node only has children with a higher number,
     * so lines merge again below a shared ancestor.
     *
     * @return array<array-key, list<string>>
     */
    private function randomForest(int $seed, int $nodes, int $maxChildren): array
    {
        mt_srand($seed);

        $childrenOf = [];

        for ($parent = 0; $parent < $nodes; ++$parent) {
            $children = [];
            $count    = mt_rand(0, $maxChildren);

            for ($index = 0; $index < $count; ++$index) {
                $child      = mt_rand($parent + 1, $nodes);
                $children[] = 'N' . $child;
            }

            if ($children !== []) {
                $childrenOf['N' . $parent] = array_values(array_unique($children));
            }
        }

        return $childrenOf;
    }

    /**
     * Builds a graph in which any node can have any other node as child, so
     * cycles and self loops occur.
     *
     * @return array<array-key, list<string>>
     */
    private function randomGraph(int $seed, int $nodes, int $maxChildren): array
    {
        mt_srand($seed);

        $childrenOf = [];

        for ($parent = 0; $parent < $nodes; ++$parent) {
            $children = [];
            $count    = mt_rand(0, $maxChildren);

            for ($index = 0; $index < $count; ++$index) {
                $children[] = 'N' . mt_rand(0, $nodes);
            }

            if ($children !== []) {
                $childrenOf['N' . $parent] = array_values(array_unique($children));
            }
        }

        return $childrenOf;
    }
}
