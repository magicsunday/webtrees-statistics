<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Support\Database;

use Fisharebest\Webtrees\Auth;
use Fisharebest\Webtrees\Elements\ChildLinkageStatus;
use Fisharebest\Webtrees\Elements\PedigreeLinkageType;
use Fisharebest\Webtrees\Fact;
use Fisharebest\Webtrees\Family;
use Fisharebest\Webtrees\Gedcom;
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Tree;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\RowCast;

use function array_keys;
use function array_slice;
use function explode;
use function mb_strtolower;
use function preg_match_all;
use function sprintf;
use function str_contains;
use function str_starts_with;
use function strcasecmp;
use function strstr;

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
 * repository that receives it. {@see excludes()} answers for the record of one
 * child instead.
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
     * Only the records with a pedigree, a status or a family below an event are
     * loaded. A child that names the same family twice keeps it when one of the
     * two links counts and the viewer may see it, in whatever letter case it writes
     * them.
     *
     * @return array<array-key, array<array-key, true>> The families that do not count, keyed by child
     */
    public function links(): array
    {
        if ($this->links === null) {
            $this->links = [];

            foreach (TreeScope::individualGedcomRows($this->tree, ["%\n2 PEDI %", "%\n2 STAT %", "%\n2 FAMC @%"]) as $row) {
                $child    = RowCast::string($row, 'xref');
                $families = self::nonBirthFamilies($this->tree, $child, RowCast::string($row, 'gedcom'));

                if ($families !== []) {
                    $this->links[$child] = $families;
                }
            }
        }

        return $this->links;
    }

    /**
     * Whether the link of the child to the family does not name a birth family. The
     * child may write the pointer in another letter case than the record of the family.
     *
     * @param string $child  The XREF of the child
     * @param string $family The XREF of the family
     *
     * @return bool True when the link does not count
     */
    public function contains(string $child, string $family): bool
    {
        return self::names($this->links()[$child] ?? [], $family);
    }

    /**
     * Whether the record of the child, as the viewer sees it, names the family
     * without a birth link. A change that awaits approval counts for a viewer who
     * sees it, unlike in {@see links()}. The deletion of a family also takes the
     * links out of the records of its children, so the accepted record answers for a
     * family that awaits deletion.
     *
     * @param Individual $child  The child
     * @param Family     $family The family
     *
     * @return bool True when the link does not count
     */
    public static function excludes(Individual $child, Family $family): bool
    {
        // For this access level the host returns the accepted record as it is.
        $gedcom = $family->isPendingDeletion()
            ? $child->privatizeGedcom(Auth::PRIV_HIDE)
            : $child->gedcom();

        return self::names(
            self::nonBirthFamilies($child->tree(), $child->xref(), $gedcom, $family),
            $family->xref(),
        );
    }

    /**
     * The families that a fact of a child names. A `FAMC` link names one with its
     * value, an event names them on the level below.
     *
     * @param Fact $fact The link or the event of a child
     *
     * @return list<string>
     */
    public static function families(Fact $fact): array
    {
        $pattern = ($fact->tag() === 'INDI:FAMC') ? '/^1 FAMC @(%s)@$/m' : '/^2 FAMC @(%s)@/m';

        preg_match_all(sprintf($pattern, Gedcom::REGEX_XREF), $fact->gedcom(), $matches);

        return $matches[1];
    }

    /**
     * Whether a fact names a birth family. The one of a birth event is a birth
     * family, the one of any other event is not. The host reads the values of a
     * link in its canonical spelling, so the letter case of an import does not
     * matter.
     *
     * @param Fact $fact The link or the event of a child
     *
     * @return bool True for a birth family
     */
    public static function isBirth(Fact $fact): bool
    {
        if ($fact->tag() !== 'INDI:FAMC') {
            return $fact->tag() === 'INDI:BIRT';
        }

        $pedigree = $fact->attribute('PEDI');

        if (
            ($pedigree !== '')
            && ($pedigree !== PedigreeLinkageType::VALUE_BIRTH)
        ) {
            return false;
        }

        return $fact->attribute('STAT') !== ChildLinkageStatus::VALUE_DISPROVEN;
    }

    /**
     * Whether a set of families holds the one with the XREF, in any letter case.
     *
     * @param array<array-key, true> $families The set of XREFs
     * @param string                 $family   The XREF to look for
     *
     * @return bool True when the set holds it
     */
    private static function names(array $families, string $family): bool
    {
        foreach (array_keys($families) as $named) {
            if (strcasecmp((string) $named, $family) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * The families that a child names without a birth link, as far as the viewer
     * may see the statement.
     *
     * @param Tree        $tree   The tree of the child
     * @param string      $child  The XREF of the child
     * @param string      $gedcom The record text of the child
     * @param Family|null $loaded A family that the caller has loaded
     *
     * @return array<array-key, true>
     */
    private static function nonBirthFamilies(
        Tree $tree,
        string $child,
        string $gedcom,
        ?Family $loaded = null,
    ): array {
        $record   = new Individual($child, '', null, $tree);
        $birth    = [];
        $nonBirth = [];

        foreach (array_slice(explode("\n1 ", $gedcom), 1) as $text) {
            if (
                !str_starts_with($text, 'FAMC ')
                && !str_contains($text, "\n2 FAMC @")
            ) {
                continue;
            }

            $fact    = new Fact('1 ' . $text, $record, '');
            $isBirth = self::isBirth($fact);

            foreach (self::families($fact) as $family) {
                if ($isBirth) {
                    $birth[mb_strtolower($family)][] = $fact;
                } else {
                    $nonBirth[$family][] = $fact;
                }
            }
        }

        $excluded = [];

        foreach ($nonBirth as $family => $facts) {
            if (
                self::isAnyVisible($facts)
                && !self::isAnyVisible($birth[mb_strtolower((string) $family)] ?? [])
                && self::showsFamily($tree, (string) $family, $loaded)
            ) {
                $excluded[$family] = true;
            }
        }

        // The check of the record costs queries, so it runs only for a child with a
        // link to leave out.
        if (
            ($excluded === [])
            || (Registry::individualFactory()->make($child, $tree, $gedcom)?->canShow() !== true)
        ) {
            return [];
        }

        return $excluded;
    }

    /**
     * Whether the viewer may see at least one of the facts.
     *
     * @param list<Fact> $facts The facts of a child that name one family
     *
     * @return bool True when one of them is visible
     */
    private static function isAnyVisible(array $facts): bool
    {
        foreach ($facts as $fact) {
            // The host loads the family of a link and all its members for the
            // check, but the family does not decide it. The pointer is left out.
            if ($fact->tag() === 'INDI:FAMC') {
                $fact = new Fact('1 FAMC' . strstr($fact->gedcom(), "\n"), $fact->record(), '');
            }

            if ($fact->canShow()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether webtrees shows the viewer that a child belongs to the family. It
     * does so for a hidden family as well when the tree shows private
     * relationships. The database may tell the letter cases of an XREF apart, so a
     * family that the caller has loaded is not looked up in the spelling of the child.
     *
     * @param Tree        $tree   The tree of the family
     * @param string      $family The XREF of the family as the child writes it
     * @param Family|null $loaded A family that the caller has loaded
     *
     * @return bool True when the relation is shown
     */
    private static function showsFamily(Tree $tree, string $family, ?Family $loaded): bool
    {
        if ($tree->getPreference('SHOW_PRIVATE_RELATIONSHIPS') === '1') {
            return true;
        }

        $record = (strcasecmp($loaded?->xref() ?? '', $family) === 0)
            ? $loaded
            : Registry::familyFactory()->make($family, $tree);

        return $record?->canShow() === true;
    }
}
