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
use Fisharebest\Webtrees\Date\AbstractCalendarDate;
use Fisharebest\Webtrees\Fact;
use Fisharebest\Webtrees\Family;
use Fisharebest\Webtrees\GedcomRecord;
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Tree;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use MagicSunday\Webtrees\Statistic\Enum\MarriageEndReason;
use MagicSunday\Webtrees\Statistic\Enum\Sex;
use MagicSunday\Webtrees\Statistic\Model\Family\VisibleChildren;
use MagicSunday\Webtrees\Statistic\Model\Marriage\EndedMarriage;
use MagicSunday\Webtrees\Statistic\Model\Marriage\VisibleCouple;
use MagicSunday\Webtrees\Statistic\Model\Marriage\VisibleMarriage;
use MagicSunday\Webtrees\Statistic\Model\Marriage\VisiblePartner;
use MagicSunday\Webtrees\Statistic\Support\Database\DateJoin;
use MagicSunday\Webtrees\Statistic\Support\Database\EventDate;
use MagicSunday\Webtrees\Statistic\Support\Database\EventDateSet;
use MagicSunday\Webtrees\Statistic\Support\Database\NonBirthLinks;
use MagicSunday\Webtrees\Statistic\Support\Database\TreeScope;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\EarliestFact;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\IndividualWire;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\RowCast;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\VisibleFamily;

use function array_column;
use function array_filter;
use function array_keys;
use function array_map;
use function array_values;
use function count;
use function in_array;
use function max;
use function min;
use function strval;

use const PHP_INT_MIN;

