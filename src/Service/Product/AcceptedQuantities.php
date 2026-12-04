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

namespace BackOfficeDefaultTwigBundle\Service\Product;

use Symfony\Contracts\Translation\TranslatorInterface;
use Thelia\Domain\Catalog\Quantity\QuantityRule;
use Thelia\Domain\Catalog\Quantity\QuantityScale;

final readonly class AcceptedQuantities
{
    private const SHOWN = 4;

    public function __construct(
        private TranslatorInterface $translator,
    ) {
    }

    public function of(QuantityRule $rule, string $locale): string
    {
        $step = $rule->scaledStep();
        $largest = $rule->largestScaledQuantity();
        $first = [];

        for ($scaled = $rule->smallestScaledQuantity(); \count($first) < self::SHOWN && (null === $largest || $scaled <= $largest); $scaled += $step) {
            $first[] = $this->written(QuantityScale::unscaled($scaled, $rule->decimals), $rule->decimals, $locale);
        }

        $decimalSeparator = (new \NumberFormatter($locale, \NumberFormatter::DECIMAL))->getSymbol(\NumberFormatter::DECIMAL_SEPARATOR_SYMBOL);
        $listed = implode(',' === $decimalSeparator ? '; ' : ', ', $first);

        if (null === $largest) {
            return $this->translator->trans('%quantities%… with no maximum', ['%quantities%' => $listed]);
        }

        $last = QuantityScale::unscaled($largest, $rule->decimals);
        $shownLast = $rule->smallestScaledQuantity() + (\count($first) - 1) * $step;

        if ($shownLast >= $largest) {
            return $this->translator->trans('Only %quantities%', ['%quantities%' => $listed]);
        }

        return $this->translator->trans('%quantities%… up to %largest%', ['%quantities%' => $listed, '%largest%' => $this->written($last, $rule->decimals, $locale)]);
    }

    private function written(float $quantity, int $decimals, string $locale): string
    {
        $formatter = new \NumberFormatter($locale, \NumberFormatter::DECIMAL);
        $formatter->setAttribute(\NumberFormatter::MIN_FRACTION_DIGITS, 0);
        $formatter->setAttribute(\NumberFormatter::MAX_FRACTION_DIGITS, $decimals);

        return (string) $formatter->format($quantity);
    }
}
