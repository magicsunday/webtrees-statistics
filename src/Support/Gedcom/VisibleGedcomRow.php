<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Support\Gedcom;

use Fisharebest\Webtrees\Fact;
use Fisharebest\Webtrees\Registry;
use Fisharebest\Webtrees\Tree;
use InvalidArgumentException;

use function array_intersect;
use function array_values;
use function explode;
use function preg_match;
use function preg_match_all;
use function strstr;

use const PREG_SET_ORDER;

/**
 * Reduces one individual row to the facts that the current viewer may see. The
 * reduced text is the header line of the record followed by the raw text of
 * the facts that `Individual::facts()` returns for the tags of the row that
 * occur at least once with a value other than a pointer, limited to the read
 * tags when the caller names them. A `1 BAPM` without a
 * value counts, because it can hold `2 RELI` lines. The GEDCOM scanners run on
 * that text, so they see only what the host shows to the viewer. The host
 * applies the record visibility, an explicit `RESN` on the fact and the tree and
 * individual fact privacy defaults there.
 *
 * A tag that occurs only as pointer facts (`1 FAMC @F1@`) is not passed to the
 * host, which spares resolving the targets. When a tag that is passed to the
 * host occurs as a pointer and with another value, the host resolves the pointer
 * target and the pointer fact is dropped afterwards. A fact is a pointer fact when the value in its first
 * line is exactly an XREF between at signs of the class the host uses for
 * record references, with no surrounding whitespace. Continuation lines are not
 * looked at. An escaped free text value, which starts with two at signs, is
 * kept. A row that the host rejects as facts, for example a fact line without a
 * valid tag, yields the header line alone and contributes no values.
 *
 * The record is built from the committed row text without pending changes and
 * is not registered in the record factory cache.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final readonly class VisibleGedcomRow
{
    /**
     * Pattern of the value in the first line of a pointer fact, an XREF of the
     * class that the host uses in `Fact::target()` between at signs. An escaped
     * value that starts with two at signs, a value with spaces between the at
     * signs and a calendar escape do not match.
     */
    private const string POINTER_VALUE = '@[A-Za-z0-9:_.-]{1,20}@';

    /**
     * Static-only utility; not constructible.
     */
    private function __construct()
    {
    }

    /**
     * Reduce one individual row to the facts the current viewer may see.
     *
     * @param Tree              $tree     The tree the individual belongs to
     * @param string            $xref     The individual's XREF
     * @param string            $gedcom   The raw `i_gedcom` text of the row
     * @param list<string>|null $readTags The level-1 tags that the caller reads, or null for every value fact. Only these facts go through the host check, so the text holds no other fact.
     *
     * @return string The header line plus the raw text of the visible non-pointer facts of the read tags
     */
    public static function text(Tree $tree, string $xref, string $gedcom, ?array $readTags = null): string
    {
        $header = strstr($gedcom, "\n", true);
        $header = ($header === false) ? $gedcom : $header;

        $tags = self::valueFactTags($gedcom);

        if ($readTags !== null) {
            $tags = array_values(array_intersect($tags, $readTags));
        }

        // Without a non-pointer fact there is nothing to scan, and an empty tag list
        // would select every fact in the host call below.
        if ($tags === []) {
            return $header;
        }

        $visible = $header;

        foreach (self::facts($tree, $xref, $gedcom, $tags) as $fact) {
            $factGedcom = $fact->gedcom();

            // A tag can occur as a pointer and with an inline value, so the
            // pointer facts are dropped per fact and not per tag.
            if (self::hasPointerValue($factGedcom)) {
                continue;
            }

            $visible .= "\n" . $factGedcom;
        }

        return $visible;
    }

    /**
     * The facts of one individual row that the current viewer may see.
     *
     * @param Tree         $tree   The tree the individual belongs to
     * @param string       $xref   The individual's XREF
     * @param string       $gedcom The raw `i_gedcom` text of the row
     * @param list<string> $tags   The level-1 tags to read, an empty list reads every fact
     *
     * @return iterable<Fact> The facts, none when the host rejects the row
     */
    public static function facts(Tree $tree, string $xref, string $gedcom, array $tags): iterable
    {
        try {
            return Registry::individualFactory()->new($xref, $gedcom, null, $tree)->facts($tags);
        } catch (InvalidArgumentException) {
            return [];
        }
    }

    /**
     * The tags of the level-1 facts that occur at least once with a value other
     * than a pointer or without a value. A tag that occurs only as a pointer is
     * left out, so the host does not resolve the targets of such facts to decide
     * on their visibility.
     *
     * @param string $gedcom The raw `i_gedcom` text of the row
     *
     * @return list<string>
     */
    private static function valueFactTags(string $gedcom): array
    {
        if (preg_match_all('/^1 ([A-Z0-9_]+)(?: ([^\n]*))?$/m', $gedcom, $matches, PREG_SET_ORDER) === 0) {
            return [];
        }

        $tags = [];

        foreach ($matches as $match) {
            if (preg_match('/^' . self::POINTER_VALUE . '$/', $match[2] ?? '') === 1) {
                continue;
            }

            $tags[$match[1]] = $match[1];
        }

        return array_values($tags);
    }

    /**
     * Whether the first line of a fact carries a real pointer as its value.
     *
     * @param string $factGedcom The raw text of one level-1 fact
     *
     * @return bool True when the first line holds an XREF between at signs and nothing else
     */
    private static function hasPointerValue(string $factGedcom): bool
    {
        $firstLine = explode("\n", $factGedcom, 2)[0];

        return preg_match('/^1 [A-Z0-9_]+ ' . self::POINTER_VALUE . '$/', $firstLine) === 1;
    }
}
