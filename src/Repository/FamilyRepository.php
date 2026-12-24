<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Repository;

use Fisharebest\Webtrees\Family;
use Fisharebest\Webtrees\Gedcom;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Tree;
use Illuminate\Database\Capsule\Manager as DB;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Query\JoinClause;
use MagicSunday\Webtrees\Statistic\Enum\MaritalBucket;
use MagicSunday\Webtrees\Statistic\Enum\Sex;
use MagicSunday\Webtrees\Statistic\Model\Family\SexRatioAnomaly;
use MagicSunday\Webtrees\Statistic\Model\Family\SiblingDeathCluster;
use MagicSunday\Webtrees\Statistic\Model\FamilyRow;
use MagicSunday\Webtrees\Statistic\Support\Database\ChildLinkJoin;
use MagicSunday\Webtrees\Statistic\Support\Database\ChunkedWhereIn;
use MagicSunday\Webtrees\Statistic\Support\Database\LivingIds;
use MagicSunday\Webtrees\Statistic\Support\Database\LivingIndividuals;
use MagicSunday\Webtrees\Statistic\Support\Database\NonBirthLinks;
use MagicSunday\Webtrees\Statistic\Support\Database\TreeScope;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\GedcomScanner;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\RecordName;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\RowCast;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\VisibleDeathYears;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\VisibleFamily;

use function array_column;
use function array_filter;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_slice;
use function array_unique;
use function array_values;
use function count;
use function is_string;
use function ksort;
use function max;
use function strval;
use function usort;

