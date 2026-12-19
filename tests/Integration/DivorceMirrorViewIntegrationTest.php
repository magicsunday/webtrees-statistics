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
 * The divorce mirror's widget payload names the GEDCOM spouse roles.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final class DivorceMirrorViewIntegrationTest extends AbstractIntegrationTestCase
{
    #[Test]
    public function divorceMirrorNamesSpouseRolesInItsAxesAndTooltips(): void
    {
        $html = html_entity_decode($this->renderStatisticTab($this->importFixtureTree('divorce.ged'), 'family'));

        self::assertMatchesRegularExpression(
            '#Divorces by age band(?:(?!</section>).)*?data-widget="mirror-histogram"(?:(?!</section>).)*?'
            . 'data-options="\{"topLabel":"Husbands","bottomLabel":"Wives"\}"#su',
            $html,
        );
        self::assertMatchesRegularExpression(
            '#Divorces by age band(?:(?!</section>).)*?"tooltipBody":"2 husbands"'
            . '(?:(?!</section>).)*?"tooltipBody":"2 wives"#su',
            $html,
        );
    }
}
