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

use BackOfficeDefaultTwigBundle\Repository\CustomerGroupRepository;
use BackOfficeDefaultTwigBundle\Repository\QuantityRuleAssignmentRepository;
use BackOfficeDefaultTwigBundle\Repository\QuantityRuleItemRepository;
use BackOfficeDefaultTwigBundle\Repository\QuantityRuleRepository;
use BackOfficeDefaultTwigBundle\Service\Product\ProductQuantityDefaults;
use Propel\Runtime\Connection\ConnectionInterface;
use Propel\Runtime\Propel;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Contracts\Translation\TranslatorInterface;
use Thelia\Domain\Catalog\Quantity\InvalidQuantityRuleException;
use Thelia\Domain\Catalog\Quantity\QuantityConstraints;
use Thelia\Domain\Catalog\Quantity\QuantityRule as DomainQuantityRule;
use Thelia\Domain\Catalog\Quantity\UnreadableQuantityException;
use Thelia\Model\CompanyQuery;
use Thelia\Model\CustomerQuery;
use Thelia\Model\Map\QuantityRuleTableMap;
use Thelia\Model\ProductQuery;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Model\QuantityRule;
use Thelia\Model\QuantityRuleAssignment;
use Thelia\Model\QuantityRuleAssignmentQuery;
use Thelia\Model\QuantityRuleItem;

