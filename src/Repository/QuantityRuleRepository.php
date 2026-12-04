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
use Thelia\Model\Map\QuantityRuleI18nTableMap;
use Thelia\Model\Map\QuantityRuleTableMap;
use Thelia\Model\QuantityRule;
use Thelia\Model\QuantityRuleAssignmentQuery;
use Thelia\Model\QuantityRuleItemQuery;
use Thelia\Model\QuantityRuleQuery;

final readonly class QuantityRuleRepository
{
    public const PAGE_SIZE = 20;

    public const SORTABLE_FIELDS = ['id', 'code', 'title', 'priority'];

    private const TITLE_COLUMN = 'localized_title';

    public function find(int $quantityRuleId): ?QuantityRule
    {
        return $quantityRuleId > 0 ? QuantityRuleQuery::create()->findPk($quantityRuleId) : null;
    }

    public function isCodeTaken(string $code, ?int $exceptId = null): bool
    {
        $query = QuantityRuleQuery::create()->filterByCode($code);
        if (null !== $exceptId) {
            $query->filterById($exceptId, Criteria::NOT_EQUAL);
        }

        return $query->exists();
    }

    public function countItems(int $quantityRuleId): int
    {
        return QuantityRuleItemQuery::create()->filterByQuantityRuleId($quantityRuleId)->count();
    }

    public function countAssignments(int $quantityRuleId): int
    {
        return QuantityRuleAssignmentQuery::create()->filterByQuantityRuleId($quantityRuleId)->count();
    }

    /**
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, lastPage: int}
     */
    public function search(?string $term, ?bool $active, string $sortField, string $direction, int $page, string $locale): array
    {
        $query = QuantityRuleQuery::create()
            ->joinI18n($locale, null, Criteria::LEFT_JOIN)
            ->withColumn(QuantityRuleI18nTableMap::COL_TITLE, self::TITLE_COLUMN);

        $term = trim((string) $term);
        if ('' !== $term) {
            $like = '%'.PriceListRepository::escapeLike($term).'%';
            $query
                ->condition('code_like', QuantityRuleTableMap::COL_CODE.' LIKE ?', $like)
                ->condition('title_like', QuantityRuleI18nTableMap::COL_TITLE.' LIKE ?', $like)
                ->where(['code_like', 'title_like'], Criteria::LOGICAL_OR);
        }

        if (null !== $active) {
            $query->filterByActive($active ? 1 : 0);
        }

        $total = $query->count();
        $lastPage = max(1, (int) ceil($total / self::PAGE_SIZE));
        $page = min(max(1, $page), $lastPage);
        $criteria = 'DESC' === strtoupper($direction) ? Criteria::DESC : Criteria::ASC;

        match ($sortField) {
            'id' => $query->orderById($criteria),
            'title' => $query->orderBy(self::TITLE_COLUMN, $criteria)->orderByCode($criteria),
            'priority' => $query->orderByPriority($criteria)->orderById(),
            default => $query->orderByCode($criteria),
        };

        $rules = $query->offset(($page - 1) * self::PAGE_SIZE)->limit(self::PAGE_SIZE)->find();

        $ids = [];
        foreach ($rules as $rule) {
            $ids[] = (int) $rule->getId();
        }

        $itemCounts = $this->itemCounts($ids);
        $assignmentCounts = $this->assignmentCounts($ids);

        $rows = [];
        foreach ($rules as $rule) {
            $id = (int) $rule->getId();
            $title = trim((string) $rule->getVirtualColumn(self::TITLE_COLUMN));
            $rows[] = [
                'id' => $id,
                'code' => (string) $rule->getCode(),
                'title' => '' === $title ? (string) $rule->getCode() : $title,
                'priority' => (int) $rule->getPriority(),
                'active' => 1 === $rule->getActive(),
                'items' => $itemCounts[$id] ?? 0,
                'assignments' => $assignmentCounts[$id] ?? 0,
            ];
        }

        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'lastPage' => $lastPage];
    }

    /**
     * @param list<int> $quantityRuleIds
     *
     * @return array<int, int>
     */
    private function itemCounts(array $quantityRuleIds): array
    {
        if ([] === $quantityRuleIds) {
            return [];
        }

        $counts = [];
        $rows = QuantityRuleItemQuery::create()
            ->filterByQuantityRuleId($quantityRuleIds, Criteria::IN)
            ->groupByQuantityRuleId()
            ->withColumn('COUNT(*)', 'item_count')
            ->select(['QuantityRuleId', 'item_count'])
            ->find();

        foreach ($rows as $row) {
            $counts[(int) $row['QuantityRuleId']] = (int) $row['item_count'];
        }

        return $counts;
    }

    /**
     * @param list<int> $quantityRuleIds
     *
     * @return array<int, int>
     */
    private function assignmentCounts(array $quantityRuleIds): array
    {
        if ([] === $quantityRuleIds) {
            return [];
        }

        $counts = [];
        $rows = QuantityRuleAssignmentQuery::create()
            ->filterByQuantityRuleId($quantityRuleIds, Criteria::IN)
            ->groupByQuantityRuleId()
            ->withColumn('COUNT(*)', 'assignment_count')
            ->select(['QuantityRuleId', 'assignment_count'])
            ->find();

        foreach ($rows as $row) {
            $counts[(int) $row['QuantityRuleId']] = (int) $row['assignment_count'];
        }

        return $counts;
    }
}
