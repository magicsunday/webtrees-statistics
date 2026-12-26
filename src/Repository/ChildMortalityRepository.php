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
use MagicSunday\Webtrees\Statistic\Support\Database\LivingIds;
use MagicSunday\Webtrees\Statistic\Support\Database\LivingIndividuals;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\RowCast;
use MagicSunday\Webtrees\Statistic\Support\Locale\CenturyName;

use function ksort;
use function round;

/**
 * Child-mortality metrics for the LifeSpan tab. Decides for every individual
 * with a full birth date whether the fifth birthday was reached, computes the
 * WHO/UN under-5-mortality rate per cohort, and produces both a tree-wide
 * summary and a per-birth-century breakdown.
 *
 * The rate is no true mortality rate and no bound for it. Genealogical sources
 * systematically under-record children who died young and left no descendants,
 * which can make it too low. A deceased person who reached the fifth birthday is
 * left out when the record does not name the day of the death, which can make it
 * too high. The per-century trend therefore reflects documentation density at
 * least as much as real mortality. It can stay flat or even rise into
 * better-documented centuries where historical mortality actually fell. Do not
 * encode an expected historical range here, the user-facing copy frames this
 * caveat explicitly.
 *
 * A death is asked for only where it decides the outcome. A person who is living
 * by the shared definition of {@see LivingIndividuals} and has passed the fifth
 * birthday counts as a survivor, otherwise a century whose people are mostly
 * alive would consist of its early deaths alone. A living child under five is
 * left out, because the outcome is still open. Everybody else needs both dates,
 * because the day of the death decides the outcome. Only the early deaths
 * therefore count among the births of the last five years, which can make the
 * tree-wide rate and the one of the running century too high.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final class ChildMortalityRepository
{
    /**
     * WHO/UN standard "under-5 mortality" threshold expressed in julian days.
     * The day stands for the fifth birthday (5 × 365.25, rounded down). The real
     * birthday can lie a day earlier or later, depending on the leap days in
     * between. A death before that day counts as under-5 mortality, and a living
     * person counts as a survivor from it on. Comparable across historical periods
     * because the cut-off is age-based rather than date-based.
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
     * @param Tree      $tree      The tree the statistics are computed for
     * @param LivingIds $livingIds The living individuals of the tree, read once per request
     */
    public function __construct(
        private readonly Tree $tree,
        private readonly LivingIds $livingIds,
    ) {
    }

    /**
     * Tree-wide child-mortality summary: count of individuals whose survival to
     * age 5 is known, count of those who died before it, and the resulting
     * percentage. Returns `null` if the tree has no such individual.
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
     * Build the summary of a count of individuals with a known outcome and a
     * count of those that died before the fifth birthday. Returns null when
     * nobody was counted so the view can render a "no data" placeholder rather
     * than a misleading "0 %".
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
     * Count the individuals whose survival to the fifth birthday is known,
     * overall and per birth century. A birth needs a day. A death with a day
     * decides the outcome, a death before the birth is a recording error and is
     * left out. Without such a death only a living person counts, as a survivor
     * from the fifth birthday on. The tree-wide count includes a person whose
     * birth year converts to 0, the per-century count skips it because it belongs
     * to no century.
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

        // A person can have several rows here. A day-precise range of the death
        // is stored as two, and so is a birth given in two calendars. Group by
        // the individual, so that everybody counts once.
        $rows = BirthDeathPairsQuery::for($this->tree, true, false)
            ->groupBy('individuals.i_id')
            ->select([
                'individuals.i_id AS xref',
                DateAggregate::preferGregorianCalendar('birth', 'birth_type'),
                DateAggregate::min('birth', 'd_julianday1', 'birth_jd'),
                DateAggregate::preferGregorian('birth', 'd_year', 'birth_year'),
                DateAggregate::min('death', 'd_julianday1', 'death_jd'),
            ])
            ->cursor();

        $todayJulianDay = LivingIndividuals::todayJulianDay();
        $total          = 0;
        $died           = 0;
        $centuries      = [];

        foreach ($rows as $row) {
            $birthJd = RowCast::int($row, 'birth_jd');
            $deathJd = RowCast::int($row, 'death_jd');
            $hasDied = $deathJd > 0;

            if (!$hasDied && !$this->livingIds->contains(RowCast::string($row, 'xref'))) {
                continue;
            }

            $days        = ($hasDied ? $deathJd : $todayJulianDay) - $birthJd;
            $isUnderFive = $days < self::UNDER_FIVE_THRESHOLD_DAYS;

            // A death before the birth is a recording error, a birth after today a
            // typing error. The outcome of a living child under five is open.
            if (
                ($days < 0)
                || ($isUnderFive && !$hasDied)
            ) {
                continue;
            }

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
