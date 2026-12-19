<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Support\Calc;

use Generator;

use function array_keys;
use function array_pop;
use function count;
use function min;

/**
 * Ranks the individuals of a parent-child graph by their number of distinct
 * descendants, most descendants first and equal counts by XREF in byte order,
 * and hands the rows out one at a time.
 *
 * The count of an individual is the size of everything reachable below it, so
 * it is strictly lower than the count of each parent outside its own
 * component. The graph is first condensed into its strongly connected
 * components, because the members of a corrupt cycle share one count and the
 * condensed graph has no cycle left. The ranking then counts every component
 * without a parent component once. It expands a component only when the
 * caller advances past the first row of one of its members. Before each
 * extraction the frontier holds the next candidates, so its largest entry is
 * never smaller than any individual still waiting. Stopping at a row leaves
 * its component's children uncounted unless an earlier expansion queued them.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final readonly class DescendantRanking
{
    /**
     * Prevent instantiation, static-only utility.
     */
    private function __construct()
    {
    }

    /**
     * Yields the individuals with at least one descendant in ranking order.
     *
     * @param array<array-key, list<string>> $childrenOf Children of each individual, keyed by XREF
     *
     * @return Generator<int, array{xref: string, count: int}>
     */
    public static function inRankOrder(array $childrenOf): Generator
    {
        yield from self::rankWithCounter($childrenOf, self::countDescendants(...));
    }

    /**
     * Ranks the graph, asking for an exact count only when a component enters the frontier.
     *
     * @param array<array-key, list<string>>                     $childrenOf       Children of each individual, keyed by XREF
     * @param callable(array<string, list<string>>, string): int $countDescendants Walks descendants from a component member
     *
     * @return Generator<int, array{xref: string, count: int}>
     */
    private static function rankWithCounter(array $childrenOf, callable $countDescendants): Generator
    {
        $adjacency = self::adjacency($childrenOf);

        [$representativeOf, $groups] = self::components($adjacency);

        // A component has a parent component when an edge from another
        // component reaches it, and only the components without one start.
        $hasParent = [];

        foreach ($adjacency as $parent => $children) {
            $parentRepresentative = $representativeOf[(string) $parent] ?? '';

            foreach ($children as $child) {
                $childRepresentative = $representativeOf[$child] ?? '';

                if ($childRepresentative !== $parentRepresentative) {
                    $hasParent[$childRepresentative] = true;
                }
            }
        }

        $frontier = new DescendantFrontier();
        $queued   = [];
        $expanded = [];

        foreach ($representativeOf as $node => $representative) {
            $node = (string) $node;

            if (
                ($node === $representative)
                && !isset($hasParent[$node])
            ) {
                $queued[$node] = true;

                self::enqueue($frontier, $groups[$node] ?? [$node], $adjacency, $countDescendants);
            }
        }

        while (!$frontier->isEmpty()) {
            [$count, $xref] = $frontier->extract();

            if ($count === 0) {
                return;
            }

            yield ['xref' => $xref, 'count' => $count];

            $representative = $representativeOf[$xref] ?? $xref;

            if (isset($expanded[$representative])) {
                continue;
            }

            $expanded[$representative] = true;

            foreach ($groups[$representative] ?? [$representative] as $member) {
                foreach ($adjacency[$member] ?? [] as $child) {
                    $childRepresentative = $representativeOf[$child] ?? $child;

                    if (($childRepresentative === $representative) || isset($queued[$childRepresentative])) {
                        continue;
                    }

                    $queued[$childRepresentative] = true;

                    self::enqueue(
                        $frontier,
                        $groups[$childRepresentative] ?? [$childRepresentative],
                        $adjacency,
                        $countDescendants,
                    );
                }
            }
        }
    }

    /**
     * Copies the map and adds every child as a key of its own, so a node
     * without children is part of the graph too. A digit-only XREF is an
     * integer key here like in any PHP array, so the readers cast keys back
     * to strings.
     *
     * @param array<array-key, list<string>> $childrenOf
     *
     * @return array<string, list<string>>
     */
    private static function adjacency(array $childrenOf): array
    {
        $adjacency = [];

        foreach ($childrenOf as $parent => $children) {
            $adjacency[(string) $parent] = $children;
        }

        foreach ($childrenOf as $children) {
            foreach ($children as $child) {
                $adjacency[$child] ??= [];
            }
        }

        return $adjacency;
    }

    /**
     * Finds the strongly connected components with an iterative Tarjan walk,
     * so a deep line cannot run into a recursion limit. A component is named
     * by one of its members, its representative.
     *
     * @param array<string, list<string>> $adjacency
     *
     * @return array{0: array<string, string>, 1: array<string, list<string>>} Representative of each node and
     *                                                                         the members of every component that
     *                                                                         holds more than one node
     */
    private static function components(array $adjacency): array
    {
        $index            = [];
        $low              = [];
        $onStack          = [];
        $stack            = [];
        $representativeOf = [];
        $groups           = [];
        $counter          = 0;

        foreach (array_keys($adjacency) as $root) {
            $root = (string) $root;

            if (isset($index[$root])) {
                continue;
            }

            $index[$root] = $counter;
            $low[$root]   = $counter;
            ++$counter;

            $stack[]        = $root;
            $onStack[$root] = true;
            $work           = [[$root, 0]];

            while ($work !== []) {
                $top      = count($work) - 1;
                $node     = $work[$top][0];
                $next     = $work[$top][1];
                $children = $adjacency[$node] ?? [];

                if ($next < count($children)) {
                    $work[$top][1] = $next + 1;
                    $child         = $children[$next];

                    if (!isset($index[$child])) {
                        $index[$child] = $counter;
                        $low[$child]   = $counter;
                        ++$counter;

                        $stack[]         = $child;
                        $onStack[$child] = true;
                        $work[]          = [$child, 0];
                    } elseif (isset($onStack[$child])) {
                        $low[$node] = min($low[$node] ?? 0, $index[$child]);
                    }

                    continue;
                }

                array_pop($work);

                if (($low[$node] ?? 0) === ($index[$node] ?? 0)) {
                    $group = [];

                    do {
                        $member = (string) array_pop($stack);
                        unset($onStack[$member]);

                        $representativeOf[$member] = $node;
                        $group[]                   = $member;
                    } while ($member !== $node);

                    if (count($group) > 1) {
                        $groups[$node] = $group;
                    }
                }

                if ($work !== []) {
                    $parent = $work[count($work) - 1][0];

                    $low[$parent] = min($low[$parent] ?? 0, $low[$node] ?? 0);
                }
            }
        }

        return [$representativeOf, $groups];
    }

    /**
     * Counts the descendants of a component once and queues each of its members
     * with that count.
     *
     * @param DescendantFrontier                                 $frontier         Pending candidates, ordered by count and XREF
     * @param list<string>                                       $group            Members of this component
     * @param array<string, list<string>>                        $adjacency        Children of each individual, keyed by XREF
     * @param callable(array<string, list<string>>, string): int $countDescendants Walks descendants from a component member
     */
    private static function enqueue(
        DescendantFrontier $frontier,
        array $group,
        array $adjacency,
        callable $countDescendants,
    ): void {
        $count = null;

        foreach ($group as $member) {
            $count ??= $countDescendants($adjacency, $member);

            $frontier->insert([$count, $member]);
        }
    }

    /**
     * Counts what is reachable below a start node, without the node itself.
     *
     * @param array<string, list<string>> $adjacency
     */
    private static function countDescendants(array $adjacency, string $start): int
    {
        $visited = [$start => true];
        $queue   = [$start];

        while ($queue !== []) {
            $current = array_pop($queue);

            foreach ($adjacency[$current] ?? [] as $child) {
                if (isset($visited[$child])) {
                    continue;
                }

                $visited[$child] = true;
                $queue[]         = $child;
            }
        }

        return count($visited) - 1;
    }
}
