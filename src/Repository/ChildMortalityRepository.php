<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Repository;

use DomainException;
use Fisharebest\Webtrees\Date;
use Fisharebest\Webtrees\Tree;
use MagicSunday\Webtrees\Statistic\Model\Metric\ChildMortalitySummary;
use MagicSunday\Webtrees\Statistic\Support\Calc\GregorianDate;
use MagicSunday\Webtrees\Statistic\Support\Database\BirthDeathPairsQuery;
use MagicSunday\Webtrees\Statistic\Support\Database\DateAggregate;
use MagicSunday\Webtrees\Statistic\Support\Database\LivingIds;
use MagicSunday\Webtrees\Statistic\Support\Database\LivingIndividuals;
use MagicSunday\Webtrees\Statistic\Support\Database\TreeScope;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\GedcomScanner;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\RowCast;
use MagicSunday\Webtrees\Statistic\Support\Locale\CenturyName;

use function array_column;
use function array_map;
use function ksort;
use function max;
use function min;
use function round;

use const PHP_INT_MAX;

/**
 * Child-mortality metrics for the LifeSpan tab. Decides for every individual
 * with a full birth date whether the fifth birthday was reached, computes the
 * WHO/UN under-5-mortality rate per cohort, and produces both a tree-wide
 * summary and a per-birth-century breakdown.
 *
 * The rate is no true mortality rate and no bound for it. Genealogical sources
 * systematically under-record children who died young and left no descendants,
 * which can make it too low. A deceased person is left out when the record does
 * not tell on which side of the fifth birthday the death lies. Whoever of them
 * reached that birthday is missing as a survivor, which can make it too high.
 * The per-century trend therefore reflects documentation density at least as
 * much as real mortality. It can stay flat or even rise into better-documented
 * centuries where historical mortality actually fell. Do not encode an expected
 * historical range here, the user-facing copy frames this caveat explicitly.
 *
 * A death is asked for only where it decides the outcome. A person who is living
 * by the shared definition of {@see LivingIndividuals} and has passed the fifth
 * birthday counts as a survivor, otherwise a century whose people are mostly
 * alive would consist of its early deaths alone. Everybody else needs a date of
 * the death whose days all lie on the same side of the fifth birthday, so a year
 * is enough when it is clearly earlier or later. A death before or after a date
 * is open on one side, see {@see openDeaths()}, while a qualifier such as about
 * is not taken into account. Nobody born in the last five years counts, alive or
 * not, because none of them can have reached the fifth birthday and only the
 * early deaths would remain. A death before the birth is a recording error, and
 * the person is left out.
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
     * between. A death before that day counts as under-5 mortality, and a person
     * counts only once that day has come. Comparable across historical periods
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
     * The qualifiers of a date that leave one side open. The date index of
     * webtrees does not store them.
     */
    private const array OPEN_QUALIFIERS = ['BEF', 'AFT', 'FROM', 'TO'];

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
     * Tree-wide child-mortality summary: how many individuals count by the rule
     * of the class description, how many of them died before age 5, and the
     * resulting percentage. Returns `null` when nobody counts.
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
     * dropped to keep the line from spiking on a single unlucky family. Below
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
     * Build the summary of a count of individuals and a count of those that
     * died before the fifth birthday. Returns null when nobody was counted so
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
     * Count the individuals by the rule of the class description, overall and
     * per birth century. The tree-wide count includes a person whose birth year
     * converts to 0, the per-century count skips it because it belongs to no
     * century.
     *
     * Every calendar participates. The julian days are calendar-neutral so the
     * under-five span is correct whatever calendar each date was written in, and
     * the birth year is converted to its Gregorian value via {@see GregorianDate}
     * so a non-Gregorian birth lands in the cohort century it actually belongs
     * to.
     *
     * @return array{total: int, died: int, centuries: array<int, array{total: int, died: int}>}
     */
    private function tally(): array
    {
        if ($this->tally !== null) {
            return $this->tally;
        }

        // A person can have several rows here. A range of the death is stored as
        // two, and so is a birth given in two calendars. Group by the individual,
        // so that everybody counts once.
        $rows = BirthDeathPairsQuery::for($this->tree, requireFullBirthDate: true, requireDeath: false)
            ->groupBy('individuals.i_id')
            ->select([
                'individuals.i_id AS xref',
                DateAggregate::preferGregorianCalendar('birth', 'birth_type'),
                DateAggregate::min('birth', 'd_julianday1', 'birth_jd'),
                DateAggregate::preferGregorian('birth', 'd_year', 'birth_year'),
                DateAggregate::min('death', 'd_julianday1', 'death_jd_first'),
                DateAggregate::max('death', 'd_julianday2', 'death_jd_last'),
            ])
            ->cursor();

        $openDeaths     = $this->openDeaths();
        $todayJulianDay = LivingIndividuals::todayJulianDay();
        $total          = 0;
        $died           = 0;
        $centuries      = [];

        foreach ($rows as $row) {
            $birthJd       = RowCast::int($row, 'birth_jd');
            $fifthBirthday = $birthJd + self::UNDER_FIVE_THRESHOLD_DAYS;

            // This also leaves out a birth after today, a typing error.
            if ($fifthBirthday > $todayJulianDay) {
                continue;
            }

            $xref = RowCast::string($row, 'xref');

            [$firstDeathJd, $lastDeathJd] = $openDeaths[$xref] ?? [
                RowCast::int($row, 'death_jd_first'),
                RowCast::int($row, 'death_jd_last'),
            ];

            if ($lastDeathJd > 0) {
                $hasSurvived = $firstDeathJd >= $fifthBirthday;

                // The death lies before the birth, or the days of its date lie
                // on both sides of the fifth birthday.
                if (
                    ($lastDeathJd < $birthJd)
                    || (!$hasSurvived && ($lastDeathJd >= $fifthBirthday))
                ) {
                    continue;
                }
            } elseif ($this->livingIds->contains($xref)) {
                $hasSurvived = true;
            } else {
                continue;
            }

            ++$total;

            if (!$hasSurvived) {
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
            $centuries[$century]['died']  = ($centuries[$century]['died'] ?? 0) + ($hasSurvived ? 0 : 1);
        }

        return $this->tally = [
            'total'     => $total,
            'died'      => $died,
            'centuries' => $centuries,
        ];
    }

    /**
     * The first and the last possible day of the death, read from every record that
     * holds a date with an open side. The open side reaches to the lowest or the
     * highest number, so such a death is decided only by its other side.
     *
     * @return array<int|string, array{int, int}> The two Julian days per individual
     */
    private function openDeaths(): array
    {
        $openDeaths = [];
        $patterns   = array_map(
            static fn (string $qualifier): string => "%\n2 DATE " . $qualifier . ' %',
            self::OPEN_QUALIFIERS,
        );

        foreach (TreeScope::individualGedcomRows($this->tree, $patterns) as $row) {
            $days = [];

            foreach (GedcomScanner::extractAllEventSubValues(RowCast::string($row, 'gedcom'), 'DEAT', 'DATE') as $value) {
                try {
                    $date = new Date($value);
                } catch (DomainException) {
                    // A stored date can name a calendar that the host rejects.
                    continue;
                }

                if ($date->isOK()) {
                    $days[] = $this->possibleDays($date);
                }
            }

            if ($days !== []) {
                $openDeaths[RowCast::string($row, 'xref')] = [
                    min(array_column($days, 0)),
                    max(array_column($days, 1)),
                ];
            }
        }

        return $openDeaths;
    }

    /**
     * The first and the last day on which an event with this date can have
     * happened. The bounds of a range can be written in any order.
     *
     * @param Date $date The date of the event
     *
     * @return array{int, int} The two Julian days
     */
    private function possibleDays(Date $date): array
    {
        $first = min($date->minimumDate()->minimumJulianDay(), $date->maximumDate()->minimumJulianDay());
        $last  = max($date->minimumDate()->maximumJulianDay(), $date->maximumDate()->maximumJulianDay());

        // A period with both bounds is closed.
        return match ($date->qual2 === '' ? $date->qual1 : '') {
            'BEF'   => [0, $first - 1],
            'TO'    => [0, $last],
            'AFT'   => [$last + 1, PHP_INT_MAX],
            'FROM'  => [$first, PHP_INT_MAX],
            default => [$first, $last],
        };
    }
}
