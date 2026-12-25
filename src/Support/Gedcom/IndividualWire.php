<?php

/**
 * This file is part of the package magicsunday/webtrees-statistics.
 *
 * For the full copyright and license information, please read the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace MagicSunday\Webtrees\Statistic\Support\Gedcom;

use Fisharebest\Webtrees\Individual;

use function preg_match;

/**
 * Flattens a webtrees {@see Individual} to the JSON-encodable `{xref, label,
 * sex, birth, death, url}` wire row a JS/JSON consumer can drive without an
 * Individual proxy. Used by the partnership reach repository, which flattens
 * the people of the chain and of the group excerpt here, so the report VOs carry
 * rows and no framework record. The strip-name + year-only + url idiom lives
 * here once.
 *
 * Privacy: the label is the record's own `fullName()` (markup stripped,
 * entities decoded), so a person whose name the viewer may not read is "Private" without
 * any caller-side gate. The DERIVED facts are NOT privatised by `fullName()`,
 * though. `sex()` reads the unprivatised record and `url()` is an xref deep-link, so a
 * `!canShow()` (typically living) person keeps a positionally-identifiable node in a
 * graph while its real sex and page link would leak. So for a non-visible person every
 * derived field is withheld (empty `birth`/`death`/`url`, unknown `sex`), exactly the
 * discipline {@see \MagicSunday\Webtrees\Statistic\Aggregator\RecordRowMapper}
 * documents. Only `xref` (graph topology, never a label on its own) and the
 * already-privatised `label` survive.
 *
 * A visible record can still keep one fact back, and `sex()` ignores that, so
 * for a visible person the sex is read through the privacy-aware fact path
 * and reads as unknown when its SEX fact is restricted for the viewer. The
 * birth and death years already come through host date accessors that apply
 * the fact-level privacy.
 *
 * @author  Rico Sonntag <mail@ricosonntag.de>
 * @license https://opensource.org/licenses/GPL-3.0 GNU General Public License v3.0
 * @link    https://github.com/magicsunday/webtrees-statistics/
 */
final readonly class IndividualWire
{
    /**
     * Prevent instantiation — static-only utility.
     */
    private function __construct()
    {
    }

    /**
     * Flatten one {@see Individual} to its `{xref, label, sex, birth, death,
     * url}` wire row.
     *
     * @param Individual $individual The person to flatten
     *
     * @return array{xref: string, label: string, sex: string, birth: string, death: string, url: string}
     */
    public static function row(Individual $individual): array
    {
        // Keep the row, so this flattener never drops a person, but withhold every
        // derived fact for a person the viewer cannot see. Only the name is
        // privatised by fullName().
        if (!$individual->canShow()) {
            return [
                'xref'  => $individual->xref(),
                'label' => RecordName::plain($individual->fullName()),
                'sex'   => 'U',
                'birth' => '',
                'death' => '',
                'url'   => '',
            ];
        }

        return [
            'xref'  => $individual->xref(),
            'label' => RecordName::plain($individual->fullName()),
            'sex'   => self::visibleSex($individual),
            'birth' => $individual->getBirthDate()->minimumDate()->format('%Y'),
            'death' => $individual->getDeathDate()->minimumDate()->format('%Y'),
            'url'   => $individual->url(),
        ];
    }

    /**
     * The sex as `Individual::sex()` reads it, taken from the SEX facts the viewer
     * may see. The first one that starts with a known letter counts, so a spelled
     * out value such as "Male" does as well. A withheld fact (an explicit `RESN` on
     * the fact, or a tree or individual default restriction) does not count, unlike
     * in `Individual::sex()`, which reads the unprivatised record.
     *
     * @param Individual $individual The visible person whose sex is read
     *
     * @return string One of `M`, `F`, `X` or `U`
     */
    public static function visibleSex(Individual $individual): string
    {
        foreach ($individual->facts(['SEX']) as $fact) {
            if (preg_match('/^1 SEX ([MFX])/', $fact->gedcom(), $match) === 1) {
                return $match[1];
            }
        }

        return 'U';
    }
}
