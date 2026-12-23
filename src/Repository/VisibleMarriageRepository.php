<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Repository;

use Fisharebest\Webtrees\Date;
use Fisharebest\Webtrees\Fact;
use Fisharebest\Webtrees\Family;
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Tree;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use MagicSunday\Webtrees\Statistic\Enum\MarriageEndReason;
use MagicSunday\Webtrees\Statistic\Model\Marriage\EndedMarriage;
use MagicSunday\Webtrees\Statistic\Model\Marriage\VisibleMarriage;
use MagicSunday\Webtrees\Statistic\Support\Database\DateJoin;
use MagicSunday\Webtrees\Statistic\Support\Database\TreeScope;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\EarliestFact;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\RowCast;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\VisibleFamily;

use function in_array;
use function max;
use function min;

/**
 * Reads the marriages that the viewer may see once per request and hands them to
 * every card that needs them. The host resolves a family together with its members,
 * so a second walk over the families of a large tree would cost as much as the
 * first one.
 *
 * The container creates one instance per request and hands it to every repository
 * that receives it. The marriages stay in memory for the rest of the request. The
 * family records stay only for a viewer to whom relationship privacy applies, see
 * {@see VisibleFamily::withinScope()}.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final class VisibleMarriageRepository
{
    /**
     * The marriages, null until they are read.
     *
     * @var list<VisibleMarriage>|null
     */
    private ?array $marriages = null;

    /**
     * @param Tree $tree The tree whose marriages to read
     */
    public function __construct(
        private readonly Tree $tree,
    ) {
    }

    /**
     * Every family that the viewer may see with a visible marriage fact that
     * carries a usable date. The date index holds no privacy check, so it only
     * narrows the families to read. A date that only a change awaiting approval
     * adds does not bring a family in.
     *
     * @return list<VisibleMarriage>
     */
    public function all(): array
    {
        if ($this->marriages !== null) {
            return $this->marriages;
        }

        $rows = TreeScope::table($this->tree, 'families')
            ->join('dates AS marr', static function (JoinClause $join): void {
                DateJoin::on($join, 'marr', 'f_file', 'f_id', 'MARR');
            })
            ->distinct()
            ->select(['families.f_id AS xref'])
            ->get();

        $xrefs = [];

        foreach ($rows as $row) {
            $xrefs[] = RowCast::string($row, 'xref');
        }

        return $this->marriages = VisibleFamily::collect($this->tree, $xrefs, $this->marriage(...));
    }

    /**
     * The marriages with a dated wedding and a dated end.
     *
     * @return list<EndedMarriage>
     */
    public function ended(): array
    {
        $ended = [];

        foreach ($this->all() as $marriage) {
            if ($marriage->ended instanceof EndedMarriage) {
                $ended[] = $marriage->ended;
            }
        }

        return $ended;
    }

    /**
     * The marriage of one visible family, or null when no visible marriage fact
     * carries a usable date. The earliest one is the wedding. A fact that a pending
     * change removes does not count. When the whole record awaits deletion, its
     * facts count for the year and the divorce until the change is approved, and
     * the marriage has no end.
     *
     * @param Family $family The family
     *
     * @return VisibleMarriage|null The marriage
     */
    private function marriage(Family $family): ?VisibleMarriage
    {
        $awaitsDeletion = $family->isPendingDeletion();
        $weddings       = $family->facts(['MARR'], ignore_deleted: !$awaitsDeletion);
        $year           = EarliestFact::year($weddings);
        $weddingDay     = EarliestFact::date($weddings)?->minimumJulianDay();

        if (
            ($year === null)
            || ($weddingDay === null)
        ) {
            return null;
        }

        $divorces = $this->countingDivorces(
            $weddings,
            $family->facts(['DIV'], ignore_deleted: !$awaitsDeletion),
        );

        $divorced = $divorces->isNotEmpty();

        // A divorce that counts but does not date after the wedding day, such as
        // one dated with the year of the wedding alone, does not hide a later one.
        $divorceDay = EarliestFact::date($divorces, $weddingDay)?->minimumJulianDay();

        // When there are divorces that count but none of them dates after the
        // wedding day, the end is unknown and no later death ended the marriage.
        $endIsUnknown = $divorced && ($divorceDay === null);

        return new VisibleMarriage(
            $year,
            $divorced,
            ($awaitsDeletion || $endIsUnknown) ? null : $this->ending($family, $weddingDay, $divorceDay),
        );
    }

    /**
     * The divorces that can follow a visible wedding. A divorce that is certainly
     * earlier than all of them has a wrong date or belongs to a wedding the viewer
     * may not see, so it neither counts nor ends the marriage.
     *
     * @param Collection<int, Fact> $weddings The visible weddings
     * @param Collection<int, Fact> $divorces The visible divorces
     *
     * @return Collection<int, Fact> The divorces that count
     */
    private function countingDivorces(Collection $weddings, Collection $divorces): Collection
    {
        return $divorces->filter(
            fn (Fact $divorce): bool => $weddings->contains(
                fn (Fact $wedding): bool => !$this->isCertainlyBefore($divorce->date(), $wedding->date()),
            ),
        );
    }

    /**
     * Whether the first date is certainly earlier than the second. That needs a
     * known end of the first date and a known start of the second. The host leaves
     * the qualifier out of the julian days, so "after 1910" ends in 1910 there and
     * "before 1925" starts in 1925. Here "before" ends on the day before the named
     * date and "after" starts on the day after it. The host also takes the bounds of
     * a range in the order they are written, so the last day of the later bound and
     * the first day of the earlier one are picked here. A date counts as the host
     * reads it, so a word it does not know, as in "AFTER 1910", leaves the plain year.
     *
     * @param Date $first  The date that may be the earlier one
     * @param Date $second The date that may be the later one
     *
     * @return bool True when no reading of the dates turns the order around
     */
    private function isCertainlyBefore(Date $first, Date $second): bool
    {
        $endIsKnown   = ($first->qual2 !== '') || in_array($first->qual1, ['', 'BEF', 'TO'], true);
        $startIsKnown = in_array($second->qual1, ['', 'AFT', 'BET', 'FROM'], true);

        if (!$first->isOK() || !$second->isOK() || !$endIsKnown || !$startIsKnown) {
            return false;
        }

        $end = $first->qual1 === 'BEF'
            ? $first->minimumJulianDay() - 1
            : max(
                $first->minimumDate()->maximumJulianDay(),
                $first->maximumDate()->maximumJulianDay(),
            );

        $start = $second->qual1 === 'AFT'
            ? $second->maximumJulianDay() + 1
            : min(
                $second->minimumDate()->minimumJulianDay(),
                $second->maximumDate()->minimumJulianDay(),
            );

        return $end < $start;
    }

    /**
     * The days of the marriage of one visible family, or null when no visible fact
     * dates an end. The marriage ends with the given divorce after the
     * wedding or with the death of a spouse after it, whichever is earlier, see
     * {@see spouseDeathDay()}. The divorce wins a tie.
     *
     * @param Family   $family     The family
     * @param int      $weddingDay The julian day of the wedding
     * @param int|null $divorceDay The julian day of the first divorce that counts and dates after the wedding
     *
     * @return EndedMarriage|null The days of the marriage
     */
    private function ending(
        Family $family,
        int $weddingDay,
        ?int $divorceDay,
    ): ?EndedMarriage {
        $endDay    = $divorceDay;
        $endReason = MarriageEndReason::Divorce;

        foreach (['HUSB' => $family->husband(), 'WIFE' => $family->wife()] as $tag => $spouse) {
            $deathDay = $this->spouseDeathDay($family, $tag, $spouse);

            // A day on or before the wedding cannot end the marriage, and does not
            // make a later event of the same spouse eligible.
            if (
                ($deathDay !== null)
                && ($deathDay > $weddingDay)
                && (($endDay === null) || ($deathDay < $endDay))
            ) {
                $endDay    = $deathDay;
                $endReason = MarriageEndReason::Death;
            }
        }

        return $endDay === null
            ? null
            : new EndedMarriage($family->xref(), $weddingDay, $endDay, $endReason);
    }

    /**
     * The day of the visible death of a spouse, or null when the viewer may not
     * see the spouse, the link to the spouse or a date. Without a dated death the
     * burial counts, otherwise the cremation. Of several events of one kind the
     * first one listed with a valid date counts. This is the date of death on the
     * webtrees pages, see {@see Individual::getDeathDate()}.
     *
     * @param Family          $family The family of the spouse
     * @param string          $tag    `HUSB` or `WIFE`
     * @param Individual|null $spouse The spouse
     *
     * @return int|null The julian day of the death, burial or cremation
     */
    private function spouseDeathDay(
        Family $family,
        string $tag,
        ?Individual $spouse,
    ): ?int {
        if (!$spouse instanceof Individual) {
            return null;
        }

        if (!VisibleFamily::showsSpouse($family, $tag, $spouse->xref())) {
            return null;
        }

        $death = $spouse->getDeathDate();

        return $death->isOK() ? $death->minimumJulianDay() : null;
    }
}
