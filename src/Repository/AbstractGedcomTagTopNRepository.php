<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Repository;

use Closure;
use Fisharebest\Webtrees\Tree;
use MagicSunday\Webtrees\Statistic\Aggregator\TopNAggregator;
use MagicSunday\Webtrees\Statistic\Support\Database\TreeScope;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\RowCast;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\VisibleGedcomRow;

use function array_keys;
use function array_map;
use function array_slice;
use function count;

/**
 * Shared scaffolding for Top-N aggregations over an individual-level GEDCOM
 * tag. Subclasses declare which values to harvest from each INDI record (one
 * occupation tag → many possible OCCU lines, one religion tag → both `1 RELI`
 * plus `2 RELI` sub-tags, etc.); the base class owns the iteration over the
 * tree, the case-folded frequency rollup, the descending sort, and the
 * per-instance memoisation that lets `top()` and `countDistinct()` share a
 * single INDI scan.
 *
 * Each INDI row is reduced to the facts of the read tags that the current viewer
 * may see ({@see VisibleGedcomRow}) before the subclasses harvest values, so a value of
 * a hidden record or of a withheld fact is not counted for that viewer and the
 * aggregation depends on who looks.
 *
 * The memoised aggregation lives in a single nullable cache field — the
 * contract is "first call computes, subsequent calls reuse". Repository
 * instances are short-lived (constructed once per Statistic facade per
 * request), so the cache is naturally request-scoped without needing explicit
 * invalidation.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
abstract class AbstractGedcomTagTopNRepository
{
    /**
     * Cached full aggregation (descending count). `null` until the first
     * consumer triggers the scan.
     *
     * @var array<string, int>|null
     */
    private ?array $cache = null;

    /**
     * @param Tree $tree The tree the statistics are computed for
     */
    public function __construct(
        private readonly Tree $tree,
    ) {
    }

    /**
     * Harvest all relevant values for this tag from a single INDI GEDCOM
     * record. Empty list when the record carries no matching value; multiple
     * entries when one INDI carries the tag more than once (e.g. a person with
     * two recorded occupations). The case-folding + frequency rollup is the
     * base class's job — subclasses just return the raw list of values per
     * INDI.
     *
     * @param string $gedcom The INDI record text to scan, the header line plus the visible facts of the tags in readTags()
     *
     * @return list<string>
     */
    abstract protected function extract(string $gedcom): array;

    /**
     * LIKE patterns on the raw INDI text that select the rows which can carry a
     * value for this aggregation. A row that matches none of them yields no
     * value, so it is not loaded. A subclass returns patterns that match at least
     * every row its {@see extract()} reads a value from.
     *
     * @return list<string>
     */
    abstract protected function rowFilterPatterns(): array;

    /**
     * The level-1 tags whose facts {@see extract()} reads, so that only those facts
     * go through the visibility check of the host. The default is null, which
     * keeps every value fact of the row for a repository that reads a fact of any
     * tag.
     *
     * @return list<string>|null
     */
    protected function readTags(): ?array
    {
        return null;
    }

    /**
     * Optional per-value fold resolver handed to {@see TopNAggregator::topN()}.
     * The default is `null`, which folds the values by case alone. A subclass whose values want
     * standardization (the occupation counter) overrides this to return a
     * `Closure(string): array{0: string, 1: string}` mapping a raw value to its
     * [fold key, display label]; every distinct raw value is passed so the
     * override can resolve them in one batch before the count.
     *
     * @param list<string> $distinctValues The distinct raw values about to be counted
     *
     * @return (Closure(string): array{0: string, 1: string})|null Fold resolver, or null to fold by case alone
     */
    protected function foldValue(array $distinctValues): ?Closure
    {
        return null;
    }

    /**
     * The tree the aggregation runs against, exposed to subclasses that need a
     * tree-scoped input (e.g. the occupation counter's language hint) without
     * widening the private constructor dependency.
     */
    final protected function tree(): Tree
    {
        return $this->tree;
    }

    /**
     * Top-N values by descending frequency. The case-folded aggregation
     * collapses spelling variants under the first-seen casing; the limit caps
     * how many keys make it into the returned slice.
     *
     * @param int $limit Maximum number of rows to return
     *
     * @return array<string, int>
     */
    final public function top(int $limit): array
    {
        return array_slice($this->aggregate(), 0, $limit, true);
    }

    /**
     * Number of distinct values (case-folded) recorded across the tree —
     * independent of how `top()` is sliced.
     */
    final public function countDistinct(): int
    {
        return count($this->aggregate());
    }

    /**
     * Run (or replay from cache) the full aggregation.
     *
     * @return array<string, int>
     */
    private function aggregate(): array
    {
        if ($this->cache !== null) {
            return $this->cache;
        }

        // Each row is reduced to the facts the viewer may see, its values are
        // counted and the text is dropped, so no row object or reduced text stays.
        /** @var array<int|string, int> $valueCounts */
        $valueCounts = [];

        foreach (TreeScope::individualGedcomRows($this->tree, $this->rowFilterPatterns()) as $row) {
            $text = VisibleGedcomRow::text(
                $this->tree,
                RowCast::string($row, 'xref'),
                RowCast::string($row, 'gedcom'),
                $this->readTags(),
            );

            foreach ($this->extract($text) as $value) {
                $valueCounts[$value] = ($valueCounts[$value] ?? 0) + 1;
            }
        }

        return $this->cache = TopNAggregator::topN(
            $valueCounts,
            0,
            $this->foldValue(array_map(strval(...), array_keys($valueCounts))),
        );
    }
}
