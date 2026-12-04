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

use BackOfficeDefaultTwigBundle\Service\CatalogRestriction\BoundedSearch;
use Propel\Runtime\ActiveQuery\Criteria;
use Thelia\Model\CompanyQuery;
use Thelia\Model\CustomerQuery;
use Thelia\Model\QuantityRule;
use Thelia\Model\QuantityRuleAssignment;
use Thelia\Model\QuantityRuleAssignmentQuery;

final readonly class QuantityRuleAssignmentRepository
{
    public const SEARCH_MINIMUM_LENGTH = 3;

    public const SEARCH_LIMIT = 20;

    public const CUSTOMERS_PAGE_SIZE = 25;

    public const COMPANIES_LIMIT = 200;

    public function __construct(
        private CompanyRepository $companies,
    ) {
    }

    public function findInRule(int $quantityRuleId, int $assignmentId): ?QuantityRuleAssignment
    {
        return QuantityRuleAssignmentQuery::create()->filterByQuantityRuleId($quantityRuleId)->filterById($assignmentId)->findOne();
    }

    /**
     * @return list<int>
     */
    public function groupIds(QuantityRule|int $quantityRule): array
    {
        $ids = [];
        foreach (QuantityRuleAssignmentQuery::create()
            ->filterByQuantityRuleId($quantityRule instanceof QuantityRule ? (int) $quantityRule->getId() : $quantityRule)
            ->filterByCustomerGroupId(null, Criteria::ISNOTNULL)
            ->orderByCustomerGroupId()
            ->find() as $assignment) {
            $ids[] = (int) $assignment->getCustomerGroupId();
        }

        return $ids;
    }

    public function isCustomerAssigned(int $quantityRuleId, int $customerId): bool
    {
        return QuantityRuleAssignmentQuery::create()->filterByQuantityRuleId($quantityRuleId)->filterByCustomerId($customerId)->exists();
    }

    public function isCompanyAssigned(int $quantityRuleId, int $companyId): bool
    {
        return QuantityRuleAssignmentQuery::create()->filterByQuantityRuleId($quantityRuleId)->filterByCompanyId($companyId)->exists();
    }

    public function countCustomers(int $quantityRuleId): int
    {
        return QuantityRuleAssignmentQuery::create()->filterByQuantityRuleId($quantityRuleId)->filterByCustomerId(null, Criteria::ISNOTNULL)->count();
    }

    public function countCompanies(int $quantityRuleId): int
    {
        return QuantityRuleAssignmentQuery::create()->filterByQuantityRuleId($quantityRuleId)->filterByCompanyId(null, Criteria::ISNOTNULL)->count();
    }

    /**
     * @return array{rows: list<array{assignmentId: int, customerId: int, name: string, email: string}>, page: int, lastPage: int}
     */
    public function customersPage(int $quantityRuleId, bool $withIdentity, int $page): array
    {
        $lastPage = max(1, (int) ceil($this->countCustomers($quantityRuleId) / self::CUSTOMERS_PAGE_SIZE));
        $page = min(max(1, $page), $lastPage);

        $assignments = QuantityRuleAssignmentQuery::create()
            ->filterByQuantityRuleId($quantityRuleId)
            ->filterByCustomerId(null, Criteria::ISNOTNULL)
            ->orderById(Criteria::DESC)
            ->offset(($page - 1) * self::CUSTOMERS_PAGE_SIZE)
            ->limit(self::CUSTOMERS_PAGE_SIZE)
            ->find();

        if (!$withIdentity) {
            $rows = [];
            foreach ($assignments as $assignment) {
                $rows[] = ['assignmentId' => (int) $assignment->getId(), 'customerId' => (int) $assignment->getCustomerId(), 'name' => '', 'email' => ''];
            }

            return ['rows' => $rows, 'page' => $page, 'lastPage' => $lastPage];
        }

        $customerIds = [];
        foreach ($assignments as $assignment) {
            $customerIds[] = (int) $assignment->getCustomerId();
        }

        $customers = [];
        if ([] !== $customerIds) {
            foreach (CustomerQuery::create()->filterById($customerIds, Criteria::IN)->find() as $customer) {
                $customers[(int) $customer->getId()] = $customer;
            }
        }

        $rows = [];
        foreach ($assignments as $assignment) {
            $customer = $customers[(int) $assignment->getCustomerId()] ?? null;
            if (null === $customer) {
                continue;
            }

            $rows[] = [
                'assignmentId' => (int) $assignment->getId(),
                'customerId' => (int) $customer->getId(),
                'name' => trim($customer->getFirstname().' '.$customer->getLastname()),
                'email' => (string) $customer->getEmail(),
            ];
        }

        return ['rows' => $rows, 'page' => $page, 'lastPage' => $lastPage];
    }

    /**
     * @return list<array{customerId: int, name: string, email: string}>
     */
    public function searchCustomers(int $quantityRuleId, string $term): array
    {
        $term = trim($term);
        if (mb_strlen($term) < self::SEARCH_MINIMUM_LENGTH) {
            return [];
        }

        $query = BoundedSearch::customersMatching($term);

        $assigned = [];
        foreach (QuantityRuleAssignmentQuery::create()->filterByQuantityRuleId($quantityRuleId)->filterByCustomerId(null, Criteria::ISNOTNULL)->find() as $assignment) {
            $assigned[] = (int) $assignment->getCustomerId();
        }

        if ([] !== $assigned) {
            $query->filterById($assigned, Criteria::NOT_IN);
        }

        $rows = [];
        foreach ($query->orderByLastname()->orderByFirstname()->orderById()->limit(self::SEARCH_LIMIT)->find() as $customer) {
            $rows[] = [
                'customerId' => (int) $customer->getId(),
                'name' => trim($customer->getFirstname().' '.$customer->getLastname()),
                'email' => (string) $customer->getEmail(),
            ];
        }

        return $rows;
    }

    /**
     * @return list<array{assignmentId: int, companyId: int, name: string}>
     */
    public function assignedCompanies(int $quantityRuleId, bool $withIdentity): array
    {
        $assignments = QuantityRuleAssignmentQuery::create()
            ->filterByQuantityRuleId($quantityRuleId)
            ->filterByCompanyId(null, Criteria::ISNOTNULL)
            ->orderById(Criteria::DESC)
            ->limit(self::COMPANIES_LIMIT)
            ->find();

        $names = [];
        if ($withIdentity) {
            $companyIds = [];
            foreach ($assignments as $assignment) {
                $companyIds[] = (int) $assignment->getCompanyId();
            }

            if ([] !== $companyIds) {
                foreach (CompanyQuery::create()->filterById($companyIds, Criteria::IN)->select(['Id', 'Name'])->find() as $row) {
                    $names[(int) $row['Id']] = (string) $row['Name'];
                }
            }
        }

        $rows = [];
        foreach ($assignments as $assignment) {
            $rows[] = ['assignmentId' => (int) $assignment->getId(), 'companyId' => (int) $assignment->getCompanyId(), 'name' => $names[(int) $assignment->getCompanyId()] ?? ''];
        }

        return $rows;
    }

    /**
     * @return list<array{companyId: int, name: string, siret: string}>
     */
    public function searchCompanies(int $quantityRuleId, string $term): array
    {
        $term = trim($term);
        if (mb_strlen($term) < self::SEARCH_MINIMUM_LENGTH) {
            return [];
        }

        $assigned = [];
        foreach (QuantityRuleAssignmentQuery::create()->filterByQuantityRuleId($quantityRuleId)->filterByCompanyId(null, Criteria::ISNOTNULL)->find() as $assignment) {
            $assigned[(int) $assignment->getCompanyId()] = true;
        }

        $rows = [];
        foreach ($this->companies->searchByName($term) as $company) {
            if (isset($assigned[$company['id']])) {
                continue;
            }

            $rows[] = ['companyId' => $company['id'], 'name' => $company['name'], 'siret' => $company['siret']];
        }

        return $rows;
    }
}
