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

namespace BackOfficeDefaultTwigBundle\Repository;

use Propel\Runtime\ActiveQuery\Criteria;
use Thelia\Model\Map\QuantityRuleItemTableMap;
use Thelia\Model\ProductI18nQuery;
use Thelia\Model\ProductQuery;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Model\QuantityRuleItem;
use Thelia\Model\QuantityRuleItemQuery;

final readonly class QuantityRuleItemRepository
{
    public const PAGE_SIZE = 25;

    private const MATCH_LIMIT = 1000;

    public function findInRule(int $quantityRuleId, int $itemId): ?QuantityRuleItem
    {
        return QuantityRuleItemQuery::create()->filterByQuantityRuleId($quantityRuleId)->filterById($itemId)->findOne();
    }

    public function isTargetTaken(int $quantityRuleId, ?int $productId, ?int $saleElementId, ?int $exceptId = null): bool
    {
        $query = QuantityRuleItemQuery::create()->filterByQuantityRuleId($quantityRuleId);

        if (null !== $productId) {
            $query->filterByProductId($productId);
        } else {
            $query->filterByProductSaleElementsId($saleElementId);
        }

        if (null !== $exceptId) {
            $query->filterById($exceptId, Criteria::NOT_EQUAL);
        }

        return $query->exists();
    }

    /**
     * @return list<ProductSaleElements>
     */
    public function targetedSaleElements(QuantityRuleItem $item): array
    {
        return $this->saleElementsOf($item->getProductId(), $item->getProductSaleElementsId());
    }

    /**
     * @return list<ProductSaleElements>
     */
    public function saleElementsOf(?int $productId, ?int $saleElementId): array
    {
        if (null !== $saleElementId) {
            return iterator_to_array(ProductSaleElementsQuery::create()->filterById($saleElementId)->find(), false);
        }

        if (null !== $productId) {
            return iterator_to_array(ProductSaleElementsQuery::create()->filterByProductId($productId)->orderById()->find(), false);
        }

        return [];
    }

    /**
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, lastPage: int}
     */
    public function search(int $quantityRuleId, ?string $term, int $page, string $locale): array
    {
        $query = QuantityRuleItemQuery::create()->filterByQuantityRuleId($quantityRuleId);

        $term = trim((string) $term);
        if ('' !== $term) {
            $like = '%'.PriceListRepository::escapeLike($term).'%';
            $productIds = [];
            foreach (ProductQuery::create()->filterByRef($like, Criteria::LIKE)->limit(self::MATCH_LIMIT)->select(['Id'])->find() as $id) {
                $productIds[] = (int) $id;
            }

            $saleElementQuery = ProductSaleElementsQuery::create()->filterByRef($like, Criteria::LIKE);
            if ([] !== $productIds) {
                $saleElementQuery->_or()->filterByProductId($productIds, Criteria::IN);
            }

            $saleElementIds = [];
            foreach ($saleElementQuery->limit(self::MATCH_LIMIT)->select(['Id'])->find() as $id) {
                $saleElementIds[] = (int) $id;
            }

            $names = [];
            if ([] !== $productIds) {
                $query->condition('by_product', QuantityRuleItemTableMap::COL_PRODUCT_ID.' IN ?', $productIds);
                $names[] = 'by_product';
            }

            if ([] !== $saleElementIds) {
                $query->condition('by_sale_elements', QuantityRuleItemTableMap::COL_PRODUCT_SALE_ELEMENTS_ID.' IN ?', $saleElementIds);
                $names[] = 'by_sale_elements';
            }

            if ([] === $names) {
                return ['rows' => [], 'total' => 0, 'page' => 1, 'lastPage' => 1];
            }

            $query->where($names, Criteria::LOGICAL_OR);
        }

        $total = $query->count();
        $lastPage = max(1, (int) ceil($total / self::PAGE_SIZE));
        $page = min(max(1, $page), $lastPage);

        $items = $query->orderById()->offset(($page - 1) * self::PAGE_SIZE)->limit(self::PAGE_SIZE)->find();

        $productIds = [];
        $saleElementIds = [];
        foreach ($items as $item) {
            if (null !== $item->getProductId()) {
                $productIds[] = (int) $item->getProductId();
            }

            if (null !== $item->getProductSaleElementsId()) {
                $saleElementIds[] = (int) $item->getProductSaleElementsId();
            }
        }

        $saleElements = [];
        if ([] !== $saleElementIds) {
            foreach (ProductSaleElementsQuery::create()->filterById($saleElementIds, Criteria::IN)->find() as $saleElement) {
                $saleElements[(int) $saleElement->getId()] = $saleElement;
                $productIds[] = (int) $saleElement->getProductId();
            }
        }

        $productIds = array_values(array_unique($productIds));
        $products = [];
        if ([] !== $productIds) {
            foreach (ProductQuery::create()->filterById($productIds, Criteria::IN)->find() as $product) {
                $products[(int) $product->getId()] = $product;
            }
        }

        $titles = $this->productTitles($productIds, $locale);

        $rows = [];
        foreach ($items as $item) {
            $saleElement = null === $item->getProductSaleElementsId() ? null : ($saleElements[(int) $item->getProductSaleElementsId()] ?? null);
            $productId = null !== $saleElement ? (int) $saleElement->getProductId() : (int) $item->getProductId();
            $rows[] = [
                'item' => $item,
                'saleElement' => $saleElement,
                'productReference' => null === ($products[$productId] ?? null) ? '' : (string) $products[$productId]->getRef(),
                'productTitle' => $titles[$productId] ?? '',
            ];
        }

        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'lastPage' => $lastPage];
    }

    /**
     * @param list<int> $productIds
     *
     * @return array<int, string>
     */
    private function productTitles(array $productIds, string $locale): array
    {
        if ([] === $productIds) {
            return [];
        }

        $titles = [];
        foreach (ProductI18nQuery::create()->filterById($productIds, Criteria::IN)->filterByLocale($locale)->find() as $i18n) {
            $titles[(int) $i18n->getId()] = (string) $i18n->getTitle();
        }

        return $titles;
    }
}
