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
use MagicSunday\Webtrees\Statistic\Support\Calc\GregorianDate;
use MagicSunday\Webtrees\Statistic\Support\Database\BirthDeathPairsQuery;
use MagicSunday\Webtrees\Statistic\Support\Database\DateAggregate;
use MagicSunday\Webtrees\Statistic\Support\Database\DedupedEventDates;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\RowCast;
use MagicSunday\Webtrees\Statistic\Test\Support\Narrowing\PayloadNarrowing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * Integration test for {@see DedupedEventDates}. Webtrees writes TWO `dates`
 * rows for every range date (`BET..AND`, `FROM..TO`) — a lower-bound and an
 * upper-bound row — so any raw `dates` aggregation double-counts the individual
 * and, when the bounds straddle a bucket edge, splits one record across two
 * buckets. The helper collapses every individual to its single lower-bound
 * (representative) row.
 *
 * Fixture (`deduped-event-dates.ged`), BIRT events:
 *  - I1 `1 JAN 1900`               → precise → ONE row (year 1900, month 1, day 1)
 *  - I2 `BET 1850 AND 1855`        → two rows (1850 / 1855), same century, no month
 *  - I3 `1870`                     → year-only → ONE row (year 1870, no month);
 *                                    min == max date, so `array_unique` collapses it
 *  - I4 `BET DEC 1880 AND JAN 1881`→ two rows (Dec 1880 / Jan 1881)
 *  - I5 `MAR 1900`                 → month-only → ONE row (year 1900, month 3)
 *  - I6 `1 JAN 1910` BIRT + `1 JAN 1980` DEAT → exercises fact scoping
 *  - I7 `@#DHEBREW@ 1 TSH 5661`    → non-Gregorian → KEPT (native year 5661,
 *                                    julian day 2415287, converts to 1900)
 *  - I8 `(uncertain)`              → no parseable year → excluded (d_year<>0 filter)
 *
 * So `query(tree, 'BIRT')` yields seven individuals (I1–I7); only the year-less
 * I8 drops out. The Hebrew I7 is no longer filtered by calendar — consumers
 * convert its lower-bound julian day to a Gregorian period via {@see GregorianDate}.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final class DedupedEventDatesTest extends AbstractIntegrationTestCase
{
    /**
     * The raw table carries the doubled rows (guards the premise); the helper
     * collapses them to one row per individual, keeps every calendar (the Hebrew
     * birth is no longer dropped — consumers convert it), and still excludes the
     * year-less row that has no parseable period at all.
     */
    #[Test]
    public function collapsesDoubledRowsKeepsEveryCalendarAndExcludesYearlessRows(): void
    {
        $tree = $this->importFixtureTree('deduped-event-dates.ged');

        $rawRanged = DB::table('dates')
            ->where('d_file', '=', $tree->id())
            ->where('d_fact', '=', 'BIRT')
            ->whereIn('d_gid', ['I2', 'I4'])
            ->count();

        self::assertSame(4, $rawRanged, 'Premise: each BET..AND date writes two rows.');

        $gids = $this->birthGids($tree);

        self::assertSame(['I1', 'I2', 'I3', 'I4', 'I5', 'I6', 'I7'], $gids);
        self::assertContains('I7', $gids, 'Hebrew (non-Gregorian) birth is kept, not excluded.');
        self::assertNotContains('I8', $gids, 'Year-less birth is excluded.');
    }

    /**
     * A non-Gregorian representative row exposes the inputs a period-bucketing
     * consumer needs to convert it: its native `d_year` plus the calendar
     * `d_type` and lower-bound `d_julianday1`. The Hebrew birth `1 TSH 5661`
     * keeps native year 5661 here, and {@see GregorianDate} converts it to the
     * Gregorian year 1900.
     */
    #[Test]
    public function nonGregorianRowExposesConversionInputs(): void
    {
        $tree = $this->importFixtureTree('deduped-event-dates.ged');

        $row = null;

        foreach (DedupedEventDates::query($tree, 'BIRT')->get() as $candidate) {
            if (RowCast::string($candidate, 'd_gid') === 'I7') {
                $row = $candidate;

                break;
            }
        }

        self::assertNotNull($row, 'The Hebrew birth surfaces as a representative row.');
        self::assertSame('@#DHEBREW@', RowCast::string($row, 'd_type'));
        self::assertSame(5661, RowCast::int($row, 'd_year'), 'Native Hebrew year is exposed unconverted.');
        self::assertSame(2415287, RowCast::int($row, 'd_julianday1'), 'Lower-bound julian day for the conversion.');
        self::assertSame(
            1900,
            GregorianDate::year(
                RowCast::string($row, 'd_type'),
                RowCast::int($row, 'd_year'),
                RowCast::int($row, 'd_julianday1'),
            ),
            'Hebrew 5661 converts to Gregorian 1900.',
        );
    }

    /**
     * Each individual's representative row is the lower-bound row — the one with
     * the minimum `d_julianday1` — so its year and month are the lower-bound
     * values, never the upper bound and never a mix.
     */
    #[Test]
    public function representativeRowCarriesLowerBoundYearAndMonth(): void
    {
        $tree = $this->importFixtureTree('deduped-event-dates.ged');

        $yearByGid = [];
        $monByGid  = [];
        $dayByGid  = [];

        foreach (DedupedEventDates::query($tree, 'BIRT')->get() as $row) {
            $gid             = RowCast::string($row, 'd_gid');
            $yearByGid[$gid] = RowCast::int($row, 'd_year');
            $monByGid[$gid]  = RowCast::int($row, 'd_mon');
            $dayByGid[$gid]  = RowCast::int($row, 'd_day');
        }

        PayloadNarrowing::assertValueAt(1900, $yearByGid, 'I1');
        PayloadNarrowing::assertValueAt(1, $monByGid, 'I1');
        PayloadNarrowing::assertValueAt(1, $dayByGid, 'I1', 'Precise date keeps its day.');

        PayloadNarrowing::assertValueAt(1850, $yearByGid, 'I2', 'Lower bound of BET 1850 AND 1855.');

        // Year-only 1870 stays a single row with no month (d_mon = 0).
        PayloadNarrowing::assertValueAt(1870, $yearByGid, 'I3');
        PayloadNarrowing::assertValueAt(0, $monByGid, 'I3', 'Year-only date carries no month.');

        // BET DEC 1880 AND JAN 1881: the lower bound is December 1880, so the
        // representative month must be 12 and the year 1880 — independent
        // column MINs would wrongly pick month 1 from the January row.
        PayloadNarrowing::assertValueAt(1880, $yearByGid, 'I4');
        PayloadNarrowing::assertValueAt(12, $monByGid, 'I4', 'Lower bound month spans backward across the year edge.');
        PayloadNarrowing::assertValueAt(0, $dayByGid, 'I4', 'A year/month range carries no day.');

        // Month-only MAR 1900 keeps its month.
        PayloadNarrowing::assertValueAt(1900, $yearByGid, 'I5');
        PayloadNarrowing::assertValueAt(3, $monByGid, 'I5');
    }

    /**
     * The query is scoped to the requested fact — I6 carries both a BIRT and a
     * DEAT, and each fact surfaces only its own row.
     */
    #[Test]
    public function scopesToTheRequestedFact(): void
    {
        $tree = $this->importFixtureTree('deduped-event-dates.ged');

        $births = [];

        foreach (DedupedEventDates::query($tree, 'BIRT')->get() as $row) {
            $births[RowCast::string($row, 'd_gid')] = RowCast::int($row, 'd_year');
        }

        $deaths = [];

        foreach (DedupedEventDates::query($tree, 'DEAT')->get() as $row) {
            $deaths[RowCast::string($row, 'd_gid')] = RowCast::int($row, 'd_year');
        }

        PayloadNarrowing::assertValueAt(1910, $births, 'I6', 'Birth fact returns the birth year.');
        self::assertSame(['I6' => 1980], $deaths, 'Death fact returns only the single dated death.');
    }

    /**
     * Two same-fact rows that share the minimum `d_julianday1` (e.g. a Gregorian
     * and a Julian birth that map to the same julian day) must not surface the
     * individual twice, so the `GROUP BY d_gid` keeps it exact-once. The
     * calendar, year, month and day come from the Gregorian rows, and the outer
     * fact filter keeps an off-fact tie row from joining back.
     */
    #[Test]
    public function collapsesJulianDayTieToOneRow(): void
    {
        $tree = $this->importFixtureTree('deduped-event-dates.ged');

        self::assertSame(['I1', 'I2', 'I3', 'I4', 'I5', 'I6', 'I7'], $this->birthGids($tree));

        // I1's Gregorian birth is 1 JAN 1900 (d_julianday1 = 2415021, month 1).
        // Every poison row below shares that julian day, so the join-back admits
        // it unless an outer filter rejects it.

        // (a) A second Gregorian BIRT row, month 12 (December): the numeric
        // minimum (1) must win, never the ASCII-smaller 'DEC'. Year stays 1900
        // so this row legitimately survives — it only proves the tie collapses
        // to one row and the numeric month minimum wins.
        DB::table('dates')->insert($this->dateRow($tree, 'BIRT', '@#DGREGORIAN@', 12, 1900));

        // (b) Off-fact (DEAT): the outer d_fact filter must reject it.
        DB::table('dates')->insert($this->dateRow($tree, 'DEAT', '@#DGREGORIAN@', 1, 1));

        // (c) A French Republican and a Hebrew BIRT tie row join I1's collapse.
        // Their years lie below the Gregorian 1900 and the French calendar name
        // sorts before the Gregorian one, so only the preference for the
        // Gregorian rows keeps the calendar and the year.
        DB::table('dates')->insert($this->dateRow($tree, 'BIRT', '@#DFRENCH R@', 1, 108));
        DB::table('dates')->insert($this->dateRow($tree, 'BIRT', '@#DHEBREW@', 1, 1));

        $yearByGid = [];
        $monByGid  = [];
        $typeByGid = [];

        foreach (DedupedEventDates::query($tree, 'BIRT')->get() as $row) {
            $gid             = RowCast::string($row, 'd_gid');
            $yearByGid[$gid] = RowCast::int($row, 'd_year');
            $monByGid[$gid]  = RowCast::int($row, 'd_mon');
            $typeByGid[$gid] = RowCast::string($row, 'd_type');
        }

        self::assertSame(
            ['I1', 'I2', 'I3', 'I4', 'I5', 'I6', 'I7'],
            $this->birthGids($tree),
            'The shared-julian-day tie stays one row per individual.',
        );
        PayloadNarrowing::assertValueAt(1900, $yearByGid, 'I1', 'No tie row of another fact or another calendar corrupts the survivor.');
        PayloadNarrowing::assertValueAt(1, $monByGid, 'I1', 'The numeric month minimum wins the Gregorian tie.');
        PayloadNarrowing::assertValueAt('@#DGREGORIAN@', $typeByGid, 'I1', 'The Gregorian calendar wins although another name sorts before it.');
    }

    /**
     * A tie row without a year stays out of the deduplicated row. A Gregorian one
     * beside a Julian date would otherwise win the calendar and leave the year
     * zero.
     */
    #[Test]
    public function aTieRowWithoutAYearDoesNotJoinBack(): void
    {
        $tree = $this->importBirths(['@#DJULIAN@ 20 DEC 1899']);

        DB::table('dates')->insert($this->dateRow($tree, 'BIRT', '@#DGREGORIAN@', 1, 0));

        $rows = DedupedEventDates::query($tree, 'BIRT')->get();

        self::assertCount(1, $rows);
        self::assertSame(['@#DJULIAN@', 1899, 12, 20], $this->calendarYearMonthDay($rows[0], 'd_'));
    }

    /**
     * Birth dates of one individual and the date that counts. Of the dates of the
     * earliest day, the calendar, year, month and day come from the Gregorian
     * ones when there is one, and among them from the most precise. The Julian
     * 20 DEC 1899 is the Gregorian 1 JAN 1900.
     *
     * @return iterable<string, array{list<string>, array{string, int, int, int}}> The birth dates and the expected calendar, year, month and day
     */
    public static function sameDayBirths(): iterable
    {
        $julian    = '@#DJULIAN@ 20 DEC 1899';
        $gregorian = '@#DGREGORIAN@';

        yield 'a Julian date beside a Gregorian one' => [[$julian, '1 JAN 1900'], [$gregorian, 1900, 1, 1]];
        yield 'the Gregorian date written first' => [['1 JAN 1900', $julian], [$gregorian, 1900, 1, 1]];
        yield 'three dates, one of them a year alone' => [[$julian, '1900', '1 JAN 1900'], [$gregorian, 1900, 1, 1]];
        yield 'four dates of rising precision' => [[$julian, '1900', 'JAN 1900', '1 JAN 1900'], [$gregorian, 1900, 1, 1]];
        yield 'a year alone beside an exact date' => [['1900', '1 JAN 1900'], [$gregorian, 1900, 1, 1]];
        yield 'a Julian date beside a Gregorian year' => [[$julian, '1900'], [$gregorian, 1900, 0, 0]];
        yield 'Julian dates alone' => [[$julian, $julian], ['@#DJULIAN@', 1899, 12, 20]];
        yield 'a Julian year beside an exact Julian date' => [['@#DJULIAN@ 1899', '@#DJULIAN@ 1 JAN 1899'], ['@#DJULIAN@', 1899, 1, 1]];
        yield 'a Julian year alone' => [['@#DJULIAN@ 1899'], ['@#DJULIAN@', 1899, 0, 0]];
        yield 'a year before the common era beside an exact date' => [['44 B.C.', '1 JAN 44 B.C.'], ['@#DJULIAN@', -44, 1, 1]];
        yield 'a French date beside a Gregorian one' => [['@#DFRENCH R@ 11 NIVO 8', '1 JAN 1800'], [$gregorian, 1800, 1, 1]];
        yield 'a later date does not count' => [['1 JAN 1900', '@#DJULIAN@ 21 DEC 1899'], [$gregorian, 1900, 1, 1]];
    }

    /**
     * The helper gives one calendar, year, month and day per individual.
     *
     * @param list<string>                 $births   The `DATE` values of the birth facts
     * @param array{string, int, int, int} $expected The calendar, year, month and day
     */
    #[Test]
    #[DataProvider('sameDayBirths')]
    public function sameDayBirthDatesGiveOneDate(array $births, array $expected): void
    {
        $rows = DedupedEventDates::query($this->importBirths($births), 'BIRT')->get();

        self::assertCount(1, $rows);
        self::assertSame($expected, $this->calendarYearMonthDay($rows[0], 'd_'));
    }

    /**
     * The birth side of the birth to death pairs reads the same values.
     *
     * @param list<string>                 $births   The `DATE` values of the birth facts
     * @param array{string, int, int, int} $expected The calendar, year, month and day
     */
    #[Test]
    #[DataProvider('sameDayBirths')]
    public function theBirthDeathPairsReadTheSameDate(array $births, array $expected): void
    {
        $pairs = BirthDeathPairsQuery::for($this->importBirths($births))
            ->groupBy('individuals.i_id')
            ->select([
                DateAggregate::preferGregorianCalendar('birth', 'birth_type'),
                DateAggregate::preferGregorian('birth', 'd_year', 'birth_year'),
                DateAggregate::preferGregorian('birth', 'd_mon', 'birth_mon'),
                DateAggregate::preferGregorian('birth', 'd_day', 'birth_day'),
            ])
            ->get();

        self::assertCount(1, $pairs);
        self::assertSame($expected, $this->calendarYearMonthDay($pairs[0], 'birth_'));
    }

    /**
     * Without a Gregorian row the Julian calendar ranks behind the others. Its
     * fields count as they are stored, so a Julian calendar beside a Hebrew year
     * would place the birth in the year 5661 or in a month of the Hebrew year.
     */
    #[Test]
    public function aHebrewAndAJulianDateOfOneDayConvertToTheGregorianDay(): void
    {
        $tree = $this->importBirths(['@#DJULIAN@ 11 SEP 1900', '@#DHEBREW@ 1 TSH 5661']);
        $rows = DedupedEventDates::query($tree, 'BIRT')->get();

        self::assertCount(1, $rows);

        [$calendar, $year, $month, $day] = $this->calendarYearMonthDay($rows[0], 'd_');

        self::assertSame(
            [1900, 9, 24],
            GregorianDate::fromEventRow($calendar, $year, $month, $day, RowCast::int($rows[0], 'd_julianday1')),
        );
    }

    /**
     * A date without a month keeps the number zero in the month and day, as the
     * `dates` columns do, and not a missing value.
     */
    #[Test]
    public function aYearAloneKeepsANumberForTheMissingFields(): void
    {
        $row = DedupedEventDates::query($this->importBirths(['@#DJULIAN@ 1899']), 'BIRT')
            ->whereNotNull('d_mon')
            ->whereNotNull('d_day')
            ->get();

        self::assertCount(1, $row);
    }

    /**
     * A tree with one individual who holds the given birth dates and died in 1950.
     *
     * @param list<string> $births The `DATE` values of the birth facts
     *
     * @return Tree
     */
    private function importBirths(array $births): Tree
    {
        $facts = '';

        foreach ($births as $birth) {
            $facts .= "1 BIRT\n2 DATE " . $birth . "\n";
        }

        return $this->importGedcomTree(
            'same-day-births',
            "0 HEAD\n1 CHAR UTF-8\n0 @I1@ INDI\n1 NAME A /T/\n1 SEX M\n" . $facts
            . "1 DEAT\n2 DATE 1 JAN 1950\n0 TRLR\n",
        );
    }

    /**
     * The calendar, year, month and day of a representative row.
     *
     * @param object $row    The row
     * @param string $prefix The column prefix
     *
     * @return array{string, int, int, int}
     */
    private function calendarYearMonthDay(object $row, string $prefix): array
    {
        return [
            RowCast::string($row, $prefix . 'type'),
            RowCast::int($row, $prefix . 'year'),
            RowCast::int($row, $prefix . 'mon'),
            RowCast::int($row, $prefix . 'day'),
        ];
    }

    /**
     * Build a `dates` row sharing I1's birth julian day (2415021) for the
     * tie-collapse test, parameterised by the columns the outer filters guard.
     *
     * @return array<string, int|string>
     */
    private function dateRow(Tree $tree, string $fact, string $type, int $mon, int $year): array
    {
        return [
            'd_gid'        => 'I1',
            'd_file'       => $tree->id(),
            'd_fact'       => $fact,
            'd_type'       => $type,
            'd_day'        => 0,
            'd_mon'        => $mon,
            'd_month'      => '',
            'd_year'       => $year,
            'd_julianday1' => 2415021,
            'd_julianday2' => 2415021,
        ];
    }

    /**
     * Sorted list of individual XREFs the helper returns for BIRT.
     *
     * @return list<string>
     */
    private function birthGids(Tree $tree): array
    {
        $gids = [];

        foreach (DedupedEventDates::query($tree, 'BIRT')->get() as $row) {
            $gids[] = RowCast::string($row, 'd_gid');
        }

        sort($gids);

        return $gids;
    }
}
