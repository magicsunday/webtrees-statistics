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
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Tree;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\RowCast;

use function array_slice;
use function explode;
use function preg_match;
use function preg_match_all;
use function str_contains;
use function str_starts_with;

/**
 * The child-family links of one tree that name no birth family, read once per
 * request.
 *
 * The link table holds the family of a child but neither the pedigree type nor
 * the status of the link, and it holds the family that an event such as an
 * adoption names as well, so the links are read from the record text. A link
 * names a birth family when its pedigree is birth or missing and its status is
 * not disproven. A birth event names a birth family, any other event does not. A
 * statement that webtrees hides from the viewer changes nothing, because a number
 * on a card would give it away. The container hands one instance to every
 * repository that receives it.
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
     * The birth links that the viewer may not see, of each child with a link
     * that does not count. Filled together with the links.
     *
     * @var array<array-key, array<array-key, true>>
     */
    private array $hiddenBirths = [];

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
     * Only the records with a pedigree, a status or a family below an event are
     * loaded. A child that names the same family twice keeps it when one of the
     * two links counts.
     *
     * @return array<array-key, array<array-key, true>>
     */
    public function links(): array
    {
        if ($this->links === null) {
            $this->links = [];

            foreach (TreeScope::individualGedcomRows($this->tree, ["%\n2 PEDI %", "%\n2 STAT %", "%\n2 FAMC @%"]) as $row) {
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
     * Whether the link names a birth family that webtrees hides from the viewer
     * while the viewer sees another family of the child that does not count. A
     * reader that names parents skips such a link, because the hidden family
     * would take the place of the visible one. A count keeps it.
     *
     * @param string $child  The XREF of the child
     * @param string $family The XREF of the family
     */
    public function isHiddenBirth(string $child, string $family): bool
    {
        $this->links();

        return isset($this->hiddenBirths[$child][$family]);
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
     * The families that a child names without a birth link, as far as the viewer
     * may see the statement.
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

        foreach (array_slice(explode("\n1 ", $gedcom), 1) as $text) {
            $isLink = str_starts_with($text, 'FAMC ');

            if (!$isLink && !str_contains($text, "\n2 FAMC @")) {
                continue;
            }

            $fact     = new Fact('1 ' . $text, $record, '');
            $families = $isLink ? [self::family($fact)] : self::eventFamilies($text);
            $isBirth  = $isLink ? self::isBirth($fact) : ($fact->tag() === 'INDI:BIRT');

            foreach ($families as $family) {
                if ($family === null) {
                    continue;
                }

                if ($isBirth) {
                    $birth[$family][] = $fact;
                } else {
                    $nonBirth[$family][] = $fact;
                }
            }
        }

        // The checks of the host cost queries, so they run only for a child with
        // a statement that can change a count.
        if (
            ($nonBirth === [])
            || (Registry::individualFactory()->make($child, $this->tree, $gedcom)?->canShow() !== true)
        ) {
            return [];
        }

        $excluded = [];

        foreach ($nonBirth as $family => $facts) {
            if (
                self::isAnyVisible($facts)
                && !self::isAnyVisible($birth[$family] ?? [])
                && $this->showsFamily((string) $family)
            ) {
                $excluded[$family] = true;
            }
        }

        if ($excluded === []) {
            return [];
        }

        foreach ($birth as $family => $facts) {
            if (!self::isAnyVisible($facts) || !$this->showsFamily((string) $family)) {
                $this->hiddenBirths[$child][$family] = true;
            }
        }

        return $excluded;
    }

    /**
     * Whether the viewer may see at least one of the facts.
     *
     * @param list<Fact> $facts The facts of a child that name one family
     */
    private static function isAnyVisible(array $facts): bool
    {
        foreach ($facts as $fact) {
            if ($fact->canShow()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether webtrees shows the viewer that a child belongs to the family. It
     * does so for a hidden family as well when the tree shows private
     * relationships.
     *
     * @param string $family The XREF of the family
     */
    private function showsFamily(string $family): bool
    {
        return ($this->tree->getPreference('SHOW_PRIVATE_RELATIONSHIPS') === '1')
            || (Registry::familyFactory()->make($family, $this->tree)?->canShow() === true);
    }

    /**
     * The families that an event of a child names.
     *
     * @param string $text The record text of the event
     *
     * @return list<string>
     */
    private static function eventFamilies(string $text): array
    {
        preg_match_all('/\n2 FAMC @(' . Gedcom::REGEX_XREF . ')@/', $text, $matches);

        return $matches[1];
    }
}
