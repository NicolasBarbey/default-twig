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

use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Contracts\Translation\TranslatorInterface;
use Thelia\Domain\Catalog\Quantity\InvalidQuantityRuleException;
use Thelia\Domain\Catalog\Quantity\PackagingCode;
use Thelia\Domain\Catalog\Quantity\QuantityConstraints;
use Thelia\Domain\Catalog\Quantity\QuantityPolicy;
use Thelia\Domain\Catalog\Quantity\QuantityRule;
use Thelia\Domain\Catalog\Quantity\QuantityScale;
use Thelia\Domain\Catalog\Quantity\UnreadableQuantityException;
use Thelia\Model\ProductSaleElements;

final readonly class QuantityConstraintsSubmission
{
    public const MAX_QUANTITY = 'max_quantity';
    public const PACKAGING_QUANTITY = 'packaging_quantity';
    public const PACKAGING_CODE = 'packaging_code';
    public const FOLLOW_PRODUCT = 'follow_product';

    private const FIELDS = [self::MAX_QUANTITY, self::PACKAGING_QUANTITY, self::PACKAGING_CODE, self::FOLLOW_PRODUCT];

    public function __construct(
        private QuantityPolicy $policy,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @throws InvalidQuantityRuleException when the combination could not be sold with them
     * @throws UnreadableQuantityException  when a number cannot be read
     */
    public function fromGrid(InputBag $form, ProductSaleElements $combination, ?QuantityRule $posted): ?QuantityConstraints
    {
        $values = [];
        foreach (self::FIELDS as $field) {
            $column = $form->all($field);
            if (\array_key_exists($combination->getId(), $column)) {
                $values[$field] = \is_scalar($column[$combination->getId()]) ? trim((string) $column[$combination->getId()]) : '';
            }
        }

        if ([] === $values) {
            return null;
        }

        if ('' !== ($values[self::FOLLOW_PRODUCT] ?? '')) {
            return $this->sellable(new QuantityConstraints(), $combination, $posted);
        }

        $own = QuantityConstraints::fromProductSaleElements($combination);
        $read = self::sellingConstraintsOf($combination);
        $decimals = $posted->decimals ?? (int) $combination->getQuantityDecimals();
        $reading = new QuantityRule(decimals: max(0, min(QuantityScale::MAXIMUM_DECIMALS, $decimals)));

        $minimum = null === $posted ? $own->minQuantity : self::kept($own->minQuantity, $read->minQuantity ?? 1.0, $posted->minQuantity);
        $step = null === $posted ? $own->step : self::kept($own->step, $read->step ?? 1.0, $posted->step);
        $maximum = \array_key_exists(self::MAX_QUANTITY, $values)
            ? self::kept($own->maxQuantity, $read->maxQuantity, $this->number($values[self::MAX_QUANTITY], $reading, 'Maximum quantity'))
            : $own->maxQuantity;
        $packagingQuantity = \array_key_exists(self::PACKAGING_QUANTITY, $values)
            ? self::kept($own->packagingQuantity, $read->packagingQuantity, $this->number($values[self::PACKAGING_QUANTITY], $reading, 'Packaging of'))
            : $own->packagingQuantity;
        $packagingCode = $own->packagingCode;
        if (\array_key_exists(self::PACKAGING_CODE, $values)) {
            $chosen = $this->packaging($values[self::PACKAGING_CODE]);
            $packagingCode = $chosen === $read->packagingCode ? $own->packagingCode : $chosen;
        }

        return $this->sellable(new QuantityConstraints($minimum, $step, $maximum, $packagingQuantity, $packagingCode), $combination, $posted);
    }

    public static function sellingConstraintsOf(ProductSaleElements $combination): QuantityConstraints
    {
        $rule = QuantityRule::ofCatalog($combination);

        return new QuantityConstraints($rule->minQuantity, $rule->step, $rule->maxQuantity, $rule->packagingQuantity, $rule->packagingCode);
    }

    /**
     * @throws InvalidQuantityRuleException
     */
    private function sellable(QuantityConstraints $constraints, ProductSaleElements $combination, ?QuantityRule $posted): QuantityConstraints
    {
        $measure = new QuantityRule(decimals: $posted->decimals ?? (int) $combination->getQuantityDecimals());
        $effective = self::sellingOver($constraints, QuantityConstraints::fromProduct($combination->getProduct()), $measure);

        if (null !== $effective->packagingQuantity && null === $effective->packagingCode) {
            throw new InvalidQuantityRuleException($this->translator->trans('Choose what the packaging is: a box, a carton…'));
        }

        $measure->withConstraints($effective);

        return $constraints;
    }

    private static function sellingOver(QuantityConstraints $own, QuantityConstraints $ofProduct, QuantityRule $measure): QuantityConstraints
    {
        try {
            $measure->withConstraints($own->over($ofProduct));

            return $own->over($ofProduct);
        } catch (InvalidQuantityRuleException) {
        }

        $kept = $own;
        foreach ($ofProduct->oneByOne() as $default) {
            $candidate = $kept->over($default);

            try {
                $measure->withConstraints($candidate);
                $kept = $candidate;
            } catch (InvalidQuantityRuleException) {
            }
        }

        return $kept;
    }

    private static function kept(?float $stored, ?float $shown, ?float $sent): ?float
    {
        $same = null === $shown || null === $sent
            ? $shown === $sent
            : QuantityScale::micro($shown) === QuantityScale::micro($sent);

        return $same ? $stored : $sent;
    }

    /**
     * @throws InvalidQuantityRuleException
     * @throws UnreadableQuantityException
     */
    private function number(string $input, QuantityRule $reading, string $label): ?float
    {
        if ('' === $input) {
            return null;
        }

        $quantity = $this->policy->parse($input, $reading);
        if (QuantityScale::micro($quantity) <= 0) {
            throw new InvalidQuantityRuleException($this->translator->trans('« %field% » must be greater than zero.', ['%field%' => $this->translator->trans($label)]));
        }

        return $quantity;
    }

    /**
     * @throws InvalidQuantityRuleException
     */
    private function packaging(string $input): ?PackagingCode
    {
        if ('' === $input) {
            return null;
        }

        return PackagingCode::tryFrom($input)
            ?? throw new InvalidQuantityRuleException($this->translator->trans('This packaging is not known.'));
    }
}
