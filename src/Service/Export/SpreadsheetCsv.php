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

namespace BackOfficeDefaultTwigBundle\Service\Export;

final class SpreadsheetCsv
{
    /**
     * A spreadsheet reads a cell starting with = + - @, a tab or a carriage return as
     * a formula: such a value is written behind a quote, as text. A plain signed number
     * (-5.00, +33612345678) calls nothing and stays a number.
     */
    public static function asText(string $value): string
    {
        if ($value === '' || preg_match('/^[+-]?[0-9]+([.,][0-9]+)?$/', $value) === 1) {
            return $value;
        }

        return \in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }

    /**
     * The line fputcsv() writes, except that a cell holding a semicolon is enclosed too: a
     * spreadsheet set to a French locale splits the line on it, and the part after it
     * would start a new cell, unguarded.
     *
     * @param list<string> $cells
     */
    public static function line(array $cells): string
    {
        return implode(',', array_map(
            static fn (string $cell): string => preg_match('/[,;"\s]/', $cell) === 1
                ? '"'.str_replace('"', '""', $cell).'"'
                : $cell,
            $cells,
        ))."\n";
    }
}
