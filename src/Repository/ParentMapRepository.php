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
use Fisharebest\Webtrees\Individual;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Tree;
use Illuminate\Support\LazyCollection;
use MagicSunday\Webtrees\Statistic\Support\Database\ChunkedWhereIn;
use MagicSunday\Webtrees\Statistic\Support\Database\GedcomByXref;
use MagicSunday\Webtrees\Statistic\Support\Database\NonBirthLinks;
use MagicSunday\Webtrees\Statistic\Support\Database\TreeScope;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\RowCast;
use MagicSunday\Webtrees\Statistic\Support\Gedcom\VisibleFamily;

use function array_chunk;
use function array_column;
use function array_keys;
use function array_map;
use function array_values;
use function is_string;
use function preg_match_all;
use function sort;
use function strval;

use const PREG_SET_ORDER;
use const SORT_STRING;

/**
 * Shared repository that builds the `child-id → [father-id|null,
 * mother-id|null]` map. These repositories consume it:
 *
 *   - {@see KinshipRepository} (Lacy pedigree completeness)
 *   - {@see GenerationDepthRepository} (max-generation walk)
 *   - {@see EndogamyRepository} (cousin-marriage detection)
 *   - {@see OccupationInheritanceRepository} (parent → child occupation flows,
 *     through {@see buildVisible()})
 *
 * Centralising the parent resolution here keeps every consumer on the same rules,
 * and the consumers of {@see build()} share its cached scan. {@see buildVisible()}
 * serves a consumer that must not count a family or a link that the viewer may not
 * see. It reads the families on each call.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final class ParentMapRepository
{
    /**
     * Per-instance memo of the parent map. Repository is shared across multiple
     * statistics-chart consumers within a single request, and the underlying
     * SQL + map construction were dominating load time when each caller rebuilt
     * independently.
     *
     * @var array<array-key, array{0: string|null, 1: string|null}>|null
     */
    private ?array $cache = null;

    /**
     * @param Tree          $tree          The tree the parent map is computed for
     * @param NonBirthLinks $nonBirthLinks The links that name no birth family, read once per request
     */
    public function __construct(
        private readonly Tree $tree,
        private readonly NonBirthLinks $nonBirthLinks,
    ) {
    }

    /**
     * Build a child-id → [father-id|null, mother-id|null] map for the configured
     * tree. A child without a family that counts is absent from the map, which
     * callers read as "no further ancestors known". A family without usable
     * parents gives two empty slots.
     *
     * Only birth links count, see {@see NonBirthLinks}, and a link whose statement
     * is hidden from the viewer counts as one. A child whose visible link does not
     * count resolves under the privacy rules of {@see buildVisible()}, so the map
     * differs between viewers. Without its visible family the child would get the
     * parents of a family that is hidden from the viewer.
     *
     * A child with several links resolves to the family that carries the most
     * parent information. The lowest family XREF in byte order wins a tie, so the
     * result does not depend on the row order of the database. Malformed parent
     * slots are dropped before scoring. A person is never their own parent, and a
     * parent in both spouse slots counts once, so a corrupt family cannot win over
     * a valid one. The result is cached for the lifetime of the instance.
     *
     * The key type is `array-key`, not `string`: a digit-only XREF ("54") is
     * silently coerced to an int the moment it indexes the array, so callers
     * that read a key back out must cast it to string before passing it to a
     * string-typed sink.
     *
     * @return array<array-key, array{0: string|null, 1: string|null}>
     */
    public function build(): array
    {
        if ($this->cache !== null) {
            return $this->cache;
        }

        // ORDER BY l_to pins the per-child family scan to ascending family-xref
        // order so the tie-break below ("lexicographically lowest family xref
        // wins") is stable regardless of the engine's default row order. l_to is
        // a text column, so the ordering is byte/sort order (F10 sorts before
        // F2), not numeric. l_from is ordered too so the whole scan is
        // deterministic.
        $childRows = TreeScope::table($this->tree, 'link')
            ->where('l_type', '=', 'FAMC')
            ->orderBy('l_from')
            ->orderBy('l_to')
            ->select(['l_from AS child', 'l_to AS family'])
            ->cursor();

        $nonBirthLinks = $this->nonBirthLinks->links();
        $childFamilies = [];

        foreach ($childRows as $row) {
            $child  = RowCast::string($row, 'child');
            $family = RowCast::string($row, 'family');

            if ($child === '') {
                continue;
            }

            if ($family === '') {
                continue;
            }

            if (isset($nonBirthLinks[$child])) {
                continue;
            }

            $childFamilies[$child][] = $family;
        }

        $familyParents = [];

        foreach ($this->familyRows() as $row) {
            $familyParents[RowCast::string($row, 'f_id')] = $this->parentPair($row);
        }

        $this->cache = $this->resolveParents($childFamilies, $familyParents);

        $visibleOnly = array_map(strval(...), array_keys($nonBirthLinks));

        // The link table also holds the family of a birth event.
        $this->cache += $this->visibleParentMap(
            GedcomByXref::fetch($this->tree, $visibleOnly),
            ['FAMC', 'BIRT'],
        );

        return $this->cache;
    }

    /**
     * Build the parent map of the given children as the current viewer may see
     * it. A child contributes a family only through a birth link the viewer may
     * see, and only a family the viewer may see counts, in which the link to the
     * child is not restricted. A parent counts only when neither the spouse link
     * nor the family link of the parent is restricted. Among those families the
     * same resolution rules apply as in {@see build()}. The result is not cached.
     *
     * @param array<array-key, string> $childGedcoms Raw record text of each child, keyed by its XREF
     *
     * @return array<array-key, array{0: string|null, 1: string|null}>
     */
    public function buildVisible(array $childGedcoms): array
    {
        return $this->visibleParentMap($childGedcoms, ['FAMC']);
    }

    /**
     * The visible parent map from the families that the given facts name.
     *
     * @param array<array-key, string> $childGedcoms Raw record text of each child, keyed by its XREF
     * @param list<string>             $tags         The tags of the facts that name a family
     *
     * @return array<array-key, array{0: string|null, 1: string|null}>
     */
    private function visibleParentMap(array $childGedcoms, array $tags): array
    {
        $parentOf = [];

        foreach (array_chunk($childGedcoms, VisibleFamily::CHUNK_SIZE, true) as $chunk) {
            $parentOf += VisibleFamily::withinScope(
                $this->tree,
                fn (): array => $this->visibleParents($chunk, $tags),
            );
        }

        return $parentOf;
    }

    /**
     * The visible parent map of one chunk of children.
     *
     * @param array<array-key, string> $childGedcoms Raw record text of each child, keyed by its XREF
     * @param list<string>             $tags         The tags of the facts that name a family
     *
     * @return array<array-key, array{0: string|null, 1: string|null}>
     */
    private function visibleParents(array $childGedcoms, array $tags): array
    {
        $rows          = $this->familyRowsOf($childGedcoms);
        $childFamilies = [];

        foreach ($childGedcoms as $child => $gedcom) {
            // The factory merges a pending change into the child record.
            $individual = Registry::individualFactory()->make((string) $child, $this->tree, $gedcom);

            if (!$individual instanceof Individual) {
                continue;
            }

            foreach ($individual->facts($tags) as $fact) {
                if (!NonBirthLinks::isBirth($fact)) {
                    continue;
                }

                foreach (NonBirthLinks::families($fact) as $family) {
                    $childFamilies[$child][] = $family;
                }
            }

            if (isset($childFamilies[$child])) {
                sort($childFamilies[$child], SORT_STRING);
            }
        }

        if ($childFamilies === []) {
            return [];
        }

        // A family that only a pending change or an event names is not among the
        // prefetched rows, which come from the committed links of the children.
        $missing = [];

        foreach ($childFamilies as $families) {
            foreach ($families as $xref) {
                if (!isset($rows[$xref])) {
                    $missing[$xref] = $xref;
                }
            }
        }

        $rows += $this->familyRowsById(array_values($missing));

        $parentOf = [];

        foreach ($childFamilies as $child => $families) {
            $familyParents = [];

            foreach ($families as $xref) {
                if (!isset($rows[$xref])) {
                    continue;
                }

                $family = VisibleFamily::find($this->tree, $xref, RowCast::string($rows[$xref], 'f_gedcom'));

                if ((!$family instanceof Family) || !VisibleFamily::showsLink($family, 'CHIL', (string) $child)) {
                    continue;
                }

                [$husb, $wife] = $this->parentPair($rows[$xref]);

                $familyParents[$xref] = [
                    (($husb !== null) && VisibleFamily::showsSpouse($family, 'HUSB', $husb)) ? $husb : null,
                    (($wife !== null) && VisibleFamily::showsSpouse($family, 'WIFE', $wife)) ? $wife : null,
                ];
            }

            $parentOf += $this->resolveParents([$child => $families], $familyParents);
        }

        return $parentOf;
    }

    /**
     * The rows of the families that the given children point at, read with one
     * query for each chunk of ids. The records of these families and of the other
     * families of their spouses are put into the record cache from the rows that
     * were read, because the checks of the host resolve each of them with a query
     * of its own otherwise. A record that this does not reach is resolved by the
     * host as before, so the result of the checks does not change.
     *
     * @param array<array-key, string> $childGedcoms Raw record text of each child, keyed by its XREF
     *
     * @return array<string, object> The family rows, keyed by the family XREF
     */
    private function familyRowsOf(array $childGedcoms): array
    {
        $familyIds = [];

        foreach ($childGedcoms as $gedcom) {
            foreach ($this->pointers('FAMC', $gedcom) as $xref) {
                $familyIds[$xref] = $xref;
            }
        }

        $rows = $this->familyRowsById(array_values($familyIds));

        $this->primeRecords($rows);

        return $rows;
    }

    /**
     * Put the records that the checks of the host look at into the record cache.
     *
     * @param array<string, object> $familyRows The family rows that the children point at
     */
    private function primeRecords(array $familyRows): void
    {
        $families    = Registry::familyFactory();
        $individuals = Registry::individualFactory();
        $spouses     = [];

        // The host reads the members of a family with one query when it creates
        // the family, so the members need no read of their own.
        foreach ($familyRows as $xref => $row) {
            $families->make((string) $xref, $this->tree, RowCast::string($row, 'f_gedcom'));

            foreach ($this->parentPair($row) as $spouse) {
                if ($spouse !== null) {
                    $spouses[$spouse] = $spouse;
                }
            }
        }

        $otherFamilies = [];

        foreach ($spouses as $spouse) {
            $individual = $individuals->make((string) $spouse, $this->tree);

            if (!$individual instanceof Individual) {
                continue;
            }

            foreach ($this->pointers('FAMS', $individual->gedcom()) as $family) {
                if (!isset($familyRows[$family])) {
                    $otherFamilies[$family] = $family;
                }
            }
        }

        foreach ($this->familyRowsById(array_values($otherFamilies)) as $xref => $row) {
            $families->make((string) $xref, $this->tree, RowCast::string($row, 'f_gedcom'));
        }
    }

    /**
     * The XREFs that the level one lines of a tag point at.
     *
     * @param string $tag    The level one tag
     * @param string $gedcom The raw record text
     *
     * @return list<string>
     */
    private function pointers(string $tag, string $gedcom): array
    {
        preg_match_all('/^1 ' . $tag . ' @(' . Gedcom::REGEX_XREF . ')@/m', $gedcom, $matches, PREG_SET_ORDER);

        return array_column($matches, 1);
    }

    /**
     * Read the family rows of the given ids with one query for each chunk of ids.
     *
     * @param list<string> $ids The family XREFs to read
     *
     * @return array<string, object> The rows, keyed by the family XREF
     */
    private function familyRowsById(array $ids): array
    {
        $rows = [];

        $query = TreeScope::table($this->tree, 'families')
            ->select(['f_id', 'f_husb AS husb', 'f_wife AS wife', 'f_gedcom']);

        foreach (ChunkedWhereIn::get($query, 'f_id', $ids) as $row) {
            $rows[RowCast::string($row, 'f_id')] = $row;
        }

        return $rows;
    }

    /**
     * The family rows of the tree with their spouse columns, one row object at a time.
     *
     * @return LazyCollection<int, object>
     */
    private function familyRows(): LazyCollection
    {
        return TreeScope::table($this->tree, 'families')
            ->select(['f_id', 'f_husb AS husb', 'f_wife AS wife'])
            ->cursor();
    }

    /**
     * The father and mother columns of a family row, an empty column read as no
     * parent.
     *
     * @param object $row A family row with `husb` and `wife` columns
     *
     * @return array{0: string|null, 1: string|null}
     */
    private function parentPair(object $row): array
    {
        $husb = is_string($row->husb ?? null) && ($row->husb !== '') ? $row->husb : null;
        $wife = is_string($row->wife ?? null) && ($row->wife !== '') ? $row->wife : null;

        return [$husb, $wife];
    }

    /**
     * Pick one parent pair per child from the families it belongs to.
     *
     * A child may carry several links that count.
     * The family carrying the most parent information wins (both parents > one >
     * none), and equal-score ties resolve to the lexicographically lowest family
     * xref, which an ascending family list makes the first seen.
     *
     * @param array<array-key, list<string>>                          $childFamilies Families of each child in ascending order
     * @param array<array-key, array{0: string|null, 1: string|null}> $familyParents Parent pair of each family that counts
     *
     * @return array<array-key, array{0: string|null, 1: string|null}>
     */
    private function resolveParents(array $childFamilies, array $familyParents): array
    {
        $parentOf    = [];
        $parentScore = [];

        foreach ($childFamilies as $child => $families) {
            foreach ($families as $family) {
                if (!isset($familyParents[$family])) {
                    continue;
                }

                $pair = $familyParents[$family];

                // Drop malformed parent slots before scoring so a corrupt family
                // cannot out-score a valid one. A person is never their own
                // parent (the child listed as its own family's spouse —
                // reachable via an imported GEDCOM and via the core "Change
                // family members" editor, which enforces no parent ≠ child
                // rule).
                $father = ($pair[0] !== (string) $child) ? $pair[0] : null;
                $mother = ($pair[1] !== (string) $child) ? $pair[1] : null;

                // A parent duplicated across both spouse slots carries one
                // parent's worth of information, not two — keep it in the father
                // slot only.
                if ($father === $mother) {
                    $mother = null;
                }

                $score = ($father !== null ? 1 : 0) + ($mother !== null ? 1 : 0);

                if (!isset($parentScore[$child]) || ($score > $parentScore[$child])) {
                    $parentOf[$child]    = [$father, $mother];
                    $parentScore[$child] = $score;
                }
            }
        }

        return $parentOf;
    }
}
