<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Support\Database;

use Fisharebest\Webtrees\Elements\ChildLinkageStatus;
use Fisharebest\Webtrees\Elements\PedigreeLinkageType;
use Fisharebest\Webtrees\Fact;
use Fisharebest\Webtrees\Gedcom;
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Tree;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\RowCast;

use function array_diff_key;
use function explode;
use function preg_match;
use function str_starts_with;

/**
 * The child-family links of one tree that name no birth family, read once per
 * request.
 *
 * The link table holds the family of a child but neither the pedigree type nor
 * the status of the link, so both are read from the record text. A link names a
 * birth family when its pedigree is birth or missing and its status is not
 * disproven. The container hands one instance to every repository that receives
 * it.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final class NonBirthLinks
{
    /**
     * The families of each child that do not count, or null before the first read.
     *
     * @var array<array-key, array<array-key, true>>|null
     */
    private ?array $links = null;

    /**
     * @param Tree $tree The tree whose links are read
     */
    public function __construct(
        private readonly Tree $tree,
    ) {
    }

    /**
     * The links that name no birth family, as a set of family XREFs per child.
     * PHP stores integer-like XREF keys as integers.
     *
     * Only the records with a pedigree or a status line are loaded. A child that
     * names the same family twice keeps it when one of the two links counts.
     *
     * @return array<array-key, array<array-key, true>>
     */
    public function links(): array
    {
        if ($this->links === null) {
            $this->links = [];

            foreach (TreeScope::individualGedcomRows($this->tree, ["%\n2 PEDI %", "%\n2 STAT %"]) as $row) {
                $child    = RowCast::string($row, 'xref');
                $families = $this->nonBirthFamilies($child, RowCast::string($row, 'gedcom'));

                if ($families !== []) {
                    $this->links[$child] = $families;
                }
            }
        }

        return $this->links;
    }

    /**
     * Whether the link of the child to the family does not name a birth family.
     *
     * @param string $child  The XREF of the child
     * @param string $family The XREF of the family
     */
    public function contains(string $child, string $family): bool
    {
        return isset($this->links()[$child][$family]);
    }

    /**
     * The family that a `FAMC` fact names, or null when its value is no pointer.
     *
     * @param Fact $fact The link of a child to a family
     */
    public static function family(Fact $fact): ?string
    {
        if (preg_match('/^@(' . Gedcom::REGEX_XREF . ')@$/', $fact->value(), $match) === 1) {
            return $match[1];
        }

        return null;
    }

    /**
     * Whether a `FAMC` fact names a birth family. The host reads both values in
     * its canonical spelling, so the letter case of an import does not matter.
     *
     * @param Fact $fact The link of a child to a family
     */
    public static function isBirth(Fact $fact): bool
    {
        $pedigree = $fact->attribute('PEDI');

        if (($pedigree !== '') && ($pedigree !== PedigreeLinkageType::VALUE_BIRTH)) {
            return false;
        }

        return $fact->attribute('STAT') !== ChildLinkageStatus::VALUE_DISPROVEN;
    }

    /**
     * The families of one child that only links without birth name.
     *
     * @param string $child  The XREF of the child
     * @param string $gedcom The record text of the child
     *
     * @return array<array-key, true>
     */
    private function nonBirthFamilies(string $child, string $gedcom): array
    {
        $record   = new Individual($child, '', null, $this->tree);
        $birth    = [];
        $nonBirth = [];

        foreach (explode("\n1 ", $gedcom) as $text) {
            if (!str_starts_with($text, 'FAMC ')) {
                continue;
            }

            $fact   = new Fact('1 ' . $text, $record, '');
            $family = self::family($fact);

            if ($family === null) {
                continue;
            }

            if (self::isBirth($fact)) {
                $birth[$family] = true;
            } else {
                $nonBirth[$family] = true;
            }
        }

        return array_diff_key($nonBirth, $birth);
    }
}
