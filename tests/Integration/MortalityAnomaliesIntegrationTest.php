<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Test\Integration;

use MagicSunday\Webtrees\Statistic\Repository\LifeSpanRepository;
use MagicSunday\Webtrees\Statistic\Support\Locale\HistoricalEventCatalog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

use function array_fill;
use function array_push;
use function range;

/**
 * End-to-end test of {@see LifeSpanRepository::mortalityAnomalies()} against
 * a curated fixture: two deaths per year across 1853–1867 with a twelve-death
 * spike in 1860. Only 1860 sits at the centre of a full window whose baseline
 * clears the minimum, so it is the single anomaly the detector reports.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final class MortalityAnomaliesIntegrationTest extends AbstractIntegrationTestCase
{
    /**
     * The spike year is reported with the rolling-window median as its baseline
     * and the deaths-over-baseline multiplier.
     */
    #[Test]
    public function detectsTheSpikeYearWithBaselineAndMultiplier(): void
    {
        $tree   = $this->importFixtureTree('mortality-anomalies.ged');
        $result = self::lifeSpanRepository($tree)->mortalityAnomalies();

        self::assertCount(1, $result);

        $anomaly = $result[0];
        self::assertSame(1860, $anomaly->year);
        self::assertSame(12, $anomaly->deaths);
        self::assertSame(2, $anomaly->baseline);
        self::assertSame(6.0, $anomaly->multiplier);
        self::assertGreaterThan(2.0, $anomaly->zScore);
        // The deaths carry no place, so no country resolves and the year is
        // not annotated with a historical event.
        self::assertSame([], $anomaly->events);
    }

    /**
     * An anomaly year whose death places resolve to a covered country in a
     * covered period is annotated with the coinciding historical event. The
     * fixture spikes 1915 with twelve deaths in Germany, which falls in the
     * First World War.
     */
    #[Test]
    public function annotatesAnomalyYearWithCoincidingHistoricalEvent(): void
    {
        $tree   = $this->importFixtureTree('mortality-events.ged');
        $result = self::lifeSpanRepository($tree)->mortalityAnomalies();

        self::assertCount(1, $result);

        $anomaly = $result[0];
        self::assertSame(1915, $anomaly->year);
        self::assertSame(['First World War (1914–1918)'], $anomaly->events);
    }

    /**
     * A country represented by a single individual does not reach the
     * per-country threshold, even when that individual's death date is an
     * imprecise range (which webtrees stores as two `dates` rows, one per
     * bound). The fixture spikes 1580 with twelve individuals — eleven placeless
     * plus one whose death in France is recorded as "between Jan and Dec 1580" —
     * so France stays at one distinct individual and the year is not annotated,
     * and the spike's death count is the twelve distinct individuals rather than
     * the thirteen underlying date rows. Counting the date rows would change both
     * results.
     */
    #[Test]
    public function singleImpreciseDeathDoesNotReachCountryThreshold(): void
    {
        $tree   = $this->importFixtureTree('mortality-events-approx.ged');
        $result = self::lifeSpanRepository($tree)->mortalityAnomalies();

        self::assertCount(1, $result);
        self::assertSame(1580, $result[0]->year);
        self::assertSame(12, $result[0]->deaths);
        self::assertSame([], $result[0]->events);
    }

    /**
     * Every catalogued event key resolves to a non-empty label: sweeping the
     * full historical year range against all countries exercises every event
     * and would raise on a key without a label.
     */
    #[Test]
    public function everyCatalogueEventResolvesToALabel(): void
    {
        $countries = [
            'DE', 'US', 'FR', 'GB', 'NL', 'PL', 'CH', 'CA', 'DK', 'AU',
            'RU', 'IT', 'CN', 'CZ', 'AT', 'BE', 'NO', 'SE', 'ES', 'IE',
        ];

        for ($year = 1300; $year <= 2025; ++$year) {
            foreach (HistoricalEventCatalog::labelsFor($year, $countries) as $label) {
                self::assertNotSame('', $label);
            }
        }

        // Spot-check a known coincidence resolves to its English label.
        self::assertSame(
            ['First World War (1914–1918)'],
            HistoricalEventCatalog::labelsFor(1915, ['DE']),
        );
    }

    /**
     * A threshold above the spike's standard score suppresses it, confirming the
     * parameter reaches the detector.
     */
    #[Test]
    public function thresholdAboveScoreReturnsNoAnomalies(): void
    {
        $tree = $this->importFixtureTree('mortality-anomalies.ged');

        self::assertSame([], self::lifeSpanRepository($tree)->mortalityAnomalies(4.0));
    }

    /**
     * A tree with no deaths yields an empty list rather than throwing on the
     * empty-window statistics.
     */
    #[Test]
    public function emptyTreeReturnsNoAnomalies(): void
    {
        $tree = $this->importFixtureTree('empty-tree.ged');

        self::assertSame([], self::lifeSpanRepository($tree)->mortalityAnomalies());
    }

    /**
     * A death recorded in both calendars across the turn of a year counts for the
     * Gregorian year alone, whichever date stands first. The two people who died in
     * Germany on 1 January 1919 therefore neither raise the count of 1918 nor bring
     * the First World War into it.
     *
     * @param bool $julianFirst Whether the Julian date stands first
     */
    #[Test]
    #[DataProvider('calendarOrderProvider')]
    public function aDeathInBothCalendarsCountsForItsGregorianYearAlone(bool $julianFirst): void
    {
        $deaths = array_fill(0, 10, "1 DEAT\n2 DATE 1918\n");

        for ($index = 0; $index < 2; ++$index) {
            $deaths[] = self::eventInBothCalendars('DEAT', 1919, $julianFirst, "2 PLAC Berlin, Germany\n");
        }

        $tree   = $this->treeWithDeaths('death-both-calendars', $deaths, range(1908, 1928));
        $result = self::lifeSpanRepository($tree)->mortalityAnomalies();

        self::assertCount(1, $result);
        self::assertSame(1918, $result[0]->year);
        self::assertSame(12, $result[0]->deaths);
        self::assertSame([], $result[0]->events);
    }

    /**
     * The deaths that stand in the record before the one of 1916 without a place.
     *
     * @return array<string, array{string, list<string>}> The deaths and the events next to the year 1916
     */
    public static function firstDeathProvider(): array
    {
        return [
            'a later death'                  => ["1 DEAT\n2 DATE 1945\n2 PLAC Berlin, Germany\n", []],
            'a death without a date'         => ["1 DEAT\n2 PLAC Berlin, Germany\n", []],
            'a later death in the same year' => [
                "1 DEAT\n2 DATE DEC 1916\n2 PLAC Berlin, Germany\n",
                ['First World War (1914–1918)'],
            ],
            'a later death in the same year behind one without a place' => [
                "1 DEAT\n2 DATE NOV 1916\n1 DEAT\n2 DATE DEC 1916\n2 PLAC Berlin, Germany\n",
                ['First World War (1914–1918)'],
            ],
            'a later death before one in the same year' => [
                "1 DEAT\n2 DATE 1945\n2 PLAC Paris, France\n1 DEAT\n2 DATE NOV 1916\n2 PLAC Berlin, Germany\n",
                ['First World War (1914–1918)'],
            ],
            'two places in the same year' => [
                "1 DEAT\n2 DATE NOV 1916\n2 PLAC Berlin, Germany\n1 DEAT\n2 DATE DEC 1916\n2 PLAC Oslo, Norway\n",
                ['First World War (1914–1918)'],
            ],
        ];
    }

    /**
     * The country of a death counts for the year of that death only. Two people have
     * other deaths that stand before the one of 1916 without a place.
     *
     * @param string       $firstDeath The deaths that stand before the last one in the record
     * @param list<string> $events     The events next to the year 1916
     */
    #[Test]
    #[DataProvider('firstDeathProvider')]
    public function theCountryComesFromADeathInTheYearThatCounts(string $firstDeath, array $events): void
    {
        $deaths = [
            ...array_fill(0, 10, "1 DEAT\n2 DATE 1916\n"),
            ...array_fill(0, 2, $firstDeath . "1 DEAT\n2 DATE 1916\n"),
        ];

        $tree   = $this->treeWithDeaths('death-place-other-year', $deaths, range(1906, 1926));
        $result = self::lifeSpanRepository($tree)->mortalityAnomalies();

        self::assertCount(1, $result);
        self::assertSame(1916, $result[0]->year);
        self::assertSame($events, $result[0]->events);
    }

    /**
     * Two people who died in a country are enough to bring its events into a
     * flagged year.
     */
    #[Test]
    public function twoDeathsInACountryBringItsEventsIntoTheYear(): void
    {
        $deaths   = array_fill(0, 8, "1 DEAT\n2 DATE 1916\n");
        $deaths[] = "1 DEAT\n2 DATE 1916\n2 PLAC Berlin, Germany\n";
        $deaths[] = "1 DEAT\n2 DATE 1916\n2 PLAC Berlin, Germany\n";

        $tree   = $this->treeWithDeaths('death-two-in-country', $deaths, range(1906, 1926));
        $result = self::lifeSpanRepository($tree)->mortalityAnomalies();

        self::assertCount(1, $result);
        self::assertSame(1916, $result[0]->year);
        self::assertSame(['First World War (1914–1918)'], $result[0]->events);
    }

    /**
     * The people who died in a country are counted for each flagged year. One death
     * in Germany in 1916 and one in 1942 bring an event into neither year.
     */
    #[Test]
    public function deathsInACountryAreNotAddedUpOverTheYears(): void
    {
        $deaths = [];

        foreach ([1916, 1942] as $year) {
            array_push($deaths, ...array_fill(0, 9, "1 DEAT\n2 DATE {$year}\n"));

            $deaths[] = "1 DEAT\n2 DATE {$year}\n2 PLAC Berlin, Germany\n";
        }

        $tree   = $this->treeWithDeaths('death-one-per-year', $deaths, range(1900, 1960));
        $result = self::lifeSpanRepository($tree)->mortalityAnomalies();

        self::assertCount(2, $result);
        self::assertSame([1916, 1942], [$result[0]->year, $result[1]->year]);
        self::assertSame([], $result[0]->events);
        self::assertSame([], $result[1]->events);
    }

    /**
     * A death recorded as a range over several years counts for the first of them
     * alone, with its country. The two people who died in Germany between 1916 and
     * 1942 bring the First World War into 1916 and nothing into 1942.
     */
    #[Test]
    public function aDeathRangeOverSeveralYearsCountsForItsFirstYearAlone(): void
    {
        $deaths = [
            ...array_fill(0, 8, "1 DEAT\n2 DATE 1916\n"),
            ...array_fill(0, 10, "1 DEAT\n2 DATE 1942\n"),
            ...array_fill(0, 2, "1 DEAT\n2 DATE BET 1916 AND 1942\n2 PLAC Berlin, Germany\n"),
        ];

        $tree   = $this->treeWithDeaths('death-range', $deaths, range(1900, 1960));
        $result = self::lifeSpanRepository($tree)->mortalityAnomalies();

        self::assertCount(2, $result);
        self::assertSame([1916, 1942], [$result[0]->year, $result[1]->year]);
        self::assertSame([12, 12], [$result[0]->deaths, $result[1]->deaths]);
        self::assertSame(['First World War (1914–1918)'], $result[0]->events);
        self::assertSame([], $result[1]->events);
    }

    /**
     * A death in another calendar counts for the Gregorian year it falls in. The
     * month Tishri of the Hebrew year 5661 lies in the autumn of 1900.
     */
    #[Test]
    public function aDeathInTheHebrewCalendarCountsForItsGregorianYear(): void
    {
        $deaths = array_fill(0, 10, "1 DEAT\n2 DATE @#DHEBREW@ 10 TSH 5661\n");

        $tree   = $this->treeWithDeaths('death-hebrew', $deaths, range(1890, 1910));
        $result = self::lifeSpanRepository($tree)->mortalityAnomalies();

        self::assertCount(1, $result);
        self::assertSame(1900, $result[0]->year);
        self::assertSame(12, $result[0]->deaths);
    }

    /**
     * Years before the common era are left out.
     */
    #[Test]
    public function yearsBeforeTheCommonEraAreLeftOut(): void
    {
        $deaths = array_fill(0, 10, "1 DEAT\n2 DATE @#DJULIAN@ 50 B.C.\n");

        foreach (range(40, 60) as $year) {
            $deaths[] = "1 DEAT\n2 DATE @#DJULIAN@ {$year} B.C.\n";
            $deaths[] = "1 DEAT\n2 DATE @#DJULIAN@ {$year} B.C.\n";
        }

        self::assertSame(
            [],
            self::lifeSpanRepository($this->treeWithDeaths('death-bce', $deaths))->mortalityAnomalies(),
        );
    }
}
