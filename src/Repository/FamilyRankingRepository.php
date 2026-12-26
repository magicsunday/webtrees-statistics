<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Repository;

use Fisharebest\Webtrees\Family;
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Tree;
use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Query\JoinClause;
use MagicSunday\Webtrees\Statistic\Model\Ranking\RankingEntry;
use MagicSunday\Webtrees\Statistic\Model\Record\FamilyCountRecord;
use MagicSunday\Webtrees\Statistic\Model\Record\IndividualCountRecord;
use MagicSunday\Webtrees\Statistic\Support\Database\TreeScope;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\RecordName;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\VisibleFamily;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\VisibleRanking;

use function count;
use function max;
use function min;

use const PHP_INT_MAX;

/**
 * Entity rankings and single-record holders for the Family tab — the top-N
 * largest families, the top-N families by grandchild count, and the
 * individual / family record holders. They rank what the viewer may see. The
 * accepted records decide who is checked and in which order, see
 * {@see VisibleRanking}, so a child that only a pending change adds counts for a
 * family that is checked but brings no family in. The same holds for a second
 * `NCHI` line, because webtrees stores only the first one, and in the ranking by
 * grandchildren for a repeated `CHIL` or `FAMS` line, which the link table holds
 * once.
 * The distributions over all families are in {@see ChildrenRepository}.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final readonly class FamilyRankingRepository
{
    /**
     * @param Tree $tree The tree the statistics are computed for
     */
    public function __construct(
        private Tree $tree,
    ) {
    }

    /**
     * The largest families that the viewer may see, equal sizes in XREF order. The
     * number of children is the one that webtrees shows in its lists of families.
     * Each row carries the XREF, so two families with the same label stay distinct
     * in the podium.
     *
     * @param int $limit Maximum number of rows
     *
     * @return list<RankingEntry>
     */
    public function topLargestFamilies(int $limit): array
    {
        return $this->familyEntries($this->largestFamilies($limit));
    }

    /**
     * The families with the most grandchildren that the viewer may see. The number
     * counts the children in the families of the children, as webtrees does, so a
     * hidden grandchild counts when the viewer may read its name or when the tree
     * shows the relationships of hidden records. A family without a counted
     * grandchild is left out.
     *
     * @param int $limit Maximum number of rows
     *
     * @return list<RankingEntry>
     */
    public function topGrandchildFamilies(int $limit): array
    {
        $rows = TreeScope::table($this->tree, 'families')
            ->join('link AS children', static function (JoinClause $join): void {
                $join
                    ->on('children.l_from', '=', 'f_id')
                    ->on('children.l_file', '=', 'f_file')
                    ->where('children.l_type', '=', 'CHIL');
            })
            ->join('link AS mchildren', static function (JoinClause $join): void {
                $join
                    ->on('mchildren.l_file', '=', 'children.l_file')
                    ->on('mchildren.l_from', '=', 'children.l_to')
                    ->where('mchildren.l_type', '=', 'FAMS');
            })
            ->join('link AS gchildren', static function (JoinClause $join): void {
                $join
                    ->on('gchildren.l_file', '=', 'mchildren.l_file')
                    ->on('gchildren.l_from', '=', 'mchildren.l_to')
                    ->where('gchildren.l_type', '=', 'CHIL');
            })
            ->groupBy(['f_id'])
            ->orderBy(new Expression('COUNT(*)'), 'desc')
            ->orderBy('f_id')
            ->select(['f_id AS xref', new Expression('COUNT(*) AS most')])
            ->get();

        $best = VisibleRanking::top(
            $this->tree,
            $rows,
            $limit,
            function (string $xref): ?int {
                $grandchildren = 0;

                foreach ($this->visibleFamily($xref)?->children() ?? [] as $child) {
                    foreach ($child->spouseFamilies() as $family) {
                        $grandchildren += $family->children()->count();
                    }
                }

                return ($grandchildren > 0) ? $grandchildren : null;
            },
        );

        return $this->familyEntries($best);
    }

    /**
     * The person with the most children over all families that the viewer may see
     * the person in, on a tie the one with the smaller XREF. A person who married
     * several times can win here without belonging to the largest family. A child
     * that webtrees lists for the viewer counts once, no matter how often the families
     * name it. A family whose recorded number is higher than the number of these
     * children adds the difference.
     *
     * @return IndividualCountRecord|null The person and the number of children, null
     *                                    when no visible person has a child
     */
    public function mostChildrenPerPersonRecord(): ?IndividualCountRecord
    {
        // A raw expression names the physical table, the query builder adds the
        // prefix only to the names it builds itself.
        $sum = 'SUM(' . DB::connection()->getTablePrefix() . 'families.f_numchil)';

        $rows = TreeScope::table($this->tree, 'link')
            ->where('l_type', '=', 'FAMS')
            ->join('families', static function (JoinClause $join): void {
                $join
                    ->on('families.f_file', '=', 'link.l_file')
                    ->on('families.f_id', '=', 'link.l_to');
            })
            ->where('families.f_numchil', '>', 0)
            ->groupBy('link.l_from')
            ->orderByRaw($sum . ' DESC')
            ->orderBy('link.l_from')
            ->select(['link.l_from AS xref', new Expression($sum . ' AS most')])
            ->get();

        $best = VisibleRanking::top(
            $this->tree,
            $rows,
            1,
            function (string $xref): ?int {
                $listed   = [];
                $unlisted = 0;

                foreach (VisibleFamily::ofSpouse($this->tree, $xref, withRemoved: true) as $family) {
                    $children = [];
                    $recorded = 0;

                    foreach ($family->children() as $child) {
                        $children[$child->xref()] = true;
                    }

                    foreach ($family->facts(['NCHI']) as $fact) {
                        $recorded = max($recorded, (int) $fact->value());
                    }

                    $listed += $children;

                    // A mistyped recorded number can reach the largest integer, so the
                    // sum takes no more than what is left up to it.
                    $unlisted += min(PHP_INT_MAX - $unlisted, max(0, $recorded - count($children)));
                }

                $number = count($listed) + min(PHP_INT_MAX - count($listed), $unlisted);

                return ($number > 0) ? $number : null;
            },
        );

        if ($best === []) {
            return null;
        }

        $individual = Registry::individualFactory()->make($best[0]['xref'], $this->tree);

        return ($individual instanceof Individual)
            ? new IndividualCountRecord(individual: $individual, count: $best[0]['count'])
            : null;
    }

    /**
     * The largest family that the viewer may see.
     *
     * @return FamilyCountRecord|null The family and the number of children, null when
     *                                no visible family has a child
     */
    public function largestFamilyRecord(): ?FamilyCountRecord
    {
        $best = $this->largestFamilies(1)[0] ?? null;

        if (($best === null) || ($best['count'] === 0)) {
            return null;
        }

        $family = $this->visibleFamily($best['xref']);

        return ($family instanceof Family)
            ? new FamilyCountRecord(family: $family, count: $best['count'])
            : null;
    }

    /**
     * The visible families with the most children, equal sizes in XREF order.
     *
     * @param int $limit Maximum number of families
     *
     * @return list<array{xref: string, count: int}>
     */
    private function largestFamilies(int $limit): array
    {
        $rows = TreeScope::table($this->tree, 'families')
            ->orderByDesc('f_numchil')
            ->orderBy('f_id')
            ->select(['f_id AS xref', 'f_numchil AS most'])
            ->get();

        return VisibleRanking::top(
            $this->tree,
            $rows,
            $limit,
            fn (string $xref): ?int => $this->visibleFamily($xref)?->numberOfChildren(),
        );
    }

    /**
     * The family, or null when the viewer may not see the record.
     *
     * @param string $xref The XREF of the family
     */
    private function visibleFamily(string $xref): ?Family
    {
        $family = Registry::familyFactory()->make($xref, $this->tree);

        return ($family?->canShow() === true) ? $family : null;
    }

    /**
     * The rows of a card for the families of a ranking.
     *
     * @param list<array{xref: string, count: int}> $best The families in the order of the ranking
     *
     * @return list<RankingEntry>
     */
    private function familyEntries(array $best): array
    {
        $entries = [];

        foreach ($best as ['xref' => $xref, 'count' => $count]) {
            $family = $this->visibleFamily($xref);

            if ($family instanceof Family) {
                $entries[] = new RankingEntry($family->xref(), RecordName::plain($family->fullName()), $count);
            }
        }

        return $entries;
    }
}
