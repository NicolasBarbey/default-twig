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

namespace BackOfficeDefaultTwigBundle\Service\QuantityRule;

use BackOfficeDefaultTwigBundle\Service\Product\AcceptedQuantities;
use Thelia\Domain\Catalog\Quantity\InvalidQuantityRuleException;
use Thelia\Domain\Catalog\Quantity\PackagingCode;
use Thelia\Domain\Catalog\Quantity\QuantityConstraints;
use Thelia\Domain\Catalog\Quantity\QuantityRule as DomainQuantityRule;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Model\QuantityRuleItem;

final readonly class QuantityRuleItemPresenter
{
    public function __construct(
        private AcceptedQuantities $acceptedQuantities,
    ) {
    }

    /**
     * @param list<array<string, mixed>> $found the rows of QuantityRuleItemRepository::search()
     *
     * @return list<array<string, mixed>>
     */
    public function rows(array $found, string $locale): array
    {
        $rows = [];
        foreach ($found as $row) {
            /** @var QuantityRuleItem $item */
            $item = $row['item'];
            /** @var ?ProductSaleElements $saleElement */
            $saleElement = $row['saleElement'];
            $constraints = QuantityConstraints::fromQuantityRuleItem($item);

            $rows[] = [
                'id' => (int) $item->getId(),
                'isCombination' => null !== $saleElement,
                'reference' => null !== $saleElement ? (string) $saleElement->getRef() : (string) $row['productReference'],
                'productReference' => (string) $row['productReference'],
                'productTitle' => (string) $row['productTitle'],
                'values' => $this->values($constraints, $locale),
                'accepted' => $this->accepted($item, $constraints, $saleElement, $locale),
            ];
        }

        return $rows;
    }

    /**
     * @return array<string, string>
     */
    public function values(QuantityConstraints $constraints, string $locale): array
    {
        $written = static function (?float $quantity) use ($locale): string {
            if (null === $quantity) {
                return '';
            }

            $formatter = new \NumberFormatter($locale, \NumberFormatter::DECIMAL);
            $formatter->setAttribute(\NumberFormatter::GROUPING_USED, 0);
            $formatter->setAttribute(\NumberFormatter::MAX_FRACTION_DIGITS, 6);

            return (string) $formatter->format($quantity);
        };

        return [
            'min_quantity' => $written($constraints->minQuantity),
            'quantity_step' => $written($constraints->step),
            'max_quantity' => $written($constraints->maxQuantity),
            'packaging_quantity' => $written($constraints->packagingQuantity),
            'packaging_code' => (string) $constraints->packagingCode?->value,
        ];
    }

    /**
     * @return list<array{code: string, label: string}>
     */
    public function packagingChoices(string $locale): array
    {
        return array_map(
            static fn (PackagingCode $packaging): array => ['code' => $packaging->value, 'label' => $packaging->label($locale)],
            PackagingCode::cases(),
        );
    }

    private function accepted(QuantityRuleItem $item, QuantityConstraints $constraints, ?ProductSaleElements $saleElement, string $locale): ?string
    {
        $saleElement ??= null === $item->getProductId() ? null : ProductSaleElementsQuery::create()->filterByProductId($item->getProductId())->orderById()->findOne();

        if (null === $saleElement) {
            return null;
        }

        try {
            $rule = DomainQuantityRule::measureOf($saleElement)->withConstraints($constraints->over(DomainQuantityRule::catalogConstraintsOf($saleElement)));
        } catch (InvalidQuantityRuleException) {
            return null;
        }

        return $this->acceptedQuantities->of($rule, $locale);
    }
}