final readonly class QuantityRuleWriter
{
    public function __construct(
        private QuantityRuleRepository $rules,
        private QuantityRuleItemRepository $items,
        private QuantityRuleAssignmentRepository $assignments,
        private CustomerGroupRepository $customerGroups,
        private ProductQuantityDefaults $constraintsReader,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @throws QuantityRuleRefusedException
     */
    public function save(?QuantityRule $rule, string $code, int $priority, bool $active, string $locale, ?string $title): QuantityRule
    {
        $code = trim($code);
        $isNew = null === $rule;
        $rule ??= new QuantityRule();

        if ($this->rules->isCodeTaken($code, $isNew ? null : (int) $rule->getId())) {
            throw new QuantityRuleRefusedException($this->translator->trans('This code is already used by another quantity rule set.'));
        }

        $this->inTransaction(static function (ConnectionInterface $connection) use ($rule, $code, $priority, $active, $locale, $title): void {
            $rule
                ->setCode($code)
                ->setPriority($priority)
                ->setActive($active ? 1 : 0)
                ->setLocale($locale)
                ->setTitle(null === $title || '' === trim($title) ? null : trim($title))
                ->save($connection);
        });

        return $rule;
    }

    public function delete(QuantityRule $rule): void
    {
        $rule->delete();
    }

    /**
     * @throws QuantityRuleRefusedException
     */
    public function readConstraints(InputBag $form): QuantityConstraints
    {
        try {
            return $this->constraintsReader->read($form);
        } catch (InvalidQuantityRuleException|UnreadableQuantityException $refusal) {
            throw new QuantityRuleRefusedException($refusal->getMessage(), 0, $refusal);
        }
    }

    /**
     * @throws QuantityRuleRefusedException
     */
    public function saveItem(QuantityRule $rule, ?QuantityRuleItem $item, ?int $productId, ?int $saleElementId, QuantityConstraints $constraints): QuantityRuleItem
    {
        if (null === $item) {
            if ((null === $productId) === (null === $saleElementId)) {
                throw new QuantityRuleRefusedException($this->translator->trans('A line targets a product or a combination, not both.'));
            }

            if (null !== $productId && !ProductQuery::create()->filterById($productId)->exists()) {
                throw new QuantityRuleRefusedException($this->translator->trans('The product does not exist.'));
            }

            if (null !== $saleElementId && !ProductSaleElementsQuery::create()->filterById($saleElementId)->exists()) {
                throw new QuantityRuleRefusedException($this->translator->trans('The combination does not exist.'));
            }

            if ($this->items->isTargetTaken((int) $rule->getId(), $productId, $saleElementId)) {
                throw new QuantityRuleRefusedException($this->translator->trans('This quantity rule set already has a line for this product or combination.'));
            }

            $item = new QuantityRuleItem();
            $item->setQuantityRuleId((int) $rule->getId())->setProductId($productId)->setProductSaleElementsId($saleElementId);
        } else {
            $productId = $item->getProductId();
            $saleElementId = $item->getProductSaleElementsId();
        }

        $this->assertSellable($constraints, $productId, $saleElementId);

        $constraints->applyToQuantityRuleItem($item);
        $this->inTransaction(static function (ConnectionInterface $connection) use ($item): void {
            $item->save($connection);
        });

        return $item;
    }

    public function deleteItem(QuantityRuleItem $item): void
    {
        $item->delete();
    }

    /**
     * @param list<int> $groupIds
     */
    public function syncGroups(QuantityRule $rule, array $groupIds): void
    {
        $wanted = $this->customerGroups->existingIds($groupIds);
        $current = $this->assignments->groupIds($rule);

        $this->inTransaction(static function (ConnectionInterface $connection) use ($rule, $wanted, $current): void {
            foreach (array_diff($current, $wanted) as $groupId) {
                foreach (QuantityRuleAssignmentQuery::create()->filterByQuantityRuleId((int) $rule->getId())->filterByCustomerGroupId($groupId)->find($connection) as $assignment) {
                    $assignment->delete($connection);
                }
            }

            foreach (array_diff($wanted, $current) as $groupId) {
                (new QuantityRuleAssignment())->setQuantityRuleId((int) $rule->getId())->setCustomerGroupId($groupId)->save($connection);
            }
        });
    }

    /**
     * @throws QuantityRuleRefusedException
     */
    public function assignCustomer(QuantityRule $rule, int $customerId): QuantityRuleAssignment
    {
        if (!CustomerQuery::create()->filterById($customerId)->exists()) {
            throw new QuantityRuleRefusedException($this->translator->trans('The customer does not exist.'));
        }

        if ($this->assignments->isCustomerAssigned((int) $rule->getId(), $customerId)) {
            throw new QuantityRuleRefusedException($this->translator->trans('This quantity rule set is already assigned to this customer.'));
        }

        $assignment = (new QuantityRuleAssignment())->setQuantityRuleId((int) $rule->getId())->setCustomerId($customerId);
        $assignment->save();

        return $assignment;
    }

    /**
     * @throws QuantityRuleRefusedException
     */
    public function assignCompany(QuantityRule $rule, int $companyId): QuantityRuleAssignment
    {
        if (!CompanyQuery::create()->filterById($companyId)->exists()) {
            throw new QuantityRuleRefusedException($this->translator->trans('The company does not exist.'));
        }

        if ($this->assignments->isCompanyAssigned((int) $rule->getId(), $companyId)) {
            throw new QuantityRuleRefusedException($this->translator->trans('This quantity rule set is already assigned to this company.'));
        }

        $assignment = (new QuantityRuleAssignment())->setQuantityRuleId((int) $rule->getId())->setCompanyId($companyId);
        $assignment->save();

        return $assignment;
    }

    public function unassign(QuantityRuleAssignment $assignment): void
    {
        $assignment->delete();
    }

    /**
     * @throws QuantityRuleRefusedException
     */
    private function assertSellable(QuantityConstraints $constraints, ?int $productId, ?int $saleElementId): void
    {
        foreach ($this->items->saleElementsOf($productId, $saleElementId) as $saleElement) {
            $effective = $constraints->over(DomainQuantityRule::catalogConstraintsOf($saleElement));
            if (null !== $effective->packagingQuantity && null === $effective->packagingCode) {
                throw new QuantityRuleRefusedException($this->translator->trans('Choose what the packaging is: a box, a carton…'));
            }

            try {
                DomainQuantityRule::measureOf($saleElement)->withConstraints($effective);
            } catch (InvalidQuantityRuleException $refusal) {
                throw new QuantityRuleRefusedException(\sprintf('%s (%s)', $refusal->getMessage(), $saleElement->getRef()), 0, $refusal);
            }
        }
    }

    private function inTransaction(callable $write): void
    {
        $connection = Propel::getConnection(QuantityRuleTableMap::DATABASE_NAME);
        $connection->beginTransaction();

        try {
            $write($connection);
            $connection->commit();
        } catch (\Throwable $failure) {
            $connection->rollBack();

            throw $failure;
        }
    }
}
