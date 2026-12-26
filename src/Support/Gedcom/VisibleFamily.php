<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Support\Gedcom;

use Fisharebest\Webtrees\Auth;
use Fisharebest\Webtrees\Contracts\UserInterface;
use Fisharebest\Webtrees\Factories\CacheFactory;
use Fisharebest\Webtrees\Family;
use Fisharebest\Webtrees\Gedcom;
use Fisharebest\Webtrees\GedcomRecord;
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Tree;
use InvalidArgumentException;
use MagicSunday\Webtrees\Statistic\Support\Database\ChunkedWhereIn;
use MagicSunday\Webtrees\Statistic\Support\Database\TreeScope;

use function array_chunk;
use function array_keys;
use function array_map;
use function array_merge;
use function array_values;
use function preg_match;
use function preg_match_all;
use function preg_quote;
use function strval;

/**
 * The privacy decisions about families and about the links between families and
 * people, for the current viewer. A family record is decided by the host. A link
 * that carries a restriction the viewer does not pass is hidden here whatever the
 * tree preference for private relationships says.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final readonly class VisibleFamily
{
    /**
     * Number of records, such as couples, children or people, that a caller checks
     * within one {@see withinScope()} call. It bounds the records that stay in memory at once,
     * except for a viewer to whom relationship privacy applies.
     */
    public const int CHUNK_SIZE = 250;

    /**
     * Prevent instantiation, this is a static-only utility.
     */
    private function __construct()
    {
    }

    /**
     * Run a lookup with a record cache of its own and restore the cache of the
     * request afterwards. The host keeps every record that it resolves, together
     * with the members of a family, in the cache of the request, so resolving the
     * families of a large tree there exhausts the memory limit.
     *
     * A viewer to whom relationship privacy applies runs the lookup in the cache of
     * the request, because the host compares the records of that rule by object
     * identity and a record of another cache is a different object.
     *
     * @template T
     *
     * @param Tree          $tree   The tree the lookup reads
     * @param callable(): T $lookup The lookup to run
     *
     * @return T The result of the lookup
     */
    public static function withinScope(Tree $tree, callable $lookup)
    {
        if (self::usesRelationshipPrivacy($tree)) {
            return $lookup();
        }

        $requestCache = Registry::cache();

        Registry::cache(new CacheFactory());

        try {
            return $lookup();
        } finally {
            Registry::cache($requestCache);
        }
    }

    /**
     * Whether the host limits what the current viewer sees by the relationship to
     * the own record. It does so only when the tree hides living people, the viewer
     * is below a manager and the account has a linked record and a path length.
     *
     * @param Tree $tree The tree
     *
     * @return bool True when the relationship rule applies to the viewer
     */
    private static function usesRelationshipPrivacy(Tree $tree): bool
    {
        if (!(bool) $tree->getPreference('HIDE_LIVE_PEOPLE') || Auth::isManager($tree)) {
            return false;
        }

        return ($tree->getUserPreference(Auth::user(), UserInterface::PREF_TREE_ACCOUNT_XREF) !== '')
            && ((int) $tree->getUserPreference(Auth::user(), UserInterface::PREF_TREE_PATH_LENGTH) > 0);
    }

    /**
     * Read the distinct member pointers in a block of stored family records,
     * with one individuals query per ChunkedWhereIn slice. A host that skips
     * cached members can reuse the rows found here when creating each family.
     * It may still query for a pointer added by a pending change or one without
     * an individuals row. A host that does not skip cached members still makes
     * its per-family queries, so the preload adds the slice queries without
     * saving those reads.
     *
     * @param Tree         $tree     The tree the families belong to
     * @param list<string> $families The raw `f_gedcom` texts of the families
     */
    public static function preloadMembers(Tree $tree, array $families): void
    {
        $xrefs = [];

        foreach ($families as $gedcom) {
            preg_match_all('/\n1 (?:HUSB|WIFE|CHIL) @(' . Gedcom::REGEX_XREF . ')@/', $gedcom, $match);

            foreach ($match[1] as $xref) {
                $xrefs[$xref] = true;
            }
        }

        if ($xrefs === []) {
            return;
        }

        $mapper = Registry::individualFactory()->mapper($tree);

        $rows = ChunkedWhereIn::get(
            TreeScope::table($tree, 'individuals'),
            'i_id',
            array_map(strval(...), array_keys($xrefs)),
        );

        foreach ($rows as $row) {
            try {
                $mapper($row);
            } catch (InvalidArgumentException) {
                // The host builds the members with the family, so collect() leaves it out.
            }
        }
    }

    /**
     * The family of a row, or null when the viewer may not see the record.
     *
     * @param Tree   $tree   The tree the family belongs to
     * @param string $xref   The XREF of the family
     * @param string $gedcom The raw `f_gedcom` text of the row
     *
     * @return Family|null The family that the viewer may see
     */
    public static function find(Tree $tree, string $xref, string $gedcom): ?Family
    {
        $family = Registry::familyFactory()->make($xref, $tree, $gedcom);

        return (($family instanceof Family) && $family->canShow()) ? $family : null;
    }

    /**
     * Look up a value for each of the given families that the viewer may see. The
     * families are read and resolved in blocks of {@see CHUNK_SIZE}, each with its
     * members read together, see {@see preloadMembers()}, and in the record cache
     * that {@see withinScope()} chooses. The lookup checks the links itself and
     * returns null for a family that gives no value. The host reads relatives for
     * the visibility checks, so a family gives no value either when its own text, the
     * one of a member or the one of a record that these checks need is malformed.
     *
     * @template T
     *
     * @param Tree                       $tree   The tree the families belong to
     * @param list<string>               $xrefs  The XREFs of the families
     * @param callable(Family): (T|null) $lookup The lookup for one family
     *
     * @return list<T> The values in the order of the XREFs
     */
    public static function collect(Tree $tree, array $xrefs, callable $lookup): array
    {
        $chunks = [];

        foreach (array_chunk($xrefs, self::CHUNK_SIZE) as $chunk) {
            $gedcoms = [];

            foreach (TreeScope::table($tree, 'families')->whereIn('f_id', $chunk)->select(['f_id', 'f_gedcom'])->get() as $row) {
                $gedcoms[RowCast::string($row, 'f_id')] = RowCast::string($row, 'f_gedcom');
            }

            $chunks[] = self::withinScope(
                $tree,
                static function () use ($tree, $chunk, $gedcoms, $lookup): array {
                    self::preloadMembers($tree, array_values($gedcoms));

                    $values = [];

                    foreach ($chunk as $xref) {
                        try {
                            $family = self::find($tree, $xref, $gedcoms[$xref] ?? '');
                            $value  = ($family instanceof Family) ? $lookup($family) : null;
                        } catch (InvalidArgumentException) {
                            continue;
                        }

                        if ($value !== null) {
                            $values[] = $value;
                        }
                    }

                    return $values;
                },
            );
        }

        return array_merge(...$chunks);
    }

    /**
     * Whether the viewer may see a person as a spouse of a family. Neither the
     * spouse link of the family nor the family link of the person is restricted.
     *
     * @param Family $family The family
     * @param string $tag    `HUSB` or `WIFE`
     * @param string $xref   The XREF of the spouse
     *
     * @return bool True when no restriction hides the relation
     */
    public static function showsSpouse(Family $family, string $tag, string $xref): bool
    {
        return self::showsRelation($family, $tag, $xref, 'FAMS');
    }

    /**
     * One spouse of a visible family, or null when the family names none or the
     * viewer may not see the person or the link to the person.
     *
     * @param Family $family The family
     * @param string $tag    `HUSB` or `WIFE`
     *
     * @return Individual|null The person
     */
    public static function spouse(Family $family, string $tag): ?Individual
    {
        $spouse = ($tag === 'HUSB') ? $family->husband() : $family->wife();

        // The host hands out a hidden person of a visible family as well.
        return ($spouse instanceof Individual)
            && $spouse->canShow()
            && self::showsSpouse($family, $tag, $spouse->xref())
                ? $spouse
                : null;
    }

    /**
     * Whether the viewer may see a person as a child of a family. Neither the child
     * link of the family nor the family link of the person is restricted, and the
     * viewer may see at least one statement that names the relation. An adoption or
     * a birth can name the family as well, and it can be the only one that does.
     *
     * @param Family $family The family
     * @param string $xref   The XREF of the child
     *
     * @return bool True when no restriction hides the relation and a visible
     *              statement names it
     */
    public static function showsChild(Family $family, string $xref): bool
    {
        if (!self::showsRelation($family, 'CHIL', $xref, 'FAMC')) {
            return false;
        }

        if (self::statesLink($family, 'CHIL', $xref)) {
            return true;
        }

        $individual = Registry::individualFactory()->make($xref, $family->tree());

        return ($individual instanceof Individual) && self::statesLink($individual, 'FAMC', $family->xref());
    }

    /**
     * The children that the family names and that the viewer may see as its children,
     * see {@see showsChild()}. The child links of the family are read once for all of
     * them. A child without a record in the tree is among them. The pointers are read
     * as they are written, as the host reads them.
     *
     * @param Family $family The family
     *
     * @return array<array-key, Individual|null> The children by XREF, null for one without a record
     */
    public static function children(Family $family): array
    {
        $children = [];

        foreach ($family->facts(['CHIL'], ignore_deleted: !$family->isPendingDeletion()) as $link) {
            if (preg_match('/^@(' . Gedcom::REGEX_XREF . ')@/', $link->value(), $match) !== 1) {
                continue;
            }

            $child = Registry::individualFactory()->make($match[1], $family->tree());

            if (
                (!$child instanceof Individual)
                || ($child->canShow() && self::showsLink($child, 'FAMC', $family->xref()))
            ) {
                $children[$child?->xref() ?? $match[1]] = $child;
            }
        }

        return $children;
    }

    /**
     * The families that a person belongs to as a spouse, as far as the viewer may
     * see the person, the family and the link between them.
     *
     * @param Tree   $tree        The tree the person belongs to
     * @param string $xref        The XREF of the person
     * @param bool   $withRemoved Whether a family counts whose link awaits deletion,
     *                            as webtrees lists it
     *
     * @return list<Family> The families
     */
    public static function ofSpouse(
        Tree $tree,
        string $xref,
        bool $withRemoved = false,
    ): array {
        $families = [];

        foreach (Registry::individualFactory()->make($xref, $tree)?->facts(['FAMS'], ignore_deleted: !$withRemoved) ?? [] as $fact) {
            $family = $fact->target();

            if (
                ($family instanceof Family)
                && $family->canShow()
                && self::showsLink($family, 'HUSB', $xref)
                && self::showsLink($family, 'WIFE', $xref)
            ) {
                $families[$family->xref()] = $family;
            }
        }

        return array_values($families);
    }

    /**
     * Whether a fact that the viewer may see links one record to another, with its
     * own value or on the level below, as an adoption names its family.
     *
     * @param GedcomRecord $record The record that holds the link
     * @param string       $tag    The tag of the link
     * @param string       $target The XREF the link points at
     *
     * @return bool True when a visible fact holds the link
     */
    private static function statesLink(GedcomRecord $record, string $tag, string $target): bool
    {
        $pointer = '/^[12] ' . $tag . ' @' . preg_quote($target, '/') . '@/mi';

        foreach ($record->facts() as $fact) {
            if (preg_match($pointer, $fact->gedcom()) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether neither side of the relation between a family and a person is
     * restricted.
     *
     * @param Family $family    The family
     * @param string $memberTag The tag of the link in the family record
     * @param string $xref      The XREF of the person
     * @param string $familyTag The tag of the link in the record of the person
     *
     * @return bool True when no restriction hides the relation
     */
    private static function showsRelation(
        Family $family,
        string $memberTag,
        string $xref,
        string $familyTag,
    ): bool {
        if (!self::showsLink($family, $memberTag, $xref)) {
            return false;
        }

        $individual = Registry::individualFactory()->make($xref, $family->tree());

        return (!$individual instanceof Individual) || self::showsLink($individual, $familyTag, $family->xref());
    }

    /**
     * Whether a link from one record to another is visible. A line links the target
     * when its value starts with the pointer, in any letter case, as the import of
     * the host reads it. A link that the record does not hold at all is not
     * restricted.
     *
     * @param GedcomRecord $record The record that holds the link
     * @param string       $tag    The level one tag of the link
     * @param string       $target The XREF the link points at
     *
     * @return bool False when every such link is restricted for the viewer
     */
    public static function showsLink(GedcomRecord $record, string $tag, string $target): bool
    {
        // The record itself was checked by the caller or is not relevant to the
        // link, so all facts are read and each one is checked for the viewer.
        $pointer = '/^@' . preg_quote($target, '/') . '@/i';
        $found   = false;

        foreach ($record->facts([$tag], false, Auth::PRIV_HIDE) as $fact) {
            if (preg_match($pointer, $fact->value()) !== 1) {
                continue;
            }

            if ($fact->canShow()) {
                return true;
            }

            $found = true;
        }

        return !$found;
    }
}
