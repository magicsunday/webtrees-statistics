<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Repository;

use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Tree;
use InvalidArgumentException;
use MagicSunday\Webtrees\Statistic\Model\Ranking\RankingEntry;
use MagicSunday\Webtrees\Statistic\Model\Tree\GenerationDepthReport;
use MagicSunday\Webtrees\Statistic\Support\Calc\DescendantRanking;
use MagicSunday\Webtrees\Statistic\Support\Calc\GenerationDepth;
use MagicSunday\Webtrees\Statistic\Support\Database\ChunkedWhereIn;
use MagicSunday\Webtrees\Statistic\Support\Database\GedcomByXref;
use MagicSunday\Webtrees\Statistic\Support\Database\TreeScope;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\RecordName;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\RowCast;

use function array_keys;
use function array_map;
use function array_merge;
use function array_slice;
use function array_unique;
use function array_values;
use function count;
use function max;
use function uksort;

/**
 * Brick-wall surfacing for the Family tab. Computes the tree-wide maximum
 * generation depth and the per-individual "generations below me" histogram, so
 * the viewer can see at a glance whether their tree is broadly shallow (most
 * lines stop at parents or grandparents) or has a few deep verified chains
 * alongside many unfinished lines.
 *
 * Reuses {@see ParentMap} so the same SQL pass that feeds the Lacy
 * pedigree-completeness widget also feeds this one, avoiding a second full FAMC
 * + FAM scan.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final readonly class GenerationDepthRepository
{
    /**
     * Show exactly one concrete chain. When multiple lineages reach the
     * tree-wide maximum depth, the displayed chain is the one with the
     * youngest-leaf BIRT (= the still-living-or-recent branch); the total chain
     * count is surfaced separately so the reader knows others exist without the
     * card being flooded by 4-5 near-identical chains that diverge only at the
     * leaf.
     */
    private const int MAX_CHAINS_RENDERED = 1;

    /**
     * @param Tree                $tree                The tree the statistics are computed for
     * @param ParentMapRepository $parentMapRepository Shared parent-of map provider (FAMC + FAM scan)
     */
    public function __construct(
        private Tree $tree,
        private ParentMapRepository $parentMapRepository,
    ) {
    }

    /**
     * Tree-wide generation-depth summary: longest recorded vertical descent,
     * histogram across all individuals appearing in the parentage graph
     * (`[depth => count]`), a `capped` flag that signals whether the {@see
     * GenerationDepth::MAX_DEPTH} guard tripped, one concrete chain (resolved
     * to {@see Individual} objects) anchored at the youngest-BIRT leaf that
     * reaches the tree-wide maximum depth, and the total number of distinct
     * leaf-anchored chains so the view can advertise "+N more" when more than
     * one exists.
     */
    public function summary(): GenerationDepthReport
    {
        $parentOf   = $this->parentMapRepository->build();
        $result     = GenerationDepth::compute($parentOf);
        $upDistance = GenerationDepth::upDistanceCache($parentOf);
        $childrenOf = GenerationDepth::childrenMap($parentOf);

        $byLeaf = $this->collectDistinctChainsKeyedByLeaf(
            $parentOf,
            $upDistance,
            $childrenOf,
            $result['maxDepth'],
        );

        // Sort the distinct chains youngest-leaf first so the
        // present-day reader recognises the lineage end. A missing
        // BIRT julian-day falls back to alphabetical leaf ID, which
        // keeps the order stable across reloads.
        // array_keys() yields int for numeric-only XREFs; normalise to
        // string so birthJulianDaysForLeaves() receives the list<string>
        // its signature promises.
        $leafBirthJday = $this->birthJulianDaysForLeaves(
            array_map(static fn (int|string $id): string => (string) $id, array_keys($byLeaf)),
        );

        // Keys are leaf XREFs; PHP delivers them as int for numeric-only
        // XREFs ("54"), so the comparator must accept int|string.
        uksort($byLeaf, static function (int|string $a, int|string $b) use ($leafBirthJday): int {
            $jdayA = $leafBirthJday[$a] ?? 0;
            $jdayB = $leafBirthJday[$b] ?? 0;

            if ($jdayA !== $jdayB) {
                return $jdayB <=> $jdayA;
            }

            // Compare as strings: the keys are int|string XREFs, and a mixed
            // int|string spaceship is non-comparable — a string tie-break keeps
            // the order deterministic across engines.
            return (string) $a <=> (string) $b;
        });

        $top    = array_slice($byLeaf, 0, self::MAX_CHAINS_RENDERED, true);
        $chains = [];

        // Resolve every rendered chain member from a single bulk gedcom fetch
        // rather than one `IndividualFactory::make()` round-trip per id: a deep
        // lineage chain is `maxDepth + 1` individuals long, so the per-id loop
        // issued one `SELECT i_gedcom` per member and grew with the depth
        // (GH-154). Passing the pre-fetched gedcom as the factory's third
        // argument skips that lookup, keeping the resolution a single query.
        // Flatten every rendered chain and de-duplicate the ids: should more
        // than one chain ever be rendered, sibling chains share most of their
        // ancestors, so the union keeps the placeholder count (and the fetched
        // row set) minimal.
        $gedcomByXref = GedcomByXref::fetch(
            $this->tree,
            array_values(array_unique(array_merge(...array_values($top)))),
        );

        foreach ($top as $chainIds) {
            $resolved = [];

            foreach ($chainIds as $id) {
                $individual = Registry::individualFactory()->make($id, $this->tree, $gedcomByXref[$id] ?? null);

                if ($individual instanceof Individual) {
                    $resolved[] = $individual;
                }
            }

            if ($resolved !== []) {
                $chains[] = $resolved;
            }
        }

        return new GenerationDepthReport(
            maxDepth: $result['maxDepth'],
            distribution: $result['distribution'],
            capped: $result['capped'],
            chains: $chains,
            totalChainCount: count($byLeaf),
        );
    }

    /**
     * For every leaf descendant whose longest upward chain reaches `$maxDepth`,
     * reconstruct the chain by walking up via parents. Keys are leaf IDs — so
     * two structurally different upward paths landing on the same leaf collapse
     * to one entry (the alphabetically preferred path through the parents). The
     * leaf is the most recognisable end of the chain for a present-day reader,
     * so keying by leaf matches the user-visible notion of "the same line".
     *
     * @param array<array-key, array{0: string|null, 1: string|null}> $parentOf
     * @param array<array-key, int>                                   $upDistance
     * @param array<array-key, list<string>>                          $childrenOf
     *
     * @return array<array-key, list<string>>
     */
    private function collectDistinctChainsKeyedByLeaf(array $parentOf, array $upDistance, array $childrenOf, int $maxDepth): array
    {
        $byLeaf = [];

        foreach ($upDistance as $leafId => $distance) {
            if ($distance !== $maxDepth) {
                continue;
            }

            // In the over-cap region (a descent line longer than
            // GenerationDepth::MAX_DEPTH) the upward distance saturates, so
            // interior nodes also report `upDistance == maxDepth`. Restrict the
            // chain endpoints to GENUINE leaves (no children) so a single
            // >MAX_DEPTH lineage is reconstructed and counted once, not once per
            // clamped interior node (issue #167). For any tree that never trips
            // `capped` every max-depth node is already a genuine leaf, so this
            // is a no-op there.
            if (isset($childrenOf[$leafId])) {
                continue;
            }

            // $leafId arrives as int for numeric-only XREFs (array-key
            // coercion); cast so the string-typed walk accepts it.
            $chain = GenerationDepth::walkUpFromLeaf($parentOf, $upDistance, (string) $leafId, $maxDepth);

            if ($chain === null) {
                continue;
            }

            if ($chain === []) {
                continue;
            }

            $byLeaf[$leafId] = $chain;
        }

        return $byLeaf;
    }

    /**
     * Top-N ancestors ranked by their total documented descendant count
     * (transitive: children + grandchildren + great-grandchildren + …).
     * Surfaces the structural "roots" of the tree — the individuals whose
     * branches actually carry the rest of the recorded lineage.
     *
     * {@see DescendantRanking} counts a descendant reached through two different
     * grandparents once per ancestor. It counts the components without a parent
     * component first, and the children of a row only when the next row is asked
     * for. The graph preparation still visits every individual.
     *
     * An ancestor whom the viewer may not see keeps the row, and
     * `Individual::fullName()` puts the "Private" placeholder in place of the name
     * when the viewer may not read the name either.
     *
     * @param int $topN Maximum number of rows to return (default 10)
     *
     * @return list<RankingEntry> XREF + display label + descendant count, most descendants first
     */
    public function topAncestorsByDescendantCount(int $topN = 10): array
    {
        if ($topN <= 0) {
            return [];
        }

        $childrenOf = GenerationDepth::childrenMap($this->parentMapRepository->build());

        // The ranking is lazy and leaves out the individuals without a
        // descendant. A record that cannot be built or read is skipped and the
        // next row takes its place, so the podium still holds as many rows as
        // there are individuals to show.
        $entries = [];

        foreach (DescendantRanking::inRankOrder($childrenOf) as $row) {
            try {
                $individual = Registry::individualFactory()->make($row['xref'], $this->tree);

                if (!$individual instanceof Individual) {
                    continue;
                }

                // One row per ancestor in a list (not a name-keyed map), so
                // two same-named ancestors stay distinct; the XREF is the
                // row's stable identity.
                $entries[] = RankingEntry::forRecord(
                    $individual,
                    RecordName::plain($individual->fullName()),
                    $row['count'],
                );
            } catch (InvalidArgumentException) {
                // The host rejects a malformed record, the one of the ancestor or
                // one of a relative that is read for the visibility.
                continue;
            }

            if (count($entries) >= $topN) {
                break;
            }
        }

        return $entries;
    }

    /**
     * Bulk-fetch the BIRT julian-day for every leaf id. Returns a `[leafId =>
     * julianDay]` map; ids with no Gregorian/Julian BIRT date are simply absent
     * (the caller treats absence as "rank below dated leaves").
     *
     * The leaf set is the leaves of the tree, so on a flat tree it can hold tens
     * of thousands of ids — one placeholder each in a single `whereIn` would
     * overrun the database's prepared-statement ceiling (issue #82). {@see
     * ChunkedWhereIn} slices the id list so each round-trip stays within budget.
     *
     * @param list<string> $leafIds
     *
     * @return array<array-key, int>
     */
    private function birthJulianDaysForLeaves(array $leafIds): array
    {
        if ($leafIds === []) {
            return [];
        }

        $query = TreeScope::table($this->tree, 'dates')
            ->where('d_fact', '=', 'BIRT')
            ->whereIn('d_type', ['@#DGREGORIAN@', '@#DJULIAN@'])
            ->where('d_julianday1', '>', 0)
            ->select(['d_gid', 'd_julianday1']);

        $rows = ChunkedWhereIn::get($query, 'd_gid', $leafIds);

        $out = [];

        foreach ($rows as $row) {
            $id   = RowCast::string($row, 'd_gid');
            $jday = RowCast::int($row, 'd_julianday1');

            if ($id === '') {
                continue;
            }

            if ($jday === 0) {
                continue;
            }

            // Same id can have multiple BIRT date rows; keep the latest.
            $existing = $out[$id] ?? 0;
            $out[$id] = max($existing, $jday);
        }

        return $out;
    }
}
