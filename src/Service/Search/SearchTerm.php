<?php

declare(strict_types=1);

/*
 * This file is part of the Thelia package.
 * http://www.thelia.net
 *
 * (c) OpenStudio <info@thelia.net>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace BackOfficeDefaultTwigBundle\Service\Search;

use Thelia\Domain\Catalog\Product\Identifier\Gtin;
use Thelia\Domain\Catalog\Product\Identifier\GtinViolation;

/**
 * What the administrator typed in the search box, and the patterns it is looked up with.
 *
 * The patterns escape the wildcards of LIKE with "!", to be compared with `LIKE ? ESCAPE '!'`:
 * a percent sign or an underscore typed in the box is then looked for as such, instead of
 * matching every row. The backslash is left alone, so the result does not depend on the
 * NO_BACKSLASH_ESCAPES mode of the server.
 *
 * Titles often carry the typographic apostrophe where the keyboard types the straight one:
 * they are compared with both read as the straight one, the term through the title
 * properties, the column through foldedColumn(). References keep the term as typed.
 */
final readonly class SearchTerm
{
    public const LIKE_ESCAPE = '!';

    private const TYPOGRAPHIC_APOSTROPHE = "\u{2019}";

    /** The term as typed, trimmed: compared with = for an exact match. */
    public string $raw;

    /** Matches a value holding the term anywhere. */
    public string $contains;

    /** Matches a value starting with the term. */
    public string $prefix;

    /** The three above as a title is compared: with the straight apostrophe. */
    public string $title;

    public string $titleContains;

    public string $titlePrefix;

    /**
     * The term read as a GTIN once its spaces and dashes are dropped, or null when it is not one.
     * A wrong check digit is kept: a code stored before the codes were checked can carry one.
     */
    public ?string $gtin;

    public function __construct(string $typed)
    {
        $this->raw = trim($typed);
        $escaped = self::escaped($this->raw);
        $this->contains = '%'.$escaped.'%';
        $this->prefix = $escaped.'%';
        $this->title = self::foldApostrophes($this->raw);
        $this->titleContains = '%'.self::escaped($this->title).'%';
        $this->titlePrefix = self::escaped($this->title).'%';

        $digits = Gtin::normalize($this->raw);
        $this->gtin = \in_array(Gtin::violationOf($digits), [null, GtinViolation::CheckDigit], true) ? $digits : null;
    }

    public static function foldApostrophes(string $text): string
    {
        return str_replace(self::TYPOGRAPHIC_APOSTROPHE, "'", $text);
    }

    /**
     * The SQL reading of a column with the straight apostrophe, the stored value untouched.
     * $column is a column or an expression written by the code, never a typed value.
     */
    public static function foldedColumn(string $column): string
    {
        return 'REPLACE('.$column.", '".self::TYPOGRAPHIC_APOSTROPHE."', '''')";
    }

    private static function escaped(string $text): string
    {
        return strtr($text, ['!' => '!!', '%' => '!%', '_' => '!_']);
    }
}