/**
 * Reads the families that the viewer may see once per request and hands out their
 * dates and their children. The host
 * resolves a family together with its members, so a second walk over the families
 * of a large tree would cost as much as the first one.
 *
 * The container creates one instance per request and hands it to every repository
 * that receives it. The dates stay in memory for the rest of the request. The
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
     * The couples, null until they are read.
     *
     * @var list<VisibleCouple>|null
     */
    private ?array $couples = null;

    /**
     * The children by family, null until they are read.
     *
     * @var list<VisibleChildren>|null
     */
    private ?array $children = null;

    /**
     * @param Tree $tree The tree whose marriages to read
     */
    public function __construct(
        private readonly Tree $tree,
    ) {
    }

    /**
     * Every family that the viewer may see and that can hold a date for one of the
     * cards, which is a wedding, a divorce, the births of both partners or the
     * deaths of both partners. A date that the viewer may not see is missing from
     * the couple. The date index holds no privacy check, so it only narrows the
     * families to read. A date that only a change awaiting approval adds does not
     * bring a family in.
     *
     * @return list<VisibleCouple>
     */
    public function couples(): array
    {
        return $this->couples ??= VisibleFamily::collect($this->tree, $this->candidates(), $this->couple(...));
    }

    /**
     * The children of the families that the viewer may see. A family whose children
     * cannot be read because of a malformed record is missing from the list, and so
     * is a family that only a change awaiting approval adds. The families are
     * resolved for {@see couples()} as well, so a request that needs both asks for
     * the children first and reads each family once.
     *
     * @return list<VisibleChildren>
     */
    public function children(): array
    {
        if ($this->children === null) {
            $xrefs = [];

            foreach (TreeScope::table($this->tree, 'families')->select(['f_id AS xref'])->get() as $row) {
                $xrefs[] = RowCast::string($row, 'xref');
            }

            $families   = VisibleFamily::collect($this->tree, $xrefs, $this->coupleWithChildren(...));
            $candidates = array_fill_keys($this->candidates(), true);

            $this->children = array_values(array_filter(array_column($families, 2)));
            $this->couples  = [];

            foreach ($families as [$xref, $couple]) {
                if (isset($candidates[$xref])) {
                    $this->couples[] = $couple;
                }
            }
        }

        return $this->children;
    }

    /**
     * Every marriage that the viewer may see with a usable date of the wedding.
     *
     * @return list<VisibleMarriage>
     */
    public function all(): array
    {
        $marriages = [];

        foreach ($this->couples() as $couple) {
            if ($couple->marriage instanceof VisibleMarriage) {
                $marriages[] = $couple->marriage;
            }
        }

        return $marriages;
    }

    /**
     * The earliest visible wedding of each family.
     */
    public function weddings(): EventDateSet
    {
        return EventDateSet::fromDates(array_filter(array_column($this->couples(), 'wedding')));
    }

    /**
     * The earliest visible divorce of each family.
     */
    public function divorces(): EventDateSet
    {
        return EventDateSet::fromDates(array_filter(array_column($this->couples(), 'divorce')));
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
     * The XREFs of the families that {@see couples()} holds when the viewer may see them.
     *
     * @return list<string>
     */
    private function candidates(): array
    {
        $queries = [
            TreeScope::table($this->tree, 'families')
                ->join('dates AS event', static function (JoinClause $join): void {
                    $join
                        ->on('event.d_file', '=', 'f_file')
                        ->on('event.d_gid', '=', 'f_id')
                        ->whereIn('event.d_fact', ['MARR', 'DIV'])
                        ->where('event.d_julianday1', '<>', 0);
                }),
        ];

        foreach (['BIRT', 'DEAT'] as $fact) {
            $queries[] = TreeScope::table($this->tree, 'families')
                ->join('dates AS husband', static function (JoinClause $join) use ($fact): void {
                    DateJoin::on($join, 'husband', 'f_file', 'f_husb', $fact);
                })
                ->join('dates AS wife', static function (JoinClause $join) use ($fact): void {
                    DateJoin::on($join, 'wife', 'f_file', 'f_wife', $fact);
                });
        }

        $xrefs = [];

        foreach ($queries as $query) {
            foreach ($query->distinct()->select(['families.f_id AS xref'])->get() as $row) {
                $xrefs[RowCast::string($row, 'xref')] = true;
            }
        }

        return array_map(strval(...), array_keys($xrefs));
    }

    /**
     * The dates of one visible family. A fact that a pending change removes does
     * not count. When the whole record awaits deletion, its facts count until the
     * change is approved.
     *
     * @param Family $family The family
     *
     * @return VisibleCouple The dates that the viewer may see
     */
    private function couple(Family $family): VisibleCouple
    {
        $awaitsDeletion = $family->isPendingDeletion();
        $weddings       = $family->facts(['MARR'], ignore_deleted: !$awaitsDeletion);
        $divorces       = $family->facts(['DIV'], ignore_deleted: !$awaitsDeletion);
        $husband        = VisibleFamily::spouse($family, 'HUSB');
        $wife           = VisibleFamily::spouse($family, 'WIFE');

        return new VisibleCouple(
            $this->partner($husband),
            $this->partner($wife),
            $this->firstDate($family, $weddings),
            $this->lastDay($weddings),
            $this->firstDate($family, $divorces),
            $this->marriage(
                $family,
                $weddings,
                $divorces,
                [$husband, $wife],
            ),
        );
    }

    /**
     * The dates and the children of one visible family. The visibility checks of the
     * children read further relatives. When they meet a malformed record, the children
     * are null and the family keeps its couple, as {@see couples()} alone does.
     *
     * @param Family $family The family
     *
     * @return array{string, VisibleCouple, VisibleChildren|null} The XREF, the couple and the children
     */
    private function coupleWithChildren(Family $family): array
    {
        $couple = $this->couple($family);

        try {
            $children = $this->visibleChildren($family, $couple->wedding);
        } catch (InvalidArgumentException) {
            $children = null;
        }

        return [$family->xref(), $couple, $children];
    }

    /**
     * The children of one visible family.
     *
     * @param Family         $family  The family
     * @param EventDate|null $wedding The earliest visible wedding of the family
     *
     * @return VisibleChildren The number, the births and the sexes of the children
     */
    private function visibleChildren(
        Family $family,
        ?EventDate $wedding,
    ): VisibleChildren {
        $children = VisibleFamily::children($family);
        $dated    = [];
        $births   = [];
        $sexes    = [];

        foreach ($children as $child) {
            if (!$child instanceof Individual) {
                continue;
            }

            $withMonth = $child->facts(['BIRT'], ignore_deleted: true)
                ->filter(static fn (Fact $birth): bool => $birth->date()->minimumDate()->month > 0);
            $birth = $this->firstDate(
                $child,
                $withMonth->filter(static fn (Fact $birth): bool => $birth->date()->minimumDate()->day > 0),
            );

            $dated[] = $withMonth;

            if (NonBirthLinks::excludes($child, $family)) {
                continue;
            }

            $sexes[] = IndividualWire::visibleSex($child);

            if ($birth instanceof EventDate) {
                $births[] = $birth;
            }
        }

        // The host stores the first recorded number of children, so the first
        // visible one counts here.
        $recorded = $family->facts(['NCHI'], ignore_deleted: !$family->isPendingDeletion())->first();

        return new VisibleChildren(
            $family->xref(),
            max(count($children), (int) $recorded?->value()),
            $wedding,
            $this->firstDate($family, (new Collection($dated))->flatten(1)),
            $births,
            count(array_keys($sexes, Sex::Male->value, true)),
            count(array_keys($sexes, Sex::Female->value, true)),
        );
    }

    /**
     * The days of a spouse that the viewer may see.
     *
     * @param Individual|null $spouse The visible spouse
     *
     * @return VisiblePartner|null The days, or null without a visible spouse
     */
    private function partner(?Individual $spouse): ?VisiblePartner
    {
        return $spouse instanceof Individual
            ? new VisiblePartner(
                $spouse->xref(),
                EarliestFact::date($spouse->facts(['BIRT'], ignore_deleted: true))?->minimumJulianDay(),
                $this->lastDay($spouse->facts(['DEAT'], ignore_deleted: true)),
            )
            : null;
    }

    /**
     * The earliest date of facts.
     *
     * @param GedcomRecord          $record The record that the date stands for
     * @param Collection<int, Fact> $facts  The facts that the viewer may see
     *
     * @return EventDate|null The lower bound of the date
     */
    private function firstDate(GedcomRecord $record, Collection $facts): ?EventDate
    {
        $date = EarliestFact::date($facts);

        return $date instanceof AbstractCalendarDate
            ? new EventDate(
                $record->xref(),
                $date->format('%@'),
                $date->year,
                $date->month,
                $date->day,
                $date->minimumJulianDay(),
            )
            : null;
    }

    /**
     * The last day that the dates of the facts name.
     *
     * @param Collection<int, Fact> $facts The facts that the viewer may see
     *
     * @return int|null The Julian day
     */
    private function lastDay(Collection $facts): ?int
    {
        $lastDay = null;

        foreach ($facts as $fact) {
            if ($fact->date()->isOK()) {
                $lastDay = max($lastDay ?? PHP_INT_MIN, $this->endOf($fact->date()));
            }
        }

        return $lastDay;
    }

    /**
     * The last day that a date names. The host takes the bounds of a range in the
     * order they are written, so the later one is picked here.
     *
     * @param Date $date The date
     *
     * @return int The Julian day
     */
    private function endOf(Date $date): int
    {
        return max(
            $date->minimumDate()->maximumJulianDay(),
            $date->maximumDate()->maximumJulianDay(),
        );
    }

    /**
     * The course of the marriage of one visible family, or null when no visible
     * marriage fact carries a usable date. The earliest one is the wedding. A
     * family that awaits deletion has no end.
     *
     * @param Family                $family           The family
     * @param Collection<int, Fact> $weddings         The visible weddings
     * @param Collection<int, Fact> $recordedDivorces The visible divorces
     * @param list<Individual|null> $spouses          The visible spouses
     *
     * @return VisibleMarriage|null The marriage
     */
    private function marriage(
        Family $family,
        Collection $weddings,
        Collection $recordedDivorces,
        array $spouses,
    ): ?VisibleMarriage {
        $year       = EarliestFact::year($weddings);
        $weddingDay = EarliestFact::date($weddings)?->minimumJulianDay();

        if (
            ($year === null)
            || ($weddingDay === null)
        ) {
            return null;
        }

        $divorces = $this->countingDivorces($weddings, $recordedDivorces);
        $divorced = $divorces->isNotEmpty();

        // A divorce that counts but does not date after the wedding day, such as
        // one dated with the year of the wedding alone, does not hide a later one.
        $divorceDay = EarliestFact::date($divorces, $weddingDay)?->minimumJulianDay();

        // When there are divorces that count but none of them dates after the
        // wedding day, the end is unknown and no later death ended the marriage.
        $endIsUnknown = $divorced && ($divorceDay === null);

        $divorcedBeforeThat = $divorces->contains(
            static fn (Fact $divorce): bool => ($divorce->date()->qual1 === 'BEF')
                && ($divorce->date()->minimumJulianDay() === $divorceDay),
        );

        $ended = ($family->isPendingDeletion() || $endIsUnknown)
            ? null
            : $this->ending(
                $family,
                $spouses,
                $weddingDay,
                $divorceDay,
                $divorcedBeforeThat,
            );

        // The last possible day of the end limits the duration only when no dated
        // wedding can be earlier than the wedding day.
        $startIsKnown = $weddings->every(
            fn (Fact $wedding): bool => $this->hasKnownStart($wedding->date())
                && !$this->isReversedRange($wedding->date()),
        );

        if (
            ($ended?->endedBeforeThat === true)
            && !$startIsKnown
        ) {
            $ended = null;
        }

        return new VisibleMarriage($year, $divorced, $ended);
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
        $endIsKnown = ($first->qual2 !== '') || in_array($first->qual1, ['', 'BEF', 'TO'], true);

        if (!$first->isOK() || !$second->isOK() || !$endIsKnown || !$this->hasKnownStart($second)) {
            return false;
        }

        $end = $first->qual1 === 'BEF'
            ? $first->minimumJulianDay() - 1
            : $this->endOf($first);

        $start = $second->qual1 === 'AFT'
            ? $second->maximumJulianDay() + 1
            : min(
                $second->minimumDate()->minimumJulianDay(),
                $second->maximumDate()->minimumJulianDay(),
            );

        return $end < $start;
    }

    /**
     * Whether the date names its first possible day. "Before", "to" and the words
     * for an approximate date leave it open.
     *
     * @param Date $date The date
     *
     * @return bool True when the first possible day is known
     */
    private function hasKnownStart(Date $date): bool
    {
        return in_array($date->qual1, ['', 'AFT', 'BET', 'FROM'], true);
    }

    /**
     * Whether the date is a range that names its later bound first, such as
     * "between 1926 and 1910". Its day is then not its first possible day.
     *
     * @param Date $date The date
     *
     * @return bool True for a range in reverse order
     */
    private function isReversedRange(Date $date): bool
    {
        return $date->maximumDate()->minimumJulianDay() < $date->minimumJulianDay();
    }

    /**
     * The days of the marriage of one visible family, or null when no visible fact
     * dates an end. The marriage ends with the given divorce after the
     * wedding or with the death of a spouse after it, whichever is earlier, see
     * {@see spouseDeathDay()}. The divorce wins a tie. A divorce dated
     * "before" a day only limits the end. A couple divorces while both spouses live,
     * so an earlier death does not turn that limit into a known end.
     *
     * @param Family                $family             The family
     * @param list<Individual|null> $spouses            The visible spouses
     * @param int                   $weddingDay         The julian day of the wedding
     * @param int|null              $divorceDay         The julian day of the first divorce that counts and dates after the wedding
     * @param bool                  $divorcedBeforeThat Whether that divorce is dated "before" the day
     *
     * @return EndedMarriage|null The days of the marriage
     */
    private function ending(
        Family $family,
        array $spouses,
        int $weddingDay,
        ?int $divorceDay,
        bool $divorcedBeforeThat,
    ): ?EndedMarriage {
        if (
            $divorcedBeforeThat
            && ($divorceDay !== null)
        ) {
            return new EndedMarriage(
                $family->xref(),
                $weddingDay,
                $divorceDay,
                MarriageEndReason::Divorce,
                true,
            );
        }

        $endDay    = $divorceDay;
        $endReason = MarriageEndReason::Divorce;

        foreach ($spouses as $spouse) {
            $deathDay = $this->spouseDeathDay($spouse);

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
            : new EndedMarriage(
                $family->xref(),
                $weddingDay,
                $endDay,
                $endReason,
            );
    }

    /**
     * The day of the visible death of a spouse, or null without a visible spouse or
     * date. Without a dated death the burial counts, otherwise the cremation. Of
     * several events of one kind the first one listed with a valid date counts. This
     * is the date of death on the webtrees pages, see
     * {@see Individual::getDeathDate()}.
     *
     * @param Individual|null $spouse The visible spouse
     *
     * @return int|null The julian day of the death, burial or cremation
     */
    private function spouseDeathDay(?Individual $spouse): ?int
    {
        $death = $spouse?->getDeathDate();

        return ($death instanceof Date) && $death->isOK() ? $death->minimumJulianDay() : null;
    }
}