/**
 * Classifies every living individual in a tree into exactly one marital state
 * (current, widowed, divorced, unknown, single) using the same per-family decision order
 * webtrees core uses in {@see
 * \Fisharebest\Webtrees\Census\AbstractCensusColumnCondition}:
 *
 *  1. A family that has neither a marriage tag nor a divorce tag says nothing
 *     about the marital status and leaves the person 'unknown', unless it
 *     carries `_NMR` (explicitly not married), which leaves the person
 *     'single'. A person in no family is 'single'.
 *  2. A family carrying any divorce-end tag (DIV, ANUL) classes the survivor
 *     as 'divorced'.
 *  3. A family carrying a true marriage tag (MARR) with a deceased spouse
 *     classes the survivor as 'widowed'.
 *  4. A family carrying a true marriage tag (MARR) with a living partner
 *     classes both spouses as 'current'.
 *
 * A person is living by the shared definition of {@see LivingIndividuals}, so
 * the bucket counts sum exactly to the living count of
 * {@see countLivingAndDeceased()} without clamping, and a spouse is deceased
 * when that definition does not hold. Marriage and divorce tag sets are
 * intentionally tighter than the
 * Gedcom event constants because {@see Gedcom::MARRIAGE_EVENTS} includes `_NMR`
 * ('not married') and {@see Gedcom::DIVORCE_EVENTS} includes `_SEPR` (separated
 * but still married); both would invert the bucket semantics if used as-is.
 *
 * Across-family precedence applied per individual (highest wins): current >
 * divorced > widowed > unknown > single. This matches the typical user expectation that a
 * remarried person is 'currently married' rather than carrying a status from a
 * prior family.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final readonly class FamilyRepository
{
    /**
     * GEDCOM family-event tags that denote an active marriage. Excludes `_NMR`
     * from {@see Gedcom::MARRIAGE_EVENTS} because that tag means 'not married'
     * — its presence is the opposite of a marriage signal.
     */
    private const array MARRIAGE_TAGS = ['MARR'];

    /**
     * GEDCOM family-event tags that denote an ended marriage. Excludes `_SEPR`
     * from {@see Gedcom::DIVORCE_EVENTS} because separation does not legally
     * end the marriage — webtrees Census also uses only `DIV` for this gate but
     * we additionally recognise `ANUL` (annulment) so that nullified marriages
     * are not misclassified as 'current'.
     */
    private const array DIVORCE_TAGS = ['DIV', 'ANUL'];

    /**
     * Minimum children a single family must lose in the same year for that
     * family to count toward a sibling-death cluster. A single child death is a
     * tragedy but not a sibling cluster; requiring a pair keeps the metric on
     * families that lost several children at once. See {@see getSiblingDeathClusters()}.
     */
    private const int MIN_SIBLINGS_PER_FAMILY = 2;

    /**
     * @param Tree              $tree              The tree the statistics are computed for
     * @param VisibleDeathYears $visibleDeathYears The death years that the viewer may see, read once per request
     * @param LivingIds         $livingIds         The living individuals of the tree, read once per request
     * @param NonBirthLinks     $nonBirthLinks     The links that name no birth family, read once per request
     */
    public function __construct(
        private Tree $tree,
        private VisibleDeathYears $visibleDeathYears,
        private LivingIds $livingIds,
        private NonBirthLinks $nonBirthLinks,
    ) {
    }

    /**
     * Split the individuals of the tree along the shared definition of a living
     * individual. The two counts sum to the number of individuals in the tree.
     *
     * @return array{living: int, deceased: int}
     */
    public function countLivingAndDeceased(): array
    {
        $total  = TreeScope::table($this->tree, 'individuals')->count();
        $living = count($this->livingIds->ids());

        return ['living' => $living, 'deceased' => $total - $living];
    }

    /**
     * Return the per-bucket count of living individuals.
     *
     * Precedence is applied per individual: current > divorced > widowed >
     * unknown > single. The five bucket counts sum to the number of living
     * individuals (no clamping).
     *
     * @return array<value-of<MaritalBucket>, int>
     */
    public function classifyLivingIndividuals(): array
    {
        $treeId        = $this->tree->id();
        $rows          = $this->loadLivingIndividualFamilies($treeId);
        $partnerStates = $this->loadPartnerDeathStates($treeId, $rows);

        $byIndividual = [];

        foreach ($rows as $row) {
            $byIndividual[$row->individualId][] = $row;
        }

        $counts = [
            MaritalBucket::Current->value  => 0,
            MaritalBucket::Divorced->value => 0,
            MaritalBucket::Widowed->value  => 0,
            MaritalBucket::Single->value   => 0,
            MaritalBucket::Unknown->value  => 0,
        ];

        foreach ($byIndividual as $familyRows) {
            $bucket = $this->classifyOneIndividual($familyRows, $partnerStates);
            ++$counts[$bucket->value];
        }

        return $counts;
    }

    /**
     * Families whose recorded children are heavily skewed toward one sex.
     *
     * Counts the sons and daughters whom a birth link connects to each family
     * (children carrying `i_sex` M or F; a child with no recorded sex is
     * excluded from both the dominant count and the total, so it cannot pull a
     * family below the threshold). A family qualifies when it has at least
     * `$minChildren` sexed children AND the dominant sex makes up at least
     * `$skewThreshold` of them. The result is ranked by skew descending, then
     * child count descending, then family XREF as a stable final tie-break, and
     * capped at `$limit`.
     *
     * Privacy follows the project convention for ranked extremes: families are
     * ranked from the counts of their children and only resolved to a display
     * label through the family factory, so {@see Family::fullName()} applies
     * webtrees' own privacy filtering without this method second-guessing it.
     *
     * @param int   $minChildren   Minimum number of sexed children a family must have
     * @param float $skewThreshold Minimum share (0..1) the dominant sex must reach
     * @param int   $limit         Maximum number of families to return
     *
     * @return list<SexRatioAnomaly>
     */
    public function getSexRatioAnomalies(int $minChildren = 6, float $skewThreshold = 0.80, int $limit = 10): array
    {
        $maleToken   = Sex::Male->value;
        $femaleToken = Sex::Female->value;

        $rows = TreeScope::table($this->tree, 'families', 'fam')
            ->join('link AS famc', static function (JoinClause $join): void {
                ChildLinkJoin::famc($join);
            })
            ->join('individuals AS child', static function (JoinClause $join) use ($maleToken, $femaleToken): void {
                $join
                    ->on('child.i_file', '=', 'famc.l_file')
                    ->on('child.i_id', '=', 'famc.l_from')
                    ->whereIn('child.i_sex', [$maleToken, $femaleToken]);
            })
            ->groupBy('fam.f_id', 'child.i_sex')
            ->select([
                'fam.f_id AS f_id',
                'child.i_sex AS sex',
                new Expression('COUNT(*) AS cnt'),
            ])
            ->get();

        // Tally the per-sex counts into one row per family.
        /** @var array<array-key, array{sons: int, daughters: int}> $byFamily */
        $byFamily = [];

        foreach ($rows as $row) {
            $familyId = RowCast::string($row, 'f_id');

            if ($familyId === '') {
                continue;
            }

            $byFamily[$familyId] ??= ['sons' => 0, 'daughters' => 0];

            if (RowCast::string($row, 'sex') === $maleToken) {
                $byFamily[$familyId]['sons'] = RowCast::int($row, 'cnt');
            } else {
                $byFamily[$familyId]['daughters'] = RowCast::int($row, 'cnt');
            }
        }

        $byFamily = $this->withoutNonBirthChildren($byFamily);

        // The gate and the ranking need the counts alone, no family record.
        /** @var list<array{xref: string, sons: int, daughters: int, total: int}> $candidates */
        $candidates = [];

        foreach ($byFamily as $familyId => $counts) {
            $sons      = $counts['sons'];
            $daughters = $counts['daughters'];
            $total     = $sons + $daughters;

            if ($total < $minChildren) {
                continue;
            }

            // Threshold via multiplication rather than division — avoids a
            // divide-by-zero path and keeps the comparison exact for the counts.
            if (max($sons, $daughters) < ($skewThreshold * $total)) {
                continue;
            }

            $candidates[] = ['xref' => (string) $familyId, 'sons' => $sons, 'daughters' => $daughters, 'total' => $total];
        }

        // Rank on the raw data, THEN cap — so only the Top-N families are ever
        // resolved to a record (keeps the resolve loop off the N+1 path, GH-186).
        usort($candidates, static function (array $a, array $b): int {
            // Skew descending via cross-multiplication (max_a/total_a vs
            // max_b/total_b without floating-point division), then child count
            // descending, then XREF ascending for a deterministic final order.
            $bySkew = (max($b['sons'], $b['daughters']) * $a['total'])
                <=> (max($a['sons'], $a['daughters']) * $b['total']);

            if ($bySkew !== 0) {
                return $bySkew;
            }

            return [$b['total'], $a['xref']] <=> [$a['total'], $b['xref']];
        });

        $top = array_slice($candidates, 0, $limit);

        if ($top === []) {
            return [];
        }

        // Batch-fetch the surviving families' gedcom in one query so each make()
        // below is round-trip-free.
        $gedcomQuery  = TreeScope::table($this->tree, 'families')->select(['f_id', 'f_gedcom']);
        $gedcomByXref = [];

        foreach (ChunkedWhereIn::get($gedcomQuery, 'f_id', array_column($top, 'xref')) as $row) {
            $gedcom = RowCast::string($row, 'f_gedcom');

            // Map only a non-empty gedcom: make() short-circuits its own fetch on
            // any non-null argument, so an empty string would build an empty
            // record — leave it out and let the `?? null` lookup below fall back
            // to a real resolution.
            if ($gedcom !== '') {
                $gedcomByXref[RowCast::string($row, 'f_id')] = $gedcom;
            }
        }

        // Resolve only the Top-N. Privacy follows the documented raw-rank
        // convention: the label is privatised through Family::fullName() (a
        // family the viewer cannot see reads as "Private"), while the raw split
        // is shown either way — matching the sibling "largest families" card.
        $anomalies = [];

        foreach ($top as $candidate) {
            $familyId = $candidate['xref'];
            $family   = Registry::familyFactory()->make($familyId, $this->tree, $gedcomByXref[$familyId] ?? null);

            if (!$family instanceof Family) {
                continue;
            }

            $anomalies[] = new SexRatioAnomaly(
                familyXref: $familyId,
                label: RecordName::plain($family->fullName()),
                sons: $candidate['sons'],
                daughters: $candidate['daughters'],
            );
        }

        return $anomalies;
    }

    /**
     * Take the children whom no birth link connects to a family out of the
     * counts. The counts come from an aggregate that cannot tell the links apart,
     * so the children with such a link are read here.
     *
     * @param array<array-key, array{sons: int, daughters: int}> $byFamily Sons and daughters by the XREF of the family
     *
     * @return array<array-key, array{sons: int, daughters: int}>
     */
    private function withoutNonBirthChildren(array $byFamily): array
    {
        $links    = $this->nonBirthLinks->links();
        $sexQuery = TreeScope::table($this->tree, 'individuals')->select(['i_id', 'i_sex']);
        $sexes    = [];

        foreach (ChunkedWhereIn::get($sexQuery, 'i_id', array_map(strval(...), array_keys($links))) as $row) {
            $sexes[RowCast::string($row, 'i_id')] = RowCast::string($row, 'i_sex');
        }

        foreach ($links as $child => $families) {
            $side = match ($sexes[$child] ?? null) {
                Sex::Male->value   => 'sons',
                Sex::Female->value => 'daughters',
                default            => null,
            };

            if ($side === null) {
                continue;
            }

            foreach (array_keys($families) as $family) {
                if (isset($byFamily[$family])) {
                    --$byFamily[$family][$side];
                }
            }
        }

        return $byFamily;
    }

    /**
     * Years in which several families simultaneously lost children — a
     * cross-family signal that can coincide with epidemic, war or famine
     * mortality, as opposed to an isolated single-family tragedy.
     *
     * For every family, the children reachable through its `FAMC` links are
     * resolved to a single visible death year each, taken from the lower bound of the
     * death date, so an imprecise date, which webtrees stores as two bound rows
     * (and as two rows in *different* years when the range crosses a year
     * boundary), counts a child once rather than in both bound years. A date in
     * a calendar other than Gregorian or Julian, such as French Republican or
     * Hebrew, is converted to its Gregorian year, so it clusters with a
     * sibling's Gregorian death of the same actual year. A Julian date keeps
     * its stored year. A family *contributes* to a
     * year when at least {@see MIN_SIBLINGS_PER_FAMILY} of its children resolve
     * to that year. A year *qualifies* only when at least `$minFamilies`
     * distinct families contribute to it — that co-occurrence is the epidemic
     * indicator; a year where a single (large) family lost children is not one.
     * For each qualifying year the contributing families' children are summed
     * (`siblings`) and the contributing families counted (`families`). The
     * result is ordered by year ascending.
     *
     * Only children with a recorded death enter the count, so a living sibling
     * never contributes. A child counts for a family when the viewer may see the
     * death and the family, neither side of the link between them is hidden and a
     * visible statement names it, see {@see VisibleFamily::showsChild()}.
     *
     * @param int $minFamilies Minimum distinct families that must each lose {@see MIN_SIBLINGS_PER_FAMILY}+ children in the same year for that year to qualify
     *
     * @return list<SiblingDeathCluster>
     */
    public function getSiblingDeathClusters(int $minFamilies = 2): array
    {
        // One year per child. An imprecise death counts for its lower bound.
        $deathYears = $this->visibleDeathYears->all();

        // One row per (family, child): the link table holds each pair once.
        $rows = TreeScope::table($this->tree, 'families', 'fam')
            ->join('link AS famc', static function (JoinClause $join): void {
                ChildLinkJoin::famc($join);
            })
            ->select([
                'fam.f_id AS f_id',
                'famc.l_from AS child_id',
            ])
            ->cursor();

        // Each family's children per death year.
        /** @var array<array-key, array<int, list<string>>> $children */
        $children = [];

        foreach ($rows as $row) {
            $childId = RowCast::string($row, 'child_id');
            $year    = $deathYears[$childId] ?? null;

            if ($year !== null) {
                $children[RowCast::string($row, 'f_id')][$year][] = $childId;
            }
        }

        // Only the years and families that can contribute go through the privacy
        // check, which can lower a count but never raise it.
        $candidates = array_filter(
            array_map(
                static fn (array $byYear): array => array_filter(
                    $byYear,
                    static fn (array $childIds): bool => count($childIds) >= self::MIN_SIBLINGS_PER_FAMILY,
                ),
                $children,
            ),
            static fn (array $byYear): bool => $byYear !== [],
        );

        $perFamily = VisibleFamily::collect(
            $this->tree,
            array_map(strval(...), array_keys($candidates)),
            static fn (Family $family): array => array_map(
                static fn (array $childIds): int => count(
                    array_filter(
                        $childIds,
                        static fn (string $childId): bool => VisibleFamily::showsChild($family, $childId),
                    ),
                ),
                $candidates[$family->xref()] ?? [],
            ),
        );

        // Accumulate contributing (family, year) tallies into one row per year:
        // a family contributes to a year only when it lost at least
        // MIN_SIBLINGS_PER_FAMILY children there.
        /** @var array<int, array{siblings: int, families: int}> $byYear */
        $byYear = [];

        foreach ($perFamily as $yearCounts) {
            foreach ($yearCounts as $year => $siblings) {
                if ($siblings < self::MIN_SIBLINGS_PER_FAMILY) {
                    continue;
                }

                $byYear[$year] ??= ['siblings' => 0, 'families' => 0];
                $byYear[$year]['siblings'] += $siblings;
                ++$byYear[$year]['families'];
            }
        }

        ksort($byYear);

        $clusters = [];

        foreach ($byYear as $year => $tally) {
            // A year is an epidemic-style cluster only when several families
            // lost children at once — a single contributing family is an
            // isolated tragedy, not a cross-family signal.
            if ($tally['families'] < $minFamilies) {
                continue;
            }

            $clusters[] = new SiblingDeathCluster(
                year: $year,
                siblings: $tally['siblings'],
                families: $tally['families'],
            );
        }

        return $clusters;
    }

    /**
     * Load every (living individual × family-membership) row for the tree.
     * Living is the shared definition of {@see LivingIndividuals}. Individuals
     * with no family produce one row with NULL family columns thanks to LEFT
     * JOIN.
     *
     * @param int $treeId Tree row ID that scopes the SELECT
     *
     * @return list<FamilyRow>
     */
    private function loadLivingIndividualFamilies(int $treeId): array
    {
        // Reach each individual's spouse-families through the indexed `link`
        // table (l_type = FAMS) rather than matching `families.f_husb = i_id OR
        // f_wife = i_id` directly. An OR across two columns in the JOIN
        // condition cannot use an index, so the direct match degrades to a
        // nested-loop scan of O(individuals × families) — minutes on a large
        // tree (issue #82). The link join keys on the indexed `link.l_from`,
        // then resolves the family by its primary key, restoring near-linear
        // scaling. The two LEFT JOINs preserve the family-less row (NULL family
        // columns) for individuals with no FAMS membership.
        $query = DB::table('individuals')
            ->leftJoin('link', static function (JoinClause $join): void {
                $join
                    ->on('link.l_file', '=', 'individuals.i_file')
                    ->on('link.l_from', '=', 'individuals.i_id')
                    ->where('link.l_type', '=', 'FAMS');
            })
            ->leftJoin('families', static function (JoinClause $join): void {
                $join
                    ->on('families.f_file', '=', 'individuals.i_file')
                    ->on('families.f_id', '=', 'link.l_to');
            })
            ->where('individuals.i_file', '=', $treeId);

        $result = ChunkedWhereIn::get(
            $query->select(
                'individuals.i_id AS i_id',
                'families.f_husb AS f_husb',
                'families.f_wife AS f_wife',
                'families.f_gedcom AS f_gedcom',
            ),
            'individuals.i_id',
            $this->livingIds->xrefs(),
        );

        $rows = [];

        foreach ($result as $row) {
            $rows[] = new FamilyRow(
                individualId: $this->coerceString($row->i_id) ?? '',
                husbandId: $this->coerceString($row->f_husb),
                wifeId: $this->coerceString($row->f_wife),
                familyGedcom: $this->coerceString($row->f_gedcom),
            );
        }

        return $rows;
    }

    /**
     * Fetch each distinct partner ID referenced by `$rows` and return a map
     * `partnerId => deceased`, where a partner is deceased when the shared
     * definition of {@see LivingIndividuals} does not hold. A partner XREF that
     * does not resolve to an INDI row (orphan/deleted) is intentionally omitted
     * from the map so the caller can distinguish 'partner alive' from 'partner
     * unknown'.
     *
     * @param int             $treeId Tree row ID that scopes the SELECT
     * @param list<FamilyRow> $rows   Family-membership rows from {@see loadLivingIndividualFamilies()}
     *
     * @return array<string, bool>
     */
    private function loadPartnerDeathStates(int $treeId, array $rows): array
    {
        $partnerIds = [];

        foreach ($rows as $row) {
            $partnerId = $this->partnerIdOf($row);

            if ($partnerId !== null) {
                $partnerIds[] = $partnerId;
            }
        }

        $partnerIds = array_values(array_unique($partnerIds));

        if ($partnerIds === []) {
            return [];
        }

        // The partner set scales with the living individuals of the tree, so on
        // a large tree it can exceed the database's prepared-statement
        // placeholder ceiling if bound as a single `whereIn` (issue #82). {@see
        // ChunkedWhereIn} slices the id list so each round-trip stays within
        // budget.
        $partners = ChunkedWhereIn::get(
            DB::table('individuals')->where('i_file', '=', $treeId)->select('i_id'),
            'i_id',
            $partnerIds,
        );

        $living = [];

        foreach ($partnerIds as $partnerId) {
            if ($this->livingIds->contains($partnerId)) {
                $living[$partnerId] = true;
            }
        }

        $out = [];

        foreach ($partners as $partner) {
            $partnerId = $this->coerceString($partner->i_id);

            if ($partnerId === null) {
                continue;
            }

            $out[$partnerId] = !isset($living[$partnerId]);
        }

        return $out;
    }

    /**
     * Resolve the marital bucket for one living individual by inspecting all
     * their family-membership rows and applying the documented precedence.
     *
     * @param list<FamilyRow>     $familyRows    Rows where row.individualId is the individual to classify
     * @param array<string, bool> $partnerStates Map partner-XREF → isDead
     */
    private function classifyOneIndividual(array $familyRows, array $partnerStates): MaritalBucket
    {
        $hasCurrent  = false;
        $hasDivorced = false;
        $hasWidowed  = false;
        $hasUnknown  = false;

        foreach ($familyRows as $row) {
            if ($row->familyGedcom === null) {
                continue;
            }

            $partnerId = $this->partnerIdOf($row);

            $isMarriage = GedcomScanner::hasAnyTagAnchored($row->familyGedcom, self::MARRIAGE_TAGS);
            $isDivorced = GedcomScanner::hasAnyTagAnchored($row->familyGedcom, self::DIVORCE_TAGS);

            // A family that is neither a marriage nor an ended marriage tells
            // nothing about the marital status, unless it says explicitly that
            // the couple was never married. Such a family leaves the person
            // unknown, and a person in no family stays single.
            if (!$isMarriage && !$isDivorced) {
                if (!GedcomScanner::hasAnyTagAnchored($row->familyGedcom, ['_NMR'])) {
                    $hasUnknown = true;
                }

                continue;
            }

            if ($isDivorced) {
                $hasDivorced = true;

                continue;
            }

            if ($partnerId === null) {
                $hasUnknown = true;

                continue;
            }

            if (!array_key_exists($partnerId, $partnerStates)) {
                // Orphaned XREF (deleted INDI record): partner state is
                // unknown, so do not commit to either widowed or current.
                $hasUnknown = true;

                continue;
            }

            if ($partnerStates[$partnerId]) {
                $hasWidowed = true;
            } else {
                $hasCurrent = true;
            }
        }

        if ($hasCurrent) {
            return MaritalBucket::Current;
        }

        if ($hasDivorced) {
            return MaritalBucket::Divorced;
        }

        if ($hasWidowed) {
            return MaritalBucket::Widowed;
        }

        if ($hasUnknown) {
            return MaritalBucket::Unknown;
        }

        return MaritalBucket::Single;
    }

    /**
     * Resolve the partner-individual ID of a single family-membership row.
     * Treats an empty-string `f_husb`/`f_wife` (the webtrees default when a
     * HUSB/WIFE line is missing) the same as NULL, and rejects partner XREFs
     * equal to the individual themselves (data corruption).
     */
    private function partnerIdOf(FamilyRow $row): ?string
    {
        if (($row->husbandId === null) && ($row->wifeId === null)) {
            return null;
        }

        $partner = ($row->husbandId === $row->individualId) ? $row->wifeId : $row->husbandId;

        if ($partner === null) {
            return null;
        }

        return ($partner === $row->individualId) ? null : $partner;
    }

    /**
     * Narrow a raw database column value (`mixed` because PDO+stdClass do not
     * expose property types) into a non-empty string, or null.
     */
    private function coerceString(mixed $value): ?string
    {
        if (!is_string($value) || ($value === '')) {
            return null;
        }

        return $value;
    }
}
