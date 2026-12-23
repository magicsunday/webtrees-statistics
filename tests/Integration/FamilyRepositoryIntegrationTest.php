<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Test\Integration;

use MagicSunday\Webtrees\Statistic\Enum\MaritalBucket;
use MagicSunday\Webtrees\Statistic\Model\Family\SexRatioAnomaly;
use MagicSunday\Webtrees\Statistic\Model\Family\SiblingDeathCluster;
use MagicSunday\Webtrees\Statistic\Repository\FamilyRepository;
use MagicSunday\Webtrees\Statistic\Support\Database\DatedEvents;
use MagicSunday\Webtrees\Statistic\Support\Database\LivingIds;
use MagicSunday\Webtrees\Statistic\Support\Database\NonBirthLinks;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\VisibleDeathYears;
use PHPUnit\Framework\Attributes\Test;

use function array_column;
use function array_fill;
use function array_map;
use function implode;
use function range;

/**
 * End-to-end test of the marital-status classifier against a curated GEDCOM
 * fixture loaded into an in-memory SQLite database. Mirrors what webtrees core
 * does in its own TestCase: bootstrap the schema, import the records, then
 * exercise the repository against the real tables.
 *
 * The fixture contains the marital buckets at their boundaries: a living
 * couple (current × 2), a widow with deceased spouse (widowed × 1), a divorced
 * couple (divorced × 2), and two unpartnered individuals (single × 1 living,
 * single × 1 deceased).
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final class FamilyRepositoryIntegrationTest extends AbstractIntegrationTestCase
{
    /**
     * Sum of the buckets must equal the living count, the canonical
     * invariant the classifier promises.
     */
    #[Test]
    public function classifyLivingIndividualsMatchesTheCuratedFixture(): void
    {
        $tree    = $this->importFixtureTree('marital-status.ged');
        $buckets = (new FamilyRepository($tree, new VisibleDeathYears($tree, new DatedEvents($tree)), new LivingIds($tree), new NonBirthLinks($tree)))->classifyLivingIndividuals();

        self::assertSame(
            [
                MaritalBucket::Current->value  => 2,
                MaritalBucket::Divorced->value => 2,
                MaritalBucket::Widowed->value  => 1,
                MaritalBucket::Single->value   => 1,
                MaritalBucket::Unknown->value  => 0,
            ],
            $buckets,
            'The bucket counts must match the curated fixture',
        );
    }

    /**
     * A living person in a family that carries no marriage line has no recorded
     * marital status, so the person is counted as unknown and not as single. A
     * living person in no family at all stays single. The couple with a marriage
     * line is married, and the child of the unrecorded couple is in no family as
     * a partner, so the child is single.
     */
    #[Test]
    public function classifyLivingIndividualsCountsAFamilyWithoutAMarriageLineAsUnknown(): void
    {
        $tree    = $this->importFixtureTree('marital-status-unknown.ged');
        $buckets = (new FamilyRepository($tree, new VisibleDeathYears($tree, new DatedEvents($tree)), new LivingIds($tree), new NonBirthLinks($tree)))->classifyLivingIndividuals();

        self::assertSame(
            [
                MaritalBucket::Current->value  => 2,
                MaritalBucket::Divorced->value => 0,
                MaritalBucket::Widowed->value  => 0,
                MaritalBucket::Single->value   => 2,
                MaritalBucket::Unknown->value  => 2,
            ],
            $buckets,
            'The unrecorded couple is unknown, the child and the person in no family are single',
        );
    }

    /**
     * A remarried individual appears in two FAMS families — one divorced, one
     * current — so the individual→families join must fan out to BOTH rows for
     * that person before the classifier applies its current > divorced
     * precedence. Guards the link-table join (which replaced an O(n×m) OR-join
     * for #82): a join that collapsed the multi-FAMS fan-out to one row would
     * silently misclassify the remarried individual.
     */
    #[Test]
    public function classifyLivingIndividualsFansOutAcrossMultipleFamsFamilies(): void
    {
        $tree    = $this->importFixtureTree('marital-status-remarried.ged');
        $buckets = (new FamilyRepository($tree, new VisibleDeathYears($tree, new DatedEvents($tree)), new LivingIds($tree), new NonBirthLinks($tree)))->classifyLivingIndividuals();

        self::assertSame(
            [
                // I1 (remarried: divorced F1 + current F2 → current wins) and
                // I3 (current second wife) are Current; I2 (divorced first
                // wife) is Divorced; nobody is widowed or single.
                MaritalBucket::Current->value  => 2,
                MaritalBucket::Divorced->value => 1,
                MaritalBucket::Widowed->value  => 0,
                MaritalBucket::Single->value   => 0,
                MaritalBucket::Unknown->value  => 0,
            ],
            $buckets,
            'The remarried individual must classify as Current via the multi-FAMS fan-out',
        );
    }

    /**
     * Map the anomaly list to `[xref, sons, daughters]` triples so the order and
     * counts can be asserted without depending on the resolved display label.
     *
     * @param list<SexRatioAnomaly> $anomalies
     *
     * @return list<array{string, int, int}>
     */
    private function triples(array $anomalies): array
    {
        return array_map(
            static fn (SexRatioAnomaly $a): array => [$a->familyXref, $a->sons, $a->daughters],
            $anomalies,
        );
    }

    /**
     * With the defaults (≥ 6 children, ≥ 80 % one sex), the fixture qualifies
     * four families: F1 (7 sons / 0), F2 (0 / 8 daughters), F3 (6 sons / 1
     * daughter → 6 of 7 ≈ 85.7 %) and F6 (5 sons / 1 daughter → 5 of 6 ≈ 83.3 %,
     * which only clears the gate because the threshold is 80 % — at 85 % a
     * six-child family could never qualify below 6 of 6). F4 (4 / 4) fails the
     * skew gate and F5 (4 / 0) the child-count gate. F3 carries an eighth child
     * with no SEX, which must be excluded — otherwise its ratio would be 6 of 8
     * = 75 % and it would drop out. The result sorts by skew descending, then by
     * child count descending: F1 and F2 tie at 100 %, so F2 (8 children) leads F1
     * (7), then F3 (85.7 %), then F6 (83.3 %).
     */
    #[Test]
    public function getSexRatioAnomaliesAppliesTheDefaultThresholdsAndSort(): void
    {
        $tree   = $this->importFixtureTree('sex-ratio-anomalies.ged');
        $result = (new FamilyRepository($tree, new VisibleDeathYears($tree, new DatedEvents($tree)), new LivingIds($tree), new NonBirthLinks($tree)))->getSexRatioAnomalies();

        self::assertSame(
            [
                ['F2', 0, 8],
                ['F1', 7, 0],
                ['F3', 6, 1],
                ['F6', 5, 1],
            ],
            $this->triples($result),
        );

        $first = $result[0] ?? self::fail('The result must carry at least one sex-ratio anomaly');
        self::assertNotSame('', $first->label, 'The display label must resolve to the couple, not an empty string');
    }

    /**
     * Lowering the minimum child count to four pulls F5 (4 sons / 0, 100 %) into
     * the list while the balanced F4 (4 / 4) still fails the skew gate. Sorted by
     * skew descending then child count descending: the three 100 % families
     * F2 (8), F1 (7) and F5 (4), then F3 (85.7 %, 7), then F6 (83.3 %, 6).
     */
    #[Test]
    public function getSexRatioAnomaliesHonoursAConfigurableMinimumChildCount(): void
    {
        $tree   = $this->importFixtureTree('sex-ratio-anomalies.ged');
        $result = (new FamilyRepository($tree, new VisibleDeathYears($tree, new DatedEvents($tree)), new LivingIds($tree), new NonBirthLinks($tree)))->getSexRatioAnomalies(4);

        self::assertSame(
            [
                ['F2', 0, 8],
                ['F1', 7, 0],
                ['F5', 4, 0],
                ['F3', 6, 1],
                ['F6', 5, 1],
            ],
            $this->triples($result),
        );
    }

    /**
     * The limit caps the result to the top-N most skewed families.
     */
    #[Test]
    public function getSexRatioAnomaliesCapsToTheLimit(): void
    {
        $tree   = $this->importFixtureTree('sex-ratio-anomalies.ged');
        $result = (new FamilyRepository($tree, new VisibleDeathYears($tree, new DatedEvents($tree)), new LivingIds($tree), new NonBirthLinks($tree)))->getSexRatioAnomalies(7, 0.85, 2);

        self::assertSame(
            [
                ['F2', 0, 8],
                ['F1', 7, 0],
            ],
            $this->triples($result),
        );
    }

    /**
     * Ranked extremes follow the project's raw-rank convention: a family is
     * ranked from its raw counts and shown with a name-privatised label — not
     * dropped — exactly like the sibling "largest families" card.
     * `sex-ratio-living.ged` has one living family (six living sons, no
     * daughters, surname "Living") that clears the gates. To the importing admin
     * the label is the real couple name.
     *
     * (The visitor side is a separate test: Family::fullName() memoises its
     * rendered string on the cached record, so resolving once as admin would
     * leak the real name into a later same-process visitor resolution — the two
     * privacy universes must each start from a fresh import.)
     */
    #[Test]
    public function getSexRatioAnomaliesShowsTheRealLabelToTheAdmin(): void
    {
        $tree = $this->importFixtureTree('sex-ratio-living.ged');

        $result = (new FamilyRepository($tree, new VisibleDeathYears($tree, new DatedEvents($tree)), new LivingIds($tree), new NonBirthLinks($tree)))->getSexRatioAnomalies();

        self::assertCount(1, $result, 'the living skewed family is an anomaly');
        self::assertSame('F1', $result[0]->familyXref);
        self::assertSame(6, $result[0]->sons);
        self::assertSame(0, $result[0]->daughters);
        self::assertStringContainsString('Living', $result[0]->label, 'admin sees the real surname');
    }

    /**
     * Same fixture, anonymous visitor with live people hidden: the family is
     * still ranked and shown with its raw 6/0 split, but the label is privatised
     * (the real surname absent) — NOT dropped. Resolved fresh as the visitor so
     * no admin-computed `fullName()` is cached. Resolving only the Top-N keeps
     * this off the N+1 path (GH-186).
     */
    #[Test]
    public function getSexRatioAnomaliesShowsAHiddenFamilyWithAPrivatisedLabel(): void
    {
        $tree = $this->importFixtureTree('sex-ratio-living.ged');
        $this->actAsVisitorWithLivingHidden($tree);

        $result = (new FamilyRepository($tree, new VisibleDeathYears($tree, new DatedEvents($tree)), new LivingIds($tree), new NonBirthLinks($tree)))->getSexRatioAnomalies();

        self::assertCount(1, $result, 'the family is ranked + shown, not dropped');
        self::assertSame('F1', $result[0]->familyXref);
        self::assertSame(6, $result[0]->sons, 'raw split preserved');
        self::assertSame(0, $result[0]->daughters);
        self::assertNotSame('', $result[0]->label, 'a privatised placeholder label is still rendered');
        self::assertStringNotContainsString('Living', $result[0]->label, 'the real surname is privatised for the visitor');
    }

    /**
     * Map the cluster list to `[year, siblings, families]` triples so the
     * order and counts can be asserted directly.
     *
     * @param list<SiblingDeathCluster> $clusters
     *
     * @return list<array{int, int, int}>
     */
    private function clusterTriples(array $clusters): array
    {
        return array_map(
            static fn (SiblingDeathCluster $cluster): array => [$cluster->year, $cluster->siblings, $cluster->families],
            $clusters,
        );
    }

    /**
     * The metric is a cross-family epidemic indicator: a year qualifies only when
     * at least two distinct families each lost at least two children that year
     * (the per-family floor strips single losses that are not a sibling cluster).
     * With the default minimum of two families the fixture yields three years in
     * ascending order:
     *
     *  - 1850: family F1 (three children — its third recorded as an imprecise
     *    "between Jan and Dec 1850" range that webtrees stores as two same-year
     *    rows, so resolving each child to one death year keeps F1 at three) and
     *    family F2 (two children) → two families, five siblings.
     *  - 1866: families F3 (two), F4 (two) and F5 (three) → three families,
     *    seven siblings.
     *  - 1879: family F8 (two children, one recorded "between 1879 and 1880" —
     *    that range crosses a year boundary, so webtrees stores two rows in
     *    *different* years; resolving the child to its earliest year counts it
     *    once in 1879 and never leaks a phantom 1880) and family F9 (two
     *    children) → two families, four siblings.
     *
     * 1880 must NOT qualify: only family F7 lost two children there, while family
     * F6's single 1880 child stays below the per-family floor, so just one family
     * clears it — below the two-family requirement. That row guards both the
     * per-family floor and the cross-family gate at once.
     */
    #[Test]
    public function getSiblingDeathClustersAggregatesYearsWhereMultipleFamiliesLostChildren(): void
    {
        $tree   = $this->importFixtureTree('sibling-death-clusters.ged');
        $result = (new FamilyRepository($tree, new VisibleDeathYears($tree, new DatedEvents($tree)), new LivingIds($tree), new NonBirthLinks($tree)))->getSiblingDeathClusters();

        self::assertSame(
            [
                [1850, 5, 2],
                [1866, 7, 3],
                [1879, 4, 2],
            ],
            $this->clusterTriples($result),
        );
    }

    /**
     * Raising the minimum to three families drops the two-family years 1850 and
     * 1879; only 1866 — where families F3, F4 and F5 each lost at least two
     * children — still qualifies.
     */
    #[Test]
    public function getSiblingDeathClustersHonoursAConfigurableMinimumFamilyCount(): void
    {
        $tree   = $this->importFixtureTree('sibling-death-clusters.ged');
        $result = (new FamilyRepository($tree, new VisibleDeathYears($tree, new DatedEvents($tree)), new LivingIds($tree), new NonBirthLinks($tree)))->getSiblingDeathClusters(3);

        self::assertSame(
            [
                [1866, 7, 3],
            ],
            $this->clusterTriples($result),
        );
    }

    /**
     * A death written in another calendar is bucketed by its Gregorian year, so
     * it clusters with a sibling death recorded in Gregorian. Both families lose
     * one child in a Gregorian-dated 1803 and one on a French Republican date of
     * An XII, which falls in 1803 as well. Bucketing by the native year would put
     * the French deaths in "year 12" and leave every family one death short of
     * the per-family floor.
     */
    #[Test]
    public function getSiblingDeathClustersBucketsANonGregorianDeathByItsGregorianYear(): void
    {
        $tree   = $this->importFixtureTree('sibling-death-clusters-mixed-calendar.ged');
        $result = (new FamilyRepository($tree, new VisibleDeathYears($tree, new DatedEvents($tree)), new LivingIds($tree), new NonBirthLinks($tree)))->getSiblingDeathClusters();

        self::assertSame(
            [
                [1803, 4, 2],
            ],
            $this->clusterTriples($result),
        );
    }

    /**
     * A death before the common era has no positive year to bucket by, so it is
     * left out of the clusters. Both families lose two children in the same year
     * B.C., which would otherwise be a qualifying cluster.
     */
    #[Test]
    public function getSiblingDeathClustersLeavesOutDeathsBeforeTheCommonEra(): void
    {
        $tree = $this->importFixtureTree('sibling-death-clusters-bce.ged');

        self::assertSame([], (new FamilyRepository($tree, new VisibleDeathYears($tree, new DatedEvents($tree)), new LivingIds($tree), new NonBirthLinks($tree)))->getSiblingDeathClusters());
    }

    /**
     * A tree with no qualifying cross-family cluster year yields an empty list.
     */
    #[Test]
    public function getSiblingDeathClustersReturnsEmptyWhenNoClusterQualifies(): void
    {
        $tree = $this->importFixtureTree('empty-tree.ged');

        self::assertSame([], (new FamilyRepository($tree, new VisibleDeathYears($tree, new DatedEvents($tree)), new LivingIds($tree), new NonBirthLinks($tree)))->getSiblingDeathClusters());
    }

    /**
     * Only birth children decide the sex ratio. Three adopted sons do not hide a
     * family of six daughters, and a sixth adopted daughter does not lift a
     * family of five to the minimum. A disproven link counts as little. An
     * adopted child of unknown sex changes nothing, and neither does an adoptive
     * link to a family without a record.
     */
    #[Test]
    public function getSexRatioAnomaliesCountsBirthChildrenOnly(): void
    {
        $children = [
            'F1' => [
                ...array_fill(0, 6, ['F', '']),
                ...array_fill(0, 2, ['M', "2 PEDI adopted\n"]),
                ['M', "2 PEDI adopted\n1 FAMC @F99@\n2 PEDI adopted\n"],
                ['U', "2 PEDI adopted\n"],
            ],
            'F2' => [...array_fill(0, 5, ['F', '']), ['F', "2 PEDI adopted\n"]],
            'F3' => [...array_fill(0, 5, ['F', '']), ['F', "2 STAT disproven\n"]],
        ];

        $records = [];
        $number  = 0;

        foreach ($children as $family => $links) {
            $pointers = '';

            foreach ($links as [$sex, $detail]) {
                ++$number;
                $pointers .= '1 CHIL @I' . $number . "@\n";
                $records[] = '0 @I' . $number . "@ INDI\n1 NAME Child /Ratio/\n1 SEX " . $sex . "\n1 FAMC @" . $family . "@\n" . $detail;
            }

            $records[] = '0 @' . $family . "@ FAM\n" . $pointers;
        }

        $tree   = $this->importGedcomTree('birth-ratio', "0 HEAD\n1 CHAR UTF-8\n" . implode('', $records) . "0 TRLR\n");
        $result = (new FamilyRepository($tree, new VisibleDeathYears($tree, new DatedEvents($tree)), new LivingIds($tree), new NonBirthLinks($tree)))->getSexRatioAnomalies();

        self::assertSame(['F1'], array_column($result, 'familyXref'));
        self::assertSame([0], array_column($result, 'sons'));
        self::assertSame([6], array_column($result, 'daughters'));
    }

    /**
     * PHP turns a digit-only XREF into an integer array key, and the family is
     * still found by its XREF.
     */
    #[Test]
    public function getSexRatioAnomaliesAcceptsADigitOnlyFamilyXref(): void
    {
        $records = '';

        foreach (range(1, 6) as $number) {
            $records .= '0 @I' . $number . "@ INDI\n1 NAME Child /Ratio/\n1 SEX M\n1 FAMC @77@\n";
        }

        $tree = $this->importGedcomTree(
            'digit-family',
            "0 HEAD\n1 CHAR UTF-8\n" . $records . "0 @77@ FAM\n1 CHIL @I1@\n1 CHIL @I2@\n1 CHIL @I3@\n1 CHIL @I4@\n1 CHIL @I5@\n1 CHIL @I6@\n0 TRLR\n",
        );

        $result = (new FamilyRepository($tree, new VisibleDeathYears($tree, new DatedEvents($tree)), new LivingIds($tree), new NonBirthLinks($tree)))->getSexRatioAnomalies();

        self::assertSame(['77'], array_column($result, 'familyXref'));
    }
}
