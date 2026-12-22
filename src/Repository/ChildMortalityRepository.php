<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Repository;

use Fisharebest\Webtrees\Tree;
use MagicSunday\Webtrees\Statistic\Model\Metric\ChildMortalitySummary;
use MagicSunday\Webtrees\Statistic\Support\Calc\GregorianDate;
use MagicSunday\Webtrees\Statistic\Support\Database\BirthDeathPairsQuery;
use MagicSunday\Webtrees\Statistic\Support\Database\DateAggregate;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\RowCast;
use MagicSunday\Webtrees\Statistic\Support\Locale\CenturyName;

use function ksort;
use function round;

/**
 * Child-mortality metrics for the LifeSpan tab — pairs every individual's BIRT
 * and DEAT julian-day, computes the WHO/UN under-5-mortality rate per cohort,
 * and produces both a tree-wide summary and a per-birth-century breakdown.
 *
 * The rate is a LOWER BOUND, not a true mortality rate: genealogical sources
 * systematically under-record children who died young and left no descendants,
 * so the per-century trend reflects documentation density at least as much as
 * real mortality — it can stay flat or even rise into better-documented
 * centuries where historical mortality actually fell. Do not encode an expected
 * historical range here; the user-facing copy frames this caveat explicitly.
 *
 * Individuals with only BIRT or only DEAT are silently excluded — we can't
 * determine survival without both anchors, and including BIRT-only individuals
 * would skew the rate toward zero (default "no death recorded" gets misread as
 * "survived").
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final class ChildMortalityRepository
{
    /**
     * WHO/UN standard "under-5 mortality" threshold expressed in julian days.
     * Five calendar years span 1826 days (5 × 365.25, rounded down), so a death
     * strictly before day 1826 falls before the fifth birthday. A flat 5 × 365 =
     * 1825 would wrongly exclude a child who died on the last day of their fifth
     * year. Comparable across historical periods because the cut-off is age-based
     * rather than date-based.
     */
    private const int UNDER_FIVE_THRESHOLD_DAYS = 1826;

    /**
     * Below this cohort size a single dead child swings the displayed mortality
     * rate by more than 10 percentage points — we drop the bucket entirely
     * rather than show a noisy spike.
     */
    private const int MIN_COHORT_SIZE = 5;

    /**
     * The counters of the whole tree and of each birth century, kept as plain
     * integers so that neither a list of pairs nor the rows of the query stay in
     * memory. Computed on first use and shared by the summary and the
     * per-century breakdown.
     *
     * @var array{total: int, died: int, centuries: array<int, array{total: int, died: int}>}|null
     */
    private ?array $tally = null;

    /**
     * @param Tree $tree The tree the statistics are computed for
     */
    public function __construct(
        private readonly Tree $tree,
    ) {
    }

    /**
     * Tree-wide child-mortality summary: count of individuals with both BIRT +
     * DEAT dates, count of those who died before age 5, and the resulting
     * percentage. Returns `null` if no such pair exists in the tree.
     */
    public function summary(): ?ChildMortalitySummary
    {
        $tally = $this->tally();

        return $this->summaryOf($tally['total'], $tally['died']);
    }

    /**
     * Per-birth-century child-mortality breakdown, ordered ascending. Returns
     * the raw counts and the mortality rate per century and leaves the I18N
     * formatting to the consumer.
     *
     * Centuries with fewer than {@see self::MIN_COHORT_SIZE} children are
     * dropped to keep the line from spiking on a single unlucky family; below
     * that sample size the percentage is statistically meaningless and visually
     * misleading.
     *
     * @return list<array{century: int, total: int, died: int, rate: float}>
     */
    public function byBirthCentury(): array
    {
        $perCentury = $this->tally()['centuries'];

        ksort($perCentury);

        $out = [];

        foreach ($perCentury as $century => $counts) {
            if ($counts['total'] < self::MIN_COHORT_SIZE) {
                continue;
            }

            $summary = $this->summaryOf($counts['total'], $counts['died']);

            if (!$summary instanceof ChildMortalitySummary) {
                continue;
            }

            $out[] = [
                'century' => $century,
                'total'   => $summary->total,
                'died'    => $summary->died,
                'rate'    => $summary->rate,
            ];
        }

        return $out;
    }

    /**
     * Build the summary of a count of valid pairs and a count of those that
     * died before the fifth birthday. Returns null when no valid pair exists so
     * the view can render a "no data" placeholder rather than a misleading
     * "0 %".
     */
    private function summaryOf(int $total, int $died): ?ChildMortalitySummary
    {
        if ($total === 0) {
            return null;
        }

        return new ChildMortalitySummary(
            total: $total,
            died: $died,
            rate: round(($died / $total) * 100, 1),
        );
    }

    /**
     * Count the valid BIRT + DEAT pairs of the tree in one pass, overall and per
     * birth century. A pair whose death julian-day precedes the birth (recording
     * error) or that lacks either julian-day is left out so it cannot inflate
     * the rate. The tree-wide count includes a pair whose birth year converts to
     * 0, the per-century count skips it because it belongs to no century.
     *
     * Every calendar participates: the julian days are calendar-neutral so the
     * under-five span is correct whatever calendar each date was written in, and
     * the birth year is converted to its Gregorian value via {@see GregorianDate}
     * so a non-Gregorian birth lands in the cohort century it actually belongs
     * to. A `GROUP BY` on the individual collapses the two-row encoding of a
     * day-precise range so the cohort counts each child once.
     *
     * @return array{total: int, died: int, centuries: array<int, array{total: int, died: int}>}
     */
    private function tally(): array
    {
        if ($this->tally !== null) {
            return $this->tally;
        }

        // A day-precise `BET`/`FROM` range survives the full-date filter — both
        // stored rows carry a non-zero day — so the self-join would pair the
        // one child against both birth (and both death) rows. Group by the
        // individual and collapse each anchor onto its lower-bound julian day
        // so every child contributes a single BIRT/DEAT pair.
        $rows = BirthDeathPairsQuery::for($this->tree, true)
            ->groupBy('individuals.i_id')
            ->select([
                DateAggregate::preferGregorianCalendar('birth', 'birth_type'),
                DateAggregate::min('birth', 'd_julianday1', 'birth_jd'),
                DateAggregate::preferGregorian('birth', 'd_year', 'birth_year'),
                DateAggregate::min('death', 'd_julianday1', 'death_jd'),
            ])
            ->cursor();

        $total     = 0;
        $died      = 0;
        $centuries = [];

        foreach ($rows as $row) {
            $birthJd = RowCast::int($row, 'birth_jd');
            $deathJd = RowCast::int($row, 'death_jd');

            if (($birthJd <= 0) || ($deathJd <= 0) || ($deathJd < $birthJd)) {
                continue;
            }

            $isUnderFive = ($deathJd - $birthJd) < self::UNDER_FIVE_THRESHOLD_DAYS;

            ++$total;

            if ($isUnderFive) {
                ++$died;
            }

            $birthYear = GregorianDate::year(
                RowCast::string($row, 'birth_type'),
                RowCast::int($row, 'birth_year'),
                $birthJd,
            );

            if ($birthYear === 0) {
                continue;
            }

            $century = CenturyName::fromYear($birthYear);

            $centuries[$century]['total'] = ($centuries[$century]['total'] ?? 0) + 1;
            $centuries[$century]['died']  = ($centuries[$century]['died'] ?? 0) + ($isUnderFive ? 1 : 0);
        }

        return $this->tally = [
            'total'     => $total,
            'died'      => $died,
            'centuries' => $centuries,
        ];
    }
}
