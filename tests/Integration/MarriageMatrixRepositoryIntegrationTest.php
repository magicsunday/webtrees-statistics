<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Test\Integration;

use Fisharebest\Webtrees\Auth;
use Fisharebest\Webtrees\Factories\CacheFactory;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Tree;
use MagicSunday\Webtrees\Statistic\Aggregator\TopNAggregator;
use MagicSunday\Webtrees\Statistic\Repository\MarriageMatrixRepository;
use MagicSunday\Webtrees\Statistic\Test\Support\Narrowing\PayloadNarrowing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

use function array_sum;
use function count;
use function implode;
use function sprintf;
use function str_replace;
use function strtr;

/**
 * End-to-end test of {@see MarriageMatrixRepository} against a curated fixture
 * with four surnames and five cross-surname marriages:
 *
 *   F1: Gustav /Klein/  × Hilde  /Weaver/
 *   F2: Anton  /Miller/ × Berta  /Smith/
 *   F3: Carl   /Miller/ × Doris  /Weaver/
 *   F4: Emil   /Smith/  × Frieda /Miller/
 *   F5: Ingo   /Smith/  × Jutta  /Klein/
 *
 * The Klein×Weaver family carries the lowest f_id (F1) on purpose, so the
 * count-2 surnames head the natural row order: the top-N cap test thus genuinely
 * exercises the frequency ranking (which must put the count-3 Miller/Smith
 * ahead) rather than passing on row order alone.
 *
 * Surname marriage counts (each marriage contributes once per partner, only
 * when the surnames differ — no endogamy in this fixture):
 *   Miller → 3 (F2 husband, F3 husband, F4 wife)
 *   Smith  → 3 (F2 wife, F4 husband, F5 husband)
 *   Klein  → 2 (F1 husband, F5 wife)
 *   Weaver → 2 (F1 wife, F3 wife)
 *
 * The expected symmetric matrix (alphabetical label order — Klein, Miller,
 * Smith, Weaver):
 *
 *              Klein  Miller  Smith  Weaver
 *     Klein    0      0       1      1
 *     Miller   0      0       2      1
 *     Smith    1      2       0      0
 *     Weaver   1      1       0      0
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final class MarriageMatrixRepositoryIntegrationTest extends AbstractIntegrationTestCase
{
    private function repository(Tree $tree): MarriageMatrixRepository
    {
        return new MarriageMatrixRepository($tree);
    }

    /**
     * The top-N selection picks all four surnames in the fixture (every surname
     * appears in at least one marriage) and returns them alphabetically sorted
     * so the chord layout stays stable.
     */
    #[Test]
    public function surnameMarriageMatrixReturnsAlphabeticallySortedTopNLabels(): void
    {
        $tree   = $this->importFixtureTree('surname-marriage-matrix.ged');
        $result = $this->repository($tree)->surnameMarriageMatrix(8);

        self::assertSame(['Klein', 'Miller', 'Smith', 'Weaver'], $result->labels);
    }

    /**
     * Every off-diagonal cell mirrors its counterpart — the chord widget
     * consumes a symmetric matrix and the repository's counting rule (mirror
     * increment per marriage) guarantees it.
     */
    #[Test]
    public function surnameMarriageMatrixIsSymmetric(): void
    {
        $tree   = $this->importFixtureTree('surname-marriage-matrix.ged');
        $result = $this->repository($tree)->surnameMarriageMatrix(8);

        $matrix = $result->matrix;
        $n      = count($matrix);

        for ($i = 0; $i < $n; ++$i) {
            $rowI = $matrix[$i] ?? self::fail(sprintf('Matrix row %d missing', $i));

            for ($j = $i + 1; $j < $n; ++$j) {
                $rowJ  = $matrix[$j] ?? self::fail(sprintf('Matrix row %d missing', $j));
                $upper = $rowI[$j] ?? self::fail(sprintf('Matrix cell [%d][%d] missing', $i, $j));
                $lower = $rowJ[$i] ?? self::fail(sprintf('Matrix cell [%d][%d] missing', $j, $i));

                self::assertSame(
                    $upper,
                    $lower,
                    sprintf('Matrix asymmetric at [%d][%d] vs [%d][%d]', $i, $j, $j, $i),
                );
            }
        }
    }

    /**
     * Every off-diagonal pair holds exactly the marriage count the fixture
     * wires up. Diagonal cells stay zero — the fixture has no endogamous
     * (same-surname) marriages.
     */
    #[Test]
    public function surnameMarriageMatrixCountsEveryFixtureMarriage(): void
    {
        $tree   = $this->importFixtureTree('surname-marriage-matrix.ged');
        $result = $this->repository($tree)->surnameMarriageMatrix(8);

        // Labels resolve to indices Klein=0, Miller=1, Smith=2, Weaver=3.
        $matrix = $result->matrix;

        $row0 = $matrix[0] ?? self::fail('Matrix row 0 (Klein) missing');
        $row1 = $matrix[1] ?? self::fail('Matrix row 1 (Miller) missing');
        $row2 = $matrix[2] ?? self::fail('Matrix row 2 (Smith) missing');
        $row3 = $matrix[3] ?? self::fail('Matrix row 3 (Weaver) missing');

        // Diagonal: zero across the board (no endogamous marriages).
        PayloadNarrowing::assertValueAt(0, $row0, 0, 'Klein-Klein: no endogamy');
        PayloadNarrowing::assertValueAt(0, $row1, 1, 'Miller-Miller: no endogamy');
        PayloadNarrowing::assertValueAt(0, $row2, 2, 'Smith-Smith: no endogamy');
        PayloadNarrowing::assertValueAt(0, $row3, 3, 'Weaver-Weaver: no endogamy');

        // Off-diagonal counts (already symmetric):
        PayloadNarrowing::assertValueAt(2, $row1, 2, 'Miller × Smith = F2 + F4 = 2');
        PayloadNarrowing::assertValueAt(1, $row1, 3, 'Miller × Weaver = F3 = 1');
        PayloadNarrowing::assertValueAt(1, $row0, 3, 'Klein × Weaver = F1 = 1');
        PayloadNarrowing::assertValueAt(1, $row0, 2, 'Klein × Smith = F5 = 1');
        PayloadNarrowing::assertValueAt(0, $row1, 0, 'Klein × Miller: no fixture marriage');

        // Total mass of the matrix is 2 × (number of marriages) because
        // every off-diagonal marriage gets mirrored. Five marriages
        // × 2 mirrors = 10.
        $total = 0;

        foreach ($matrix as $row) {
            $total += array_sum($row);
        }

        self::assertSame(10, $total, 'Symmetric mirror counts five marriages as ten cells');
    }

    /**
     * Top-N truncation keeps the top-ranked surnames and drops the tail. With
     * `topN = 2` only the two surnames with the highest marriage involvement
     * (Miller=3, Smith=3) survive — the alphabetical display sort favours
     * Miller-then-Smith.
     *
     * The Klein×Weaver family carries the lowest f_id (F1), so the count-2
     * surnames Klein and Weaver head the natural row order. A regression that
     * dropped the frequency ranking in {@see TopNAggregator::rankKeys()} before
     * the cap would slice those two off the front instead of Miller/Smith and
     * fail this assertion.
     */
    #[Test]
    public function surnameMarriageMatrixHonoursTopNCap(): void
    {
        $tree   = $this->importFixtureTree('surname-marriage-matrix.ged');
        $result = $this->repository($tree)->surnameMarriageMatrix(2);

        // The surviving set must be EXACTLY the two highest-count surnames, in
        // the production's alphabetical order. This catches a dropped frequency
        // ranking: the Klein×Weaver family is @F1@, so the count-2 surnames
        // Klein and Weaver head the natural row order — without the count-first
        // ranking the cap would slice them off the front, yielding
        // ['Klein', 'Weaver'] and failing this exact-match assertion.
        self::assertSame(['Miller', 'Smith'], $result->labels);
        self::assertCount(2, $result->matrix);
        self::assertCount(2, $result->matrix[0]);
    }

    /**
     * A spouse carrying an alternate name form on the primary record — a `ROMN`
     * transliteration here, representative of the `FONE`/`_HEB`/`_AKA` family —
     * must contribute exactly one surname to the matrix. webtrees lists each name
     * form as a name of its own, so only the first name may count.
     *
     * The fixture marries Iwan /Roman/ (primary) — who also carries the `ROMN`
     * surname /Romanov/ — to Olga /Petrov/. The matrix must hold only the two
     * primary surnames Petrov and Roman; the romanised /Romanov/ must never
     * surface as a third surname, and the single marriage must contribute a
     * total mass of exactly two mirrored cells (not four).
     */
    #[Test]
    public function surnameMarriageMatrixCountsAlternateNameFormSpouseOnce(): void
    {
        $tree   = $this->importFixtureTree('surname-marriage-matrix-name-fanout.ged');
        $result = $this->repository($tree)->surnameMarriageMatrix(8);

        self::assertSame(['Petrov', 'Roman'], $result->labels);

        $total = 0;

        foreach ($result->matrix as $row) {
            $total += array_sum($row);
        }

        self::assertSame(2, $total, 'One marriage mirrors to two cells — the ROMN form must not double-count it');
    }

    /**
     * A spouse carrying two top-level `1 NAME` lines with different surnames must
     * still contribute exactly one surname. webtrees lists the names of every line,
     * so only the first name may count.
     *
     * The fixture marries Hans /Alpha/ — who also carries a second `1 NAME`
     * /Beta/ — to Olga /Gamma/. The matrix must hold only the primary surnames
     * Alpha and Gamma; /Beta/ must never surface as a third surname, and the
     * single marriage must contribute a total mass of exactly two mirrored cells.
     */
    #[Test]
    public function surnameMarriageMatrixCountsSpouseWithTwoNameLinesOnce(): void
    {
        $tree   = $this->importFixtureTree('surname-marriage-matrix-two-names.ged');
        $result = $this->repository($tree)->surnameMarriageMatrix(8);

        self::assertSame(['Alpha', 'Gamma'], $result->labels);

        $total = 0;

        foreach ($result->matrix as $row) {
            $total += array_sum($row);
        }

        self::assertSame(2, $total, 'One marriage mirrors to two cells — the second NAME line must not double-count it');
    }

    /**
     * `topN = 0` (and any non-positive value) short-circuits to an empty result
     * so the view layer can skip the chord-diagram card without rendering an
     * empty chart.
     */
    #[Test]
    public function surnameMarriageMatrixReturnsEmptyForNonPositiveTopN(): void
    {
        $tree   = $this->importFixtureTree('surname-marriage-matrix.ged');
        $result = $this->repository($tree)->surnameMarriageMatrix(0);

        self::assertSame([], $result->labels);
        self::assertSame([], $result->matrix);
    }

    /**
     * Equal-count surnames at the Top-N boundary are broken on the surname in
     * PHP byte order via the shared {@see TopNAggregator::rankKeys()}, never on
     * the database row order. The fixture has Zander (×2) plus the count-1 pair
     * Zulu (family @F1@, the lower f_id) and Alpha (family @F2@). At Top-2 the
     * tie between Zulu and Alpha decides the second slot: byte order keeps the
     * lower "Alpha" — yielding the alphabetical labels ['Alpha', 'Zander'] —
     * whereas a row-order tie-break would keep the f_id-first "Zulu" and produce
     * ['Zander', 'Zulu']. This pins the engine-independent tie-break across
     * SQLite (CI) and MySQL.
     */
    #[Test]
    public function surnameMarriageMatrixBreaksTopNTiesByByteOrderNotRowOrder(): void
    {
        $tree   = $this->importFixtureTree('surname-marriage-matrix-tiebreak.ged');
        $result = $this->repository($tree)->surnameMarriageMatrix(2);

        self::assertSame(['Alpha', 'Zander'], $result->labels);
        self::assertCount(2, $result->matrix);
    }

    /**
     * In the test's English (en-US) locale, the chord diagram joins the
     * spellings that webtrees merges. The three marriages of `surname-spellings.ged`
     * connect one Müller and one Smith node.
     */
    #[Test]
    public function surnameMarriageMatrixMergesTheSpellingsOfASurname(): void
    {
        $tree   = $this->importFixtureTree('surname-spellings.ged');
        $result = $this->repository($tree)->surnameMarriageMatrix(8);

        self::assertSame(['Müller', 'Smith'], $result->labels);
        self::assertSame([[0, 3], [3, 0]], $result->matrix);
    }

    /**
     * Under the English (en-US) locale, Muller and Müller become one surname,
     * so one marriage contributes exactly one cell on the diagonal.
     */
    #[Test]
    public function surnameMarriageMatrixCountsAMergedSurnameOnTheDiagonalOnce(): void
    {
        $tree   = $this->importFixtureTree('surname-marriage-matrix-merged-diagonal.ged');
        $result = $this->repository($tree)->surnameMarriageMatrix(8);

        self::assertSame(['Muller'], $result->labels);
        self::assertSame([[1]], $result->matrix);
    }

    /**
     * webtrees files a surname with a particle under the name behind the particle.
     */
    #[Test]
    public function surnameMarriageMatrixFilesASurnameWithoutItsParticle(): void
    {
        $tree = $this->importGedcomTree(
            'marriage-matrix-particle',
            "0 HEAD\n1 CHAR UTF-8\n"
            . "0 @H@ INDI\n1 NAME Hans /von Berg/\n1 SEX M\n1 FAMS @F@\n"
            . "0 @W@ INDI\n1 NAME Wilma /Alpha/\n1 SEX F\n1 FAMS @F@\n"
            . "0 @F@ FAM\n1 HUSB @H@\n1 WIFE @W@\n"
            . "0 TRLR\n",
        );

        self::assertSame(['Alpha', 'Berg'], $this->repository($tree)->surnameMarriageMatrix(8)->labels);
    }

    /**
     * A partner without a known surname cannot be paired, so the marriage counts
     * for neither side.
     *
     * @param string $husband The name of the husband
     * @param string $wife    The name of the wife
     */
    #[Test]
    #[DataProvider('unknownSurnameProvider')]
    public function surnameMarriageMatrixLeavesOutAPartnerWithoutAKnownSurname(string $husband, string $wife): void
    {
        $tree = $this->importGedcomTree(
            'marriage-matrix-unknown-surname',
            "0 HEAD\n1 CHAR UTF-8\n"
            . "0 @H@ INDI\n1 NAME {$husband}\n1 SEX M\n1 FAMS @F@\n"
            . "0 @W@ INDI\n1 NAME {$wife}\n1 SEX F\n1 FAMS @F@\n"
            . "0 @F@ FAM\n1 HUSB @H@\n1 WIFE @W@\n"
            . "0 TRLR\n",
        );

        self::assertSame([], $this->repository($tree)->surnameMarriageMatrix(8)->labels);
    }

    /**
     * The names of both partners, one of them without a surname. webtrees reads an
     * empty surname as unknown, a name without slashes as one without a surname and
     * a blank surname as a space.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function unknownSurnameProvider(): iterable
    {
        yield 'the husband with an empty surname' => ['Hans //', 'Wilma /Alpha/'];
        yield 'the wife with an empty surname' => ['Hans /Alpha/', 'Wilma //'];
        yield 'the husband without a surname' => ['Hans', 'Wilma /Alpha/'];
        yield 'the wife without a surname' => ['Hans /Alpha/', 'Wilma'];
        yield 'the husband with a blank surname' => ['Hans / /', 'Wilma /Alpha/'];
        yield 'the wife with a blank surname' => ['Hans /Alpha/', 'Wilma / /'];
    }

    /**
     * A partner that waits for approval brings no family in, also for an editor, who
     * sees the change on the page of the family.
     *
     * @param string $accepted The link to the partner in the accepted record
     * @param string $pending  The link to the partner that waits for approval
     */
    #[Test]
    #[DataProvider('pendingPartnerProvider')]
    public function surnameMarriageMatrixLeavesOutAPartnerAwaitingApproval(string $accepted, string $pending): void
    {
        $family = "0 @F@ FAM\n" . $accepted;
        $tree   = $this->importGedcomTree(
            'marriage-matrix-pending-partner',
            "0 HEAD\n1 CHAR UTF-8\n"
            . "0 @H@ INDI\n1 NAME Hans /Alpha/\n1 SEX M\n1 FAMS @F@\n"
            . "0 @W@ INDI\n1 NAME Wilma /Beta/\n1 SEX F\n1 FAMS @F@\n"
            . $family . "\n"
            . "0 TRLR\n",
        );

        $this->loginAsEditor($tree);
        $this->addPendingChange($tree, 'F', $family, $family . "\n" . $pending);
        Registry::cache(new CacheFactory());

        $record = Registry::familyFactory()->make('F', $tree);

        self::assertSame(['H', 'W'], [$record?->husband()?->xref(), $record?->wife()?->xref()]);
        self::assertSame([], $this->repository($tree)->surnameMarriageMatrix(8)->labels);
    }

    /**
     * The link to the accepted partner and the one that waits for approval.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function pendingPartnerProvider(): iterable
    {
        yield 'the husband' => ['1 WIFE @W@', '1 HUSB @H@'];
        yield 'the wife' => ['1 HUSB @H@', '1 WIFE @W@'];
    }

    /**
     * A partner or a name that an editor removed still counts until the change is
     * approved, as webtrees shows it on the page of the family.
     *
     * @param string $xref The XREF of the changed record
     * @param string $line The removed line
     */
    #[Test]
    #[DataProvider('removedLineProvider')]
    public function surnameMarriageMatrixKeepsALineAwaitingDeletion(string $xref, string $line): void
    {
        $records = [
            'H' => "0 @H@ INDI\n1 NAME Hans /Alpha/\n1 SEX M\n1 FAMS @F@",
            'W' => "0 @W@ INDI\n1 NAME Wilma /Beta/\n1 SEX F\n1 FAMS @F@",
            'F' => "0 @F@ FAM\n1 HUSB @H@\n1 WIFE @W@",
        ];

        $tree = $this->importGedcomTree(
            'marriage-matrix-removed-line',
            "0 HEAD\n1 CHAR UTF-8\n" . implode("\n", $records) . "\n0 TRLR\n",
        );

        $accepted = $records[$xref] ?? '';
        $pending  = str_replace("\n" . $line, '', $accepted, $removed);

        self::assertSame(1, $removed, 'precondition: the record holds the line');

        $this->loginAsEditor($tree);
        $this->addPendingChange($tree, $xref, $accepted, $pending);
        Registry::cache(new CacheFactory());

        self::assertSame(['Alpha', 'Beta'], $this->repository($tree)->surnameMarriageMatrix(8)->labels);
    }

    /**
     * The link to each partner and the name of one, with the record that holds it.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function removedLineProvider(): iterable
    {
        yield 'the husband' => ['F', '1 HUSB @H@'];
        yield 'the wife' => ['F', '1 WIFE @W@'];
        yield 'the name of a partner' => ['H', '1 NAME Hans /Alpha/'];
    }

    /**
     * A visitor sees the marriages whose family and partners webtrees shows, and so
     * does a member, who may read the name of a hidden person. The manager sees
     * every one of them.
     *
     * @param array<string, string> $replacements The restricted text by the text it replaces
     */
    #[Test]
    #[DataProvider('hiddenMarriageProvider')]
    public function surnameMarriageMatrixLeavesOutAMarriageTheViewerMayNotSee(array $replacements): void
    {
        $person = static fn (string $xref, string $name, string $sex, string $family): string => "0 @{$xref}@ INDI\n1 NAME {$name}\n1 SEX {$sex}\n"
            . "1 BIRT\n2 DATE 1801\n1 DEAT\n2 DATE 1880\n1 FAMS @{$family}@\n";

        $tree = $this->importGedcomTree('marriage-matrix-privacy', strtr(
            "0 HEAD\n1 CHAR UTF-8\n"
            . $person('H1', 'Hans /Alpha/', 'M', 'F1')
            . $person('W1', 'Wilma /Beta/', 'F', 'F1')
            . $person('H2', 'Heinz /Gamma/', 'M', 'F2')
            . $person('W2', 'Waltraud /Delta/', 'F', 'F2')
            . "0 @F1@ FAM\n1 HUSB @H1@\n1 WIFE @W1@\n"
            . "0 @F2@ FAM\n1 HUSB @H2@\n1 WIFE @W2@\n"
            . "0 TRLR\n",
            $replacements,
        ));

        self::assertSame(['Alpha', 'Beta', 'Delta', 'Gamma'], $this->repository($tree)->surnameMarriageMatrix(8)->labels);

        Auth::logout();

        $result = $this->repository($tree)->surnameMarriageMatrix(8);

        self::assertSame(['Delta', 'Gamma'], $result->labels);
        self::assertSame([[0, 1], [1, 0]], $result->matrix);

        $this->loginAsMember($tree);

        self::assertSame(['Delta', 'Gamma'], $this->repository($tree)->surnameMarriageMatrix(8)->labels);
    }

    /**
     * The restrictions that hide the marriage of `F1`. A family with a rule of its
     * own stays visible when one of its members is hidden.
     *
     * @return array<string, array{array<string, string>}>
     */
    public static function hiddenMarriageProvider(): array
    {
        $family = "0 @F1@ FAM\n";

        return [
            'the family'  => [[$family => $family . "1 RESN confidential\n"]],
            'the husband' => [[
                $family                 => $family . "1 RESN none\n",
                "1 NAME Hans /Alpha/\n" => "1 NAME Hans /Alpha/\n1 RESN confidential\n",
            ]],
            'the wife' => [[
                $family                 => $family . "1 RESN none\n",
                "1 NAME Wilma /Beta/\n" => "1 NAME Wilma /Beta/\n1 RESN confidential\n",
            ]],
            'the link to the husband' => [["1 HUSB @H1@\n" => "1 HUSB @H1@\n2 RESN confidential\n"]],
            'the link to the wife'    => [["1 WIFE @W1@\n" => "1 WIFE @W1@\n2 RESN confidential\n"]],
        ];
    }

    /**
     * The first name of a person files the marriage, also when webtrees prefers a
     * later name in the script of the page language.
     */
    #[Test]
    public function surnameMarriageMatrixFilesAMarriageUnderTheFirstName(): void
    {
        $tree = $this->importGedcomTree(
            'marriage-matrix-first-name',
            "0 HEAD\n1 CHAR UTF-8\n"
            . "0 @H1@ INDI\n1 NAME Иван /Роман/\n1 NAME Iwan /Roman/\n1 SEX M\n1 FAMS @F1@\n"
            . "0 @W1@ INDI\n1 NAME Wilma /Alpha/\n1 SEX F\n1 FAMS @F1@\n"
            . "0 @F1@ FAM\n1 HUSB @H1@\n1 WIFE @W1@\n1 MARR Y\n"
            . "0 TRLR\n",
        );

        self::assertSame(['Alpha', 'Роман'], (new MarriageMatrixRepository($tree))->surnameMarriageMatrix(10)->labels);
    }
}
