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

namespace BackOfficeDefaultTwigBundle\Controller\Pricing;

use BackOfficeDefaultTwigBundle\Repository\QuantityRuleAssignmentRepository;
use BackOfficeDefaultTwigBundle\Repository\QuantityRuleRepository;
use BackOfficeDefaultTwigBundle\Service\Admin\AdminAccessChecker;
use BackOfficeDefaultTwigBundle\Service\QuantityRule\QuantityRuleRefusedException;
use BackOfficeDefaultTwigBundle\Service\QuantityRule\QuantityRuleWriteGate;
use BackOfficeDefaultTwigBundle\Service\QuantityRule\QuantityRuleWriter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Model\QuantityRule;

#[Route('/admin/pricing/quantity-rules/{quantity_rule_id}/assignments', name: 'admin.pricing.quantity_rule.assignment_', requirements: ['quantity_rule_id' => '\d+'], methods: ['POST'])]
final class QuantityRuleAssignmentController
{
    public const GROUPS_LABEL = 'Quantity rule set assignment to groups';
    public const CUSTOMER_LABEL = 'Quantity rule set assignment to a customer';
    public const COMPANY_LABEL = 'Quantity rule set assignment to a company';
    public const REMOVAL_LABEL = 'Quantity rule set assignment removal';

    public function __construct(
        private readonly AdminAccessChecker $access,
        private readonly QuantityRuleRepository $rules,
        private readonly QuantityRuleAssignmentRepository $assignments,
        private readonly QuantityRuleWriter $writer,
        private readonly QuantityRuleWriteGate $gate,
        private readonly UrlGeneratorInterface $urls,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('/groups', name: 'groups')]
    public function groups(int $quantity_rule_id, Request $request): Response
    {
        $ids = array_values(array_unique(array_map('intval', (array) $request->request->all('group_ids'))));

        return $this->write($quantity_rule_id, $request, self::GROUPS_LABEL, 'Assignments saved.', function (QuantityRule $rule) use ($ids): string {
            $this->writer->syncGroups($rule, $ids);

            return \sprintf('Customer groups of the quantity rule set %s set', $rule->getCode());
        });
    }

    #[Route('/customers/add', name: 'customer_add')]
    public function addCustomer(int $quantity_rule_id, Request $request): Response
    {
        if ($denied = $this->access->check(AdminResources::CUSTOMER, [], AccessManager::VIEW)) {
            return $denied;
        }

        $customerId = (int) $request->request->get('customer_id', 0);

        return $this->write($quantity_rule_id, $request, self::CUSTOMER_LABEL, 'Customer added.', function (QuantityRule $rule) use ($customerId): string {
            $this->writer->assignCustomer($rule, $customerId);

            return \sprintf('Quantity rule set %s assigned to the customer %d', $rule->getCode(), $customerId);
        });
    }

    #[Route('/companies/add', name: 'company_add')]
    public function addCompany(int $quantity_rule_id, Request $request): Response
    {
        if ($denied = $this->access->check(AdminResources::COMPANY, [], AccessManager::VIEW)) {
            return $denied;
        }

        $companyId = (int) $request->request->get('company_id', 0);

        return $this->write($quantity_rule_id, $request, self::COMPANY_LABEL, 'Company added.', function (QuantityRule $rule) use ($companyId): string {
            $this->writer->assignCompany($rule, $companyId);

            return \sprintf('Quantity rule set %s assigned to the company %d', $rule->getCode(), $companyId);
        });
    }

    #[Route('/{assignment_id}/delete', name: 'delete', requirements: ['assignment_id' => '\d+'])]
    public function delete(int $quantity_rule_id, int $assignment_id, Request $request): Response
    {
        return $this->write($quantity_rule_id, $request, self::REMOVAL_LABEL, 'Assignment removed.', function (QuantityRule $rule) use ($assignment_id): string {
            $assignment = $this->assignments->findInRule((int) $rule->getId(), $assignment_id)
                ?? throw new QuantityRuleRefusedException($this->translator->trans('This assignment does not exist.'));

            $this->writer->unassign($assignment);

            return \sprintf('Assignment %d of the quantity rule set %s removed', $assignment_id, $rule->getCode());
        });
    }

    /**
     * @param callable(QuantityRule): string $write
     */
    private function write(int $quantityRuleId, Request $request, string $label, string $success, callable $write): Response
    {
        $back = $this->urls->generate('admin.pricing.quantity_rule.view', ['quantity_rule_id' => $quantityRuleId, 'tab' => 'assignments']);

        return $this->gate->run($request, AccessManager::UPDATE, $label, $back, $quantityRuleId, $success, function () use ($quantityRuleId, $write): string {
            $rule = $this->rules->find($quantityRuleId)
                ?? throw new QuantityRuleRefusedException($this->translator->trans('This quantity rule set does not exist.'));

            return $write($rule);
        });
    }
}
