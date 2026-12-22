<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Aggregator;

use Closure;
use MagicSunday\Webtrees\Statistic\Model\LineChart\LineChartSeries;
use MagicSunday\Webtrees\Statistic\Payload\LineChartPayload;
use MagicSunday\Webtrees\Statistic\Support\Calc\CenturySpan;
use MagicSunday\Webtrees\Statistic\Support\Locale\CenturyName;

/**
 * Projects two independently qualified cohorts onto one continuous century axis.
 * Repositories decide which centuries qualify and what constitutes a missing
 * observation. The projection keeps missing values and measured zero distinct.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final readonly class CohortLineChartBuilder
{
    /**
     * Prevent instantiation, static-only utility.
     */
    private function __construct()
    {
    }

    /**
     * One point per sex for every century between the first and the last
     * qualifying one.
     *
     * @param list<int>                               $qualifying  Centuries in which either cohort reaches its floor
     * @param string                                  $maleName    Legend name of the male cohort
     * @param string                                  $femaleName  Legend name of the female cohort
     * @param Closure(int): array{float|null, string} $malePoint   Male-cohort value and tooltip for each displayed century
     * @param Closure(int): array{float|null, string} $femalePoint Female-cohort value and tooltip for each displayed century
     */
    public static function byCentury(
        array $qualifying,
        string $maleName,
        string $femaleName,
        Closure $malePoint,
        Closure $femalePoint,
    ): LineChartPayload {
        $categories     = [];
        $tooltipLabels  = [];
        $maleValues     = [];
        $maleTooltips   = [];
        $femaleValues   = [];
        $femaleTooltips = [];

        foreach (CenturySpan::covering($qualifying) as $century) {
            $categories[]    = CenturyName::compactLabel($century);
            $tooltipLabels[] = CenturyName::longLabel($century);

            [$maleValues[], $maleTooltips[]]     = $malePoint($century);
            [$femaleValues[], $femaleTooltips[]] = $femalePoint($century);
        }

        return new LineChartPayload(
            categories: $categories,
            series: [
                new LineChartSeries($maleName, $maleValues, $maleTooltips, $tooltipLabels, 'male'),
                new LineChartSeries($femaleName, $femaleValues, $femaleTooltips, $tooltipLabels, 'female'),
            ],
        );
    }
}
