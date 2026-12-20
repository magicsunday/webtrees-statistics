<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Test\Support\Gedcom;

use MagicSunday\Webtrees\Statistic\Support\Gedcom\GedcomScanner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function preg_match;
use function preg_quote;
use function sort;
use function str_replace;

/**
 * Locks the edge-case behaviour the audit loop on Issue #11 surfaced: empty
 * PLAC sub-lines, range-style date markers, and event-block boundary detection.
 * The classifier and the data-quality counters both lean on these helpers so a
 * regression here would silently miscount.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final class GedcomScannerTest extends TestCase
{
    /** @return iterable<string, array{string, string, bool}> */
    public static function childLinkStatuses(): iterable
    {
        yield 'disproven after another subtag' => ["0 @I1@ INDI\n1 FAMC @F1@\n2 PEDI BIRTH\n2 STAT DISPROVEN", 'F1', true];
        yield 'CRLF' => ["0 @I1@ INDI\r\n1 FAMC @F1@\r\n2 STAT DISPROVEN\r\n", 'F1', true];
        yield 'other family' => ["0 @I1@ INDI\n1 FAMC @F1@\n2 STAT DISPROVEN\n1 FAMC @F10@\n2 STAT PROVEN", 'F10', false];
        yield 'nested status' => ["0 @I1@ INDI\n1 FAMC @F1@\n2 NOTE refuted\n3 STAT DISPROVEN", 'F1', false];
        yield 'other fact' => ["0 @I1@ INDI\n1 FAMC @F1@\n1 BIRT\n2 STAT DISPROVEN", 'F1', false];
        yield 'challenged' => ["0 @I1@ INDI\n1 FAMC @F1@\n2 STAT CHALLENGED", 'F1', false];
        yield 'longer status is not the GEDCOM token' => ["0 @I1@ INDI\n1 FAMC @F1@\n2 STAT DISPROVENSOMETHING", 'F1', false];
    }

    #[Test]
    #[DataProvider('childLinkStatuses')]
    public function detectsOnlyDirectDisprovenStatusOnTheMatchingFamily(string $gedcom, string $family, bool $expected): void
    {
        self::assertSame($expected, GedcomScanner::hasDisprovenChildLink($gedcom, $family));
    }

    /**
     * @return iterable<string, array{0: string, 1: list<string>, 2: bool}>
     */
    public static function datedEventSamples(): iterable
    {
        yield 'dated birth' => ["\n0 @I1@ INDI\n1 BIRT\n2 DATE 1 JAN 1900", ['BIRT', 'DEAT'], true];
        yield 'dated death only' => ["\n0 @I1@ INDI\n1 DEAT\n2 DATE 1 JAN 1950", ['BIRT', 'DEAT'], true];
        yield 'date after other sub-lines of the event' => ["\n0 @I1@ INDI\n1 BIRT\n2 PLAC Berlin\n3 NOTE x\n2 DATE 1900", ['BIRT', 'DEAT'], true];
        yield 'second birth fact carries the date' => ["\n0 @I1@ INDI\n1 BIRT\n2 PLAC Berlin\n1 BIRT\n2 DATE 1900", ['BIRT', 'DEAT'], true];
        yield 'birth without a date' => ["\n0 @I1@ INDI\n1 BIRT\n2 PLAC Berlin", ['BIRT', 'DEAT'], false];
        yield 'death flag without a date' => ["\n0 @I1@ INDI\n1 DEAT Y", ['BIRT', 'DEAT'], false];
        yield 'date of another event does not count' => ["\n0 @I1@ INDI\n1 BIRT\n2 PLAC Berlin\n1 RESI\n2 DATE 1900", ['BIRT', 'DEAT'], false];
        yield 'date of a later event after a dateless birth' => ["\n0 @I1@ INDI\n1 BIRT\n1 MARR\n2 DATE 1900", ['BIRT', 'DEAT'], false];
        yield 'date nested one level deeper does not count' => ["\n0 @I1@ INDI\n1 BIRT\n2 SOUR @S1@\n3 DATE 1900", ['BIRT', 'DEAT'], false];
        yield 'tag outside the list does not count' => ["\n0 @I1@ INDI\n1 BAPM\n2 DATE 1900", ['BIRT', 'DEAT'], false];
        yield 'custom tag that ends in BIRT does not count' => ["\n0 @I1@ INDI\n1 _BIRT\n2 DATE 1900", ['BIRT', 'DEAT'], false];
        yield 'no event at all' => ["\n0 @I1@ INDI\n1 NAME A /B/", ['BIRT', 'DEAT'], false];
        yield 'empty tag list does not match a level-one line without a tag' => ["\n0 @I1@ INDI\n1 \n2 DATE 1900", [], false];
        yield 'empty tag list names no event' => ["\n0 @I1@ INDI\n1 BIRT\n2 DATE 1 JAN 1900", [], false];
    }

    /**
     * An individual whose birth and death facts carry no date line cannot give
     * the viewer a year, and a date that belongs to another event or a deeper
     * level is no date of the fact.
     *
     * @param list<string> $tags
     */
    #[Test]
    #[DataProvider('datedEventSamples')]
    public function hasDatedEventFindsADateLineInsideAnEventOfTheListedTags(string $gedcom, array $tags, bool $expected): void
    {
        self::assertSame($expected, GedcomScanner::hasDatedEvent($gedcom, $tags));
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: bool}>
     */
    public static function eventPlaceSamples(): iterable
    {
        yield 'PLAC with single-word value is recognised' => [
            "\n0 @I1@ INDI\n1 BIRT\n2 DATE 1 JAN 1900\n2 PLAC Berlin",
            'BIRT',
            true,
        ];
        yield 'PLAC with multi-word comma-separated value is recognised' => [
            "\n0 @I1@ INDI\n1 BIRT\n2 PLAC Berlin, Brandenburg, Germany",
            'BIRT',
            true,
        ];
        yield 'empty PLAC followed by NOTE sub-line is rejected' => [
            "\n0 @I1@ INDI\n1 BIRT\n2 PLAC\n3 NOTE later research lead",
            'BIRT',
            false,
        ];
        yield 'empty PLAC at end of record is rejected' => [
            "\n0 @I1@ INDI\n1 BIRT\n2 PLAC",
            'BIRT',
            false,
        ];
        yield 'PLAC that belongs to the next event does not satisfy the earlier event' => [
            "\n0 @I1@ INDI\n1 BIRT\n2 DATE 1 JAN 1900\n1 DEAT\n2 PLAC Hamburg",
            'BIRT',
            false,
        ];
        yield 'PLAC under the second of two BIRT events satisfies the request' => [
            // Pathological but legal: webtrees stores the first BIRT only,
            // but the scanner should still find a PLAC inside the first
            // event's block.
            "\n0 @I1@ INDI\n1 BIRT\n2 PLAC London\n1 DEAT",
            'BIRT',
            true,
        ];
    }

    /**
     * Empty `2 PLAC` lines (with or without level-3 sub-lines) must not count
     * as "place recorded" — the data-quality metric depends on it.
     */
    #[Test]
    #[DataProvider('eventPlaceSamples')]
    public function hasEventPlaceMatchesOnlyNonEmptyPlaceLines(string $gedcom, string $tag, bool $expected): void
    {
        self::assertSame($expected, GedcomScanner::hasEventPlace($gedcom, $tag));
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: ?int}>
     */
    public static function eventYearSamples(): iterable
    {
        yield 'exact year wins' => [
            "\n0 @I1@ INDI\n1 BIRT\n2 DATE 1 JAN 1900",
            'BIRT',
            1900,
        ];
        yield 'ABT prefix is skipped, year still captured' => [
            "\n0 @I1@ INDI\n1 BIRT\n2 DATE ABT 1900",
            'BIRT',
            1900,
        ];
        yield 'BET ... AND ... returns the lower bound' => [
            "\n0 @I1@ INDI\n1 BIRT\n2 DATE BET 1900 AND 1910",
            'BIRT',
            1900,
        ];
        yield 'FROM ... TO ... returns the lower bound' => [
            "\n0 @I1@ INDI\n1 BIRT\n2 DATE FROM 1900 TO 1910",
            'BIRT',
            1900,
        ];
        yield 'no DATE sub-line returns null' => [
            "\n0 @I1@ INDI\n1 BIRT\n2 PLAC Berlin",
            'BIRT',
            null,
        ];
        yield 'no event returns null' => [
            "\n0 @I1@ INDI\n1 NAME John /Doe/",
            'BIRT',
            null,
        ];
        yield 'a DATE line with no digit run returns null' => [
            "\n0 @I1@ INDI\n1 BIRT\n2 DATE UNKNOWN",
            'BIRT',
            null,
        ];
        yield 'two-digit Julian B.C. year is negated' => [
            "\n0 @I1@ INDI\n1 BIRT\n2 DATE @#DJULIAN@ 1 JAN 50 B.C.",
            'BIRT',
            -50,
        ];
        yield 'three-digit B.C. year is negated' => [
            "\n0 @I1@ INDI\n1 BIRT\n2 DATE @#DJULIAN@ 1 JAN 150 B.C.",
            'BIRT',
            -150,
        ];
        yield 'month-less B.C. year is negated via the first digit run' => [
            "\n0 @I1@ INDI\n1 BIRT\n2 DATE ABT 90 B.C.",
            'BIRT',
            -90,
        ];
        yield 'BET ... B.C. range returns the negated lower bound' => [
            "\n0 @I1@ INDI\n1 BIRT\n2 DATE BET 90 B.C. AND 70 B.C.",
            'BIRT',
            -90,
        ];
        yield 'short CE year after the month is captured (no longer dropped)' => [
            "\n0 @I1@ INDI\n1 BIRT\n2 DATE 1 JAN 50",
            'BIRT',
            50,
        ];
        yield 'non-Gregorian calendar year is read as the last token, not the day' => [
            "\n0 @I1@ INDI\n1 BIRT\n2 DATE @#DHEBREW@ 1 TSH 5700",
            'BIRT',
            5700,
        ];
        yield 'dual date resolves to the new-style year core stores' => [
            "\n0 @I1@ INDI\n1 BIRT\n2 DATE 1 JAN 1900/01",
            'BIRT',
            1901,
        ];
        yield 'dual date across a century boundary carries the +1 (1699/00 → 1700)' => [
            "\n0 @I1@ INDI\n1 BIRT\n2 DATE 1 JAN 1699/00",
            'BIRT',
            1700,
        ];
        yield 'dotless BCE is NOT negated (core stores it positive)' => [
            "\n0 @I1@ INDI\n1 BIRT\n2 DATE 1 JAN 50 BCE",
            'BIRT',
            50,
        ];
        yield 'a dotless inline BC does not negate a CE year (core stores it positive)' => [
            "\n0 @I1@ INDI\n1 BIRT\n2 DATE 1 JAN 1850 BC",
            'BIRT',
            1850,
        ];
        yield 'an interpreted-date phrase with a digit does not hijack the year' => [
            "\n0 @I1@ INDI\n1 BIRT\n2 DATE INT 1850 (about 30 years old)",
            'BIRT',
            1850,
        ];
        yield 'an unterminated phrase (lost closing paren) still does not hijack the year' => [
            "\n0 @I1@ INDI\n1 BIRT\n2 DATE INT 1850 (per the 1700 census",
            'BIRT',
            1850,
        ];
        yield 'a sub-1000 slash date collapses to its primary year (no fractional suffix)' => [
            "\n0 @I1@ INDI\n1 BIRT\n2 DATE 1 JAN 500/01",
            'BIRT',
            500,
        ];
    }

    /**
     * The year is the last 1–4 digit run of the date's lower bound (so short
     * BCE/CE years and non-Gregorian calendars parse, range markers resolve to
     * the start year and a leading day is never mistaken for the year); only the
     * literal Julian `B.C.` token negates it, matching what core stores.
     */
    #[Test]
    #[DataProvider('eventYearSamples')]
    public function extractEventYearReadsTheYearAndNegatesBce(string $gedcom, string $tag, ?int $expected): void
    {
        self::assertSame($expected, GedcomScanner::extractEventYear($gedcom, $tag));
    }

    /**
     * Fixtures for extractEventPlace covering the rules the migration
     * aggregator depends on: trimmed value, empty / whitespace-only lines
     * reject, no event returns null.
     *
     * @return iterable<string, array{0: string, 1: string, 2: ?string}>
     */
    public static function extractEventPlaceSamples(): iterable
    {
        yield 'simple place is returned trimmed' => [
            "\n0 @I1@ INDI\n1 BIRT\n2 PLAC Hamburg, Germany",
            'BIRT',
            'Hamburg, Germany',
        ];
        yield 'trailing whitespace is stripped' => [
            "\n0 @I1@ INDI\n1 BIRT\n2 PLAC   Hamburg, Germany   ",
            'BIRT',
            'Hamburg, Germany',
        ];
        yield 'empty PLAC line is null' => [
            "\n0 @I1@ INDI\n1 BIRT\n2 PLAC\n3 NOTE pending",
            'BIRT',
            null,
        ];
        yield 'whitespace-only PLAC line is null' => [
            "\n0 @I1@ INDI\n1 BIRT\n2 PLAC    ",
            'BIRT',
            null,
        ];
        yield 'place from a different event is not matched' => [
            "\n0 @I1@ INDI\n1 BIRT\n2 DATE 1 JAN 1900\n1 DEAT\n2 PLAC Berlin",
            'BIRT',
            null,
        ];
        yield 'no event returns null' => [
            "\n0 @I1@ INDI\n1 NAME John /Doe/",
            'BIRT',
            null,
        ];
    }

    /**
     * extractEventPlace returns the first non-empty 2 PLAC sub-line of the
     * requested event, trimmed; empty / whitespace-only PLAC lines are treated
     * as no place.
     *
     * @param string  $gedcom   Raw GEDCOM record body
     * @param string  $tag      Level-1 event tag to inspect
     * @param ?string $expected Expected place string (null when no place)
     */
    #[Test]
    #[DataProvider('extractEventPlaceSamples')]
    public function extractEventPlaceReturnsTheFirstNonEmptyPlaceLine(string $gedcom, string $tag, ?string $expected): void
    {
        self::assertSame($expected, GedcomScanner::extractEventPlace($gedcom, $tag));
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: list<string>}>
     */
    public static function extractAllTagValuesSamples(): iterable
    {
        yield 'single OCCU returns one value' => [
            "0 @I1@ INDI\n1 NAME Anna /Test/\n1 OCCU Blacksmith\n1 SEX F",
            'OCCU',
            ['Blacksmith'],
        ];

        yield 'multiple OCCU lines return both values in encounter order' => [
            "0 @I1@ INDI\n1 OCCU Blacksmith\n1 OCCU Farrier\n1 SEX M",
            'OCCU',
            ['Blacksmith', 'Farrier'],
        ];

        yield 'missing tag returns empty list' => [
            "0 @I1@ INDI\n1 NAME Anna /Test/\n1 SEX F",
            'OCCU',
            [],
        ];

        yield 'tag value with trailing whitespace is trimmed' => [
            "0 @I1@ INDI\n1 OCCU    Farmer   \n1 SEX M",
            'OCCU',
            ['Farmer'],
        ];

        yield 'tag with only whitespace value is dropped' => [
            "0 @I1@ INDI\n1 OCCU    \n1 SEX M",
            'OCCU',
            [],
        ];

        yield 'RELI captured the same way as OCCU' => [
            "0 @I1@ INDI\n1 RELI Catholic\n1 SEX F",
            'RELI',
            ['Catholic'],
        ];
    }

    /**
     * extractAllTagValues captures every value of a `1 <tag>` line in the body,
     * preserving encounter order and trimming each. Used by Top-N aggregators
     * over individual facts (OCCU, RELI, NATI, …).
     *
     * @param string       $gedcom   Raw GEDCOM record body
     * @param string       $tag      Level-1 tag to capture
     * @param list<string> $expected Expected captured values in encounter order
     */
    #[Test]
    #[DataProvider('extractAllTagValuesSamples')]
    public function extractAllTagValuesCapturesEveryTagOccurrence(string $gedcom, string $tag, array $expected): void
    {
        self::assertSame($expected, GedcomScanner::extractAllTagValues($gedcom, $tag));
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: string, 3: ?string}>
     */
    public static function extractEventSubValueSamples(): iterable
    {
        yield 'DEAT/CAUS within the same block returns the value' => [
            "0 @I1@ INDI\n1 NAME Anna /Test/\n1 DEAT\n2 DATE 1850\n2 PLAC Berlin\n2 CAUS Cholera",
            'DEAT',
            'CAUS',
            'Cholera',
        ];

        yield 'missing event block returns null' => [
            "0 @I1@ INDI\n1 NAME Anna /Test/\n1 SEX F",
            'DEAT',
            'CAUS',
            null,
        ];

        yield 'event block without the sub-tag returns null' => [
            "0 @I1@ INDI\n1 DEAT\n2 DATE 1850\n2 PLAC Berlin",
            'DEAT',
            'CAUS',
            null,
        ];

        yield 'sub-tag in a different event block is not picked up' => [
            "0 @I1@ INDI\n1 BIRT\n2 CAUS premature\n1 DEAT\n2 DATE 1850",
            'DEAT',
            'CAUS',
            null,
        ];

        yield 'whitespace-only sub-value returns null' => [
            "0 @I1@ INDI\n1 DEAT\n2 CAUS     \n2 PLAC Berlin",
            'DEAT',
            'CAUS',
            null,
        ];

        yield 'sub-value is trimmed' => [
            "0 @I1@ INDI\n1 DEAT\n2 CAUS    Tuberculosis  \n2 PLAC Berlin",
            'DEAT',
            'CAUS',
            'Tuberculosis',
        ];
    }

    /**
     * extractEventSubValue scopes to the level-1 event block and pulls the
     * first matching `2 <subTag>` value. Block-confinement ensures a later
     * event's sub-tag cannot satisfy an earlier event's missing sub-tag.
     *
     * @param string  $gedcom   Raw GEDCOM record body
     * @param string  $eventTag Level-1 event tag whose block to scan
     * @param string  $subTag   Level-2 sub-tag whose value to extract
     * @param ?string $expected Expected sub-value (null when absent)
     */
    #[Test]
    #[DataProvider('extractEventSubValueSamples')]
    public function extractEventSubValueScopesToTheEventBlock(string $gedcom, string $eventTag, string $subTag, ?string $expected): void
    {
        self::assertSame($expected, GedcomScanner::extractEventSubValue($gedcom, $eventTag, $subTag));
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: list<string>}>
     */
    public static function extractAllSubTagValuesSamples(): iterable
    {
        yield 'single 2 RELI under BAPM is captured' => [
            "0 @I1@ INDI\n1 BAPM\n2 DATE 10 APR 1810\n2 RELI Lutheran",
            'RELI',
            ['Lutheran'],
        ];

        yield 'multiple 2 RELI lines under different events are all captured' => [
            "0 @I1@ INDI\n1 BAPM\n2 RELI Catholic\n1 CONF\n2 RELI Catholic",
            'RELI',
            ['Catholic', 'Catholic'],
        ];

        yield 'no 2 RELI line returns empty list' => [
            "0 @I1@ INDI\n1 BAPM\n2 DATE 10 APR 1810\n2 PLAC Hamburg",
            'RELI',
            [],
        ];

        yield 'whitespace-only 2 RELI value is dropped' => [
            "0 @I1@ INDI\n1 BAPM\n2 RELI    \n2 PLAC Hamburg",
            'RELI',
            [],
        ];

        yield 'trimmed value is returned' => [
            "0 @I1@ INDI\n1 BAPM\n2 RELI    Methodist   \n2 PLAC Hamburg",
            'RELI',
            ['Methodist'],
        ];

        yield 'level-1 same-tag is NOT captured by sub-tag scan' => [
            "0 @I1@ INDI\n1 RELI Lutheran\n1 BAPM\n2 PLAC Hamburg",
            'RELI',
            [],
        ];
    }

    /**
     * extractAllSubTagValues captures every level-2 `<subTag>` value anywhere
     * in the record. The cross-cutting form complements {@see
     * extractEventSubValue()} (which is scoped to one event block) and feeds
     * aggregators that don't care which event the sub-tag attached to.
     *
     * @param string       $gedcom   Raw GEDCOM record body
     * @param string       $subTag   Level-2 tag to capture
     * @param list<string> $expected Expected captured values in encounter order
     */
    #[Test]
    #[DataProvider('extractAllSubTagValuesSamples')]
    public function extractAllSubTagValuesCapturesEverySubTagOccurrence(string $gedcom, string $subTag, array $expected): void
    {
        self::assertSame($expected, GedcomScanner::extractAllSubTagValues($gedcom, $subTag));
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2: array{0: float, 1: float}|null}>
     */
    public static function eventCoordinateSamples(): iterable
    {
        yield 'BIRT MAP with northern/eastern hemisphere' => [
            "\n0 @I1@ INDI\n1 BIRT\n2 PLAC Berlin\n3 MAP\n4 LATI N52.52\n4 LONG E13.405",
            'BIRT',
            [52.52, 13.405],
        ];

        yield 'southern/western hemisphere is negated' => [
            "\n0 @I1@ INDI\n1 BIRT\n2 PLAC Rio\n3 MAP\n4 LATI S22.9\n4 LONG W43.2",
            'BIRT',
            [-22.9, -43.2],
        ];

        // The hemisphere pattern is case-insensitive, so a lowercase letter is an
        // accepted input shape and the upper-casing fold is the only thing that
        // maps it onto the negative-hemisphere letter. Without this row the fold
        // is an identity in every sample, and dropping it would silently flip
        // these coordinates to positive.
        yield 'lowercase hemisphere letters are folded before the sign test' => [
            "\n0 @I1@ INDI\n1 BIRT\n2 PLAC Rio\n3 MAP\n4 LATI s22.9\n4 LONG w43.2",
            'BIRT',
            [-22.9, -43.2],
        ];

        yield 'DEAT block resolves independently of BIRT' => [
            "\n0 @I1@ INDI\n1 BIRT\n2 PLAC Berlin\n3 MAP\n4 LATI N52.52\n4 LONG E13.405\n1 DEAT\n2 PLAC London\n3 MAP\n4 LATI N51.5\n4 LONG W0.12",
            'DEAT',
            [51.5, -0.12],
        ];

        yield 'PLAC without MAP yields null' => [
            "\n0 @I1@ INDI\n1 BIRT\n2 PLAC Berlin",
            'BIRT',
            null,
        ];

        yield 'latitude without longitude yields null' => [
            "\n0 @I1@ INDI\n1 BIRT\n2 PLAC Berlin\n3 MAP\n4 LATI N52.52",
            'BIRT',
            null,
        ];

        yield 'malformed coordinate yields null' => [
            "\n0 @I1@ INDI\n1 BIRT\n2 PLAC Berlin\n3 MAP\n4 LATI fifty\n4 LONG E13.405",
            'BIRT',
            null,
        ];

        yield 'missing event yields null' => [
            "\n0 @I1@ INDI\n1 BIRT\n2 PLAC Berlin\n3 MAP\n4 LATI N52.52\n4 LONG E13.405",
            'DEAT',
            null,
        ];
    }

    /**
     * @param array{0: float, 1: float}|null $expected
     */
    #[Test]
    #[DataProvider('eventCoordinateSamples')]
    public function extractEventCoordinatesReadsTheMapSubTag(string $gedcom, string $tag, ?array $expected): void
    {
        self::assertSame($expected, GedcomScanner::extractEventCoordinates($gedcom, $tag));
    }

    /**
     * Record bodies with a tag to look for and whether the tag counts as present
     * as a complete level-1 tag.
     *
     * @return iterable<string, array{0: string, 1: string, 2: bool}>
     */
    public static function tagAnchoredSamples(): iterable
    {
        yield 'tag followed by a value' => ["\n0 @I1@ INDI\n1 BIRT Y\n2 DATE 1 JAN 1900", 'BIRT', true];
        yield 'tag followed by a line break' => ["\n0 @I1@ INDI\n1 BIRT\n2 DATE 1 JAN 1900", 'BIRT', true];
        yield 'tag ending the record' => ["\n0 @I1@ INDI\n1 NAME John /Doe/\n1 BIRT", 'BIRT', true];
        yield 'longer tag with the same start' => ["\n0 @F1@ FAM\n1 DIVF\n2 DATE 1 JAN 1900", 'DIV', false];
        yield 'tag at level two' => ["\n0 @I1@ INDI\n1 EVEN\n2 BIRT", 'BIRT', false];
        yield 'tag mentioned inside a value' => ["\n0 @I1@ INDI\n1 NOTE the BIRT was late", 'BIRT', false];
        yield 'tag absent' => ["\n0 @I1@ INDI\n1 NAME John /Doe/", 'BIRT', false];
    }

    /**
     * hasTagAnchored finds a level-1 tag as a complete tag, so a tag that
     * merely starts like the one asked for, a deeper level and a mention inside
     * a value do not count.
     *
     * @param string $gedcom   Raw GEDCOM record body
     * @param string $tag      Level-1 tag to test for
     * @param bool   $expected Whether the tag counts as present
     */
    #[Test]
    #[DataProvider('tagAnchoredSamples')]
    public function hasTagAnchoredMatchesOnlyAWholeLevelOneTag(string $gedcom, string $tag, bool $expected): void
    {
        self::assertSame($expected, GedcomScanner::hasTagAnchored($gedcom, $tag));
    }

    /**
     * The LIKE patterns of a tag cover the three anchorings: a value, a line
     * break and the end of the record. The callers join them with OR, so their
     * order carries no meaning and the comparison ignores it.
     */
    #[Test]
    public function anchoredLikePatternsListTheThreeAnchorings(): void
    {
        $patterns = GedcomScanner::anchoredLikePatterns('BIRT');
        sort($patterns);

        $expected = ["%\n1 BIRT %", "%\n1 BIRT\n%", "%\n1 BIRT"];
        sort($expected);

        self::assertSame($expected, $patterns);
    }

    /**
     * The LIKE patterns of a sub-tag cover the same three anchorings as those
     * of a first-level tag, on the second level. The comparison ignores the
     * order for the same reason.
     */
    #[Test]
    public function anchoredSubTagLikePatternsListTheThreeAnchorings(): void
    {
        $patterns = GedcomScanner::anchoredSubTagLikePatterns('RELI');
        sort($patterns);

        $expected = ["%\n2 RELI %", "%\n2 RELI\n%", "%\n2 RELI"];
        sort($expected);

        self::assertSame($expected, $patterns);
    }

    /**
     * A record matches one of the LIKE patterns when hasTagAnchored finds the
     * tag, so the SQL filter and the PHP scan agree on the samples.
     *
     * @param string $gedcom   Raw GEDCOM record body
     * @param string $tag      Level-1 tag to test for
     * @param bool   $expected Whether the tag counts as present
     */
    #[Test]
    #[DataProvider('tagAnchoredSamples')]
    public function anchoredLikePatternsAgreeWithHasTagAnchored(string $gedcom, string $tag, bool $expected): void
    {
        $matchesAPattern = false;

        foreach (GedcomScanner::anchoredLikePatterns($tag) as $pattern) {
            $regex = '/^' . str_replace('%', '.*', preg_quote($pattern, '/')) . '$/s';

            if (preg_match($regex, $gedcom) === 1) {
                $matchesAPattern = true;
            }
        }

        self::assertSame($expected, $matchesAPattern);
    }

    /**
     * Record bodies with an event tag and the places that the event occurrences
     * carry, in record order.
     *
     * @return iterable<string, array{0: string, 1: string, 2: list<string>}>
     */
    public static function allEventPlacesSamples(): iterable
    {
        yield 'one place per occurrence' => [
            "\n0 @I1@ INDI\n1 RESI\n2 PLAC Berlin\n1 RESI\n2 PLAC Hamburg",
            'RESI',
            ['Berlin', 'Hamburg'],
        ];
        yield 'values are trimmed' => [
            "\n0 @I1@ INDI\n1 RESI\n2 PLAC   Berlin   ",
            'RESI',
            ['Berlin'],
        ];
        yield 'an occurrence without a place adds no place' => [
            "\n0 @I1@ INDI\n1 RESI\n2 DATE 1 JAN 1900\n1 RESI\n2 PLAC Hamburg",
            'RESI',
            ['Hamburg'],
        ];
        yield 'an empty place adds no place' => [
            "\n0 @I1@ INDI\n1 RESI\n2 PLAC\n3 NOTE pending\n1 RESI\n2 PLAC    ",
            'RESI',
            [],
        ];
        yield 'a place of another event is not collected' => [
            "\n0 @I1@ INDI\n1 BIRT\n2 PLAC Berlin\n1 RESI\n2 PLAC Hamburg",
            'RESI',
            ['Hamburg'],
        ];
        yield 'deeper levels before the place do not end the block' => [
            "\n0 @I1@ INDI\n1 RESI\n2 DATE 1 JAN 1900\n3 TIME 10:00\n2 PLAC Berlin\n3 MAP\n4 LATI N52.5",
            'RESI',
            ['Berlin'],
        ];
        yield 'event absent' => [
            "\n0 @I1@ INDI\n1 NAME John /Doe/",
            'RESI',
            [],
        ];
        yield 'an event value on the tag line keeps the place of the block' => [
            "\n0 @I1@ INDI\n1 RESI Y\n2 PLAC Berlin\n1 RESI Home\n2 PLAC Hamburg",
            'RESI',
            ['Berlin', 'Hamburg'],
        ];
        yield 'a longer tag that starts with the tag is not the event' => [
            "\n0 @I1@ INDI\n1 RESIDENT\n2 PLAC Berlin\n1 RESI\n2 PLAC Hamburg",
            'RESI',
            ['Hamburg'],
        ];
    }

    /**
     * extractAllEventPlaces collects the trimmed, non-empty place of each
     * occurrence of one level-1 event and no place of another event.
     *
     * @param string       $gedcom   Raw GEDCOM record body
     * @param string       $tag      Level-1 event tag whose places to collect
     * @param list<string> $expected Expected places in record order
     */
    #[Test]
    #[DataProvider('allEventPlacesSamples')]
    public function extractAllEventPlacesCollectsEveryNonEmptyPlaceOfTheEvent(string $gedcom, string $tag, array $expected): void
    {
        self::assertSame($expected, GedcomScanner::extractAllEventPlaces($gedcom, $tag));
    }
}
