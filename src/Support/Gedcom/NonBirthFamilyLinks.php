<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Support\Gedcom;

use Fisharebest\Webtrees\Elements\PedigreeLinkageType;
use Fisharebest\Webtrees\Fact;
use Fisharebest\Webtrees\Gedcom;
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Tree;
use MagicSunday\Webtrees\Statistic\Support\Database\TreeScope;

use function array_diff_key;
use function preg_match;
use function preg_split;
use function str_starts_with;

/**
 * Identifies explicitly non-birth child-family links in committed GEDCOM.
 *
 * The link table contains family pointers but not their PEDI attributes. Only
 * records that could name a pedigree are read here; an omitted PEDI is birth.
 */
final readonly class NonBirthFamilyLinks
{
    /** Prevent instantiation; this helper holds no state. */
    private function __construct()
    {
    }

    /**
     * Get child and family XREF pairs to exclude from biological statistics.
     *
     * @return array<array-key, array<array-key, true>> Child XREF to a set of family XREFs
     */
    public static function forTree(Tree $tree): array
    {
        $links = [];

        foreach (TreeScope::individualGedcomRows($tree, ["%\n2 PEDI%"]) as $row) {
            $child = RowCast::string($row, 'xref');

            if ($child === '') {
                continue;
            }

            $nonBirthFamilies = self::nonBirthFamilies($tree, $child, RowCast::string($row, 'gedcom'));

            if ($nonBirthFamilies !== []) {
                $links[$child] = $nonBirthFamilies;
            }
        }

        return $links;
    }

    /**
     * Read the pedigree from the same FAMC fact as the pointer. The host
     * canonicalises mixed-case PEDI values. No record factory, pending edit or
     * viewer-dependent fact filter is consulted by this committed-data scan.
     *
     * @return array<array-key, true> Family XREF set
     */
    private static function nonBirthFamilies(Tree $tree, string $child, string $gedcom): array
    {
        $record   = new Individual($child, '', null, $tree);
        $birth    = [];
        $nonBirth = [];

        // Match the host's level-one fact boundaries without resolving targets.
        foreach (preg_split('/\n(?=1)/', $gedcom) ?: [] as $factText) {
            if (!str_starts_with($factText, '1 FAMC ')) {
                continue;
            }

            $fact = new Fact($factText, $record, '');

            if (preg_match('/^@(' . Gedcom::REGEX_XREF . ')@$/', $fact->value(), $match) !== 1) {
                continue;
            }

            $pedigree = $fact->attribute('PEDI');

            if (($pedigree === '') || ($pedigree === PedigreeLinkageType::VALUE_BIRTH)) {
                $birth[$match[1]] = true;
            } else {
                $nonBirth[$match[1]] = true;
            }
        }

        // If a record repeats a link, one eligible birth link is sufficient.
        return array_diff_key($nonBirth, $birth);
    }
}
