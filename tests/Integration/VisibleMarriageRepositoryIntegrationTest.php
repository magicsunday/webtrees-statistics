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
use MagicSunday\Webtrees\Statistic\Enum\MarriageEndReason;
use MagicSunday\Webtrees\Statistic\Model\Marriage\EndedMarriage;
use MagicSunday\Webtrees\Statistic\Repository\VisibleMarriageRepository;
use PHPUnit\Framework\Attributes\Test;

use function array_map;

/**
 * Integration test of the per-request read of the marriages the viewer may see.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final class VisibleMarriageRepositoryIntegrationTest extends AbstractIntegrationTestCase
{
    /**
     * The husband of F1 dies on the day of the divorce, so the divorce ends the
     * marriage. The husband of F2 dies a day before it, so his death does.
     */
    #[Test]
    public function theDivorceWinsATieWithADeathOnTheSameDay(): void
    {
        $gedcom = "0 HEAD\n1 CHAR UTF-8\n";

        foreach ([1 => '2 JAN 1930', 2 => '1 JAN 1930'] as $number => $death) {
            $gedcom .= "0 @I{$number}@ INDI\n1 NAME Paul /Test/\n1 DEAT\n2 DATE {$death}\n1 FAMS @F{$number}@\n"
                . "0 @F{$number}@ FAM\n1 HUSB @I{$number}@\n1 MARR\n2 DATE 1 JAN 1900\n1 DIV\n2 DATE 2 JAN 1930\n";
        }

        $marriages = new VisibleMarriageRepository($this->importGedcomTree('marriage-tie', $gedcom . "0 TRLR\n"));

        self::assertEqualsCanonicalizing(
            [['F1', MarriageEndReason::Divorce], ['F2', MarriageEndReason::Death]],
            array_map(static fn (EndedMarriage $marriage): array => [$marriage->xref, $marriage->endReason], $marriages->ended()),
        );
    }

    /**
     * The marriages are read once. The same instance answers every later request
     * without a query, also for a tree without any marriage.
     */
    #[Test]
    public function theMarriagesAreReadOnce(): void
    {
        foreach (['divorce.ged' => 4, 'empty-tree.ged' => 0] as $fixture => $expected) {
            $marriages = new VisibleMarriageRepository($this->importFixtureTree($fixture));
            $first     = $marriages->all();

            DB::connection()->flushQueryLog();
            DB::connection()->enableQueryLog();

            $second = $marriages->all();
            $marriages->ended();

            $queries = DB::connection()->getQueryLog();
            DB::connection()->disableQueryLog();

            self::assertCount($expected, $first, $fixture);
            self::assertSame($first, $second, $fixture);
            self::assertSame([], $queries, $fixture);
        }
    }
}
