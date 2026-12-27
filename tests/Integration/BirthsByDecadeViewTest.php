<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Test\Integration;

use PHPUnit\Framework\Attributes\Test;

use function html_entity_decode;

/**
 * Pins the tooltip labels of the births by decade on the life span tab.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final class BirthsByDecadeViewTest extends AbstractIntegrationTestCase
{
    /**
     * The last group can stand for fewer decades than the others. It names only
     * those up to the last decade with a birth.
     */
    #[Test]
    public function theLastGroupNamesNoYearAfterTheLastDecade(): void
    {
        $tree = $this->importGedcomTree(
            'births-last-group',
            "0 HEAD\n1 CHAR UTF-8\n"
                . "0 @I1@ INDI\n1 BIRT\n2 DATE 1000\n"
                . "0 @I2@ INDI\n1 BIRT\n2 DATE 1900\n"
                . "0 TRLR\n",
        );

        $tab = html_entity_decode($this->renderStatisticTab($tree, 'life-span'));

        self::assertStringContainsString('"Period: 1000\u20131019"', $tab);
        self::assertStringContainsString('"Period: 1900\u20131909"', $tab);
    }
}
