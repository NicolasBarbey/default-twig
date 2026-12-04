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

use BackOfficeDefaultTwigBundle\Service\SaleUnit\RestrictedAdminGuard;
use BackOfficeDefaultTwigBundle\UiComponents\DataTable\RowAction;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;

final readonly class QuantityRuleListPresenter
{
    public function __construct(
        private UrlGeneratorInterface $urls,
        private TranslatorInterface $translator,
        private RestrictedAdminGuard $restricted,
    ) {
    }

    /**
     * @param list<array<string, mixed>> $rules the rows of QuantityRuleRepository::search()
     *
     * @return list<array<string, mixed>>
     */
    public function rows(array $rules): array
    {
        $rows = [];
        foreach ($rules as $rule) {
            $rows[] = $this->row($rule);
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $rule
     *
     * @return array<string, mixed>
     */
    private function row(array $rule): array
    {
        $id = (int) $rule['id'];

        $actions = [
            new RowAction(
                kind: 'edit',
                label: $this->translator->trans('Edit'),
                href: $this->urls->generate('admin.pricing.quantity_rule.view', ['quantity_rule_id' => $id]),
                grantedAttribute: AccessManager::VIEW,
                grantedSubject: AdminResources::PRODUCT,
            ),
            new RowAction(
                kind: 'delete',
                label: $this->translator->trans('Delete'),
                modalTarget: '#quantity-rule-delete-modal',
                grantedAttribute: AccessManager::DELETE,
                grantedSubject: AdminResources::PRODUCT,
                dataAttributes: ['quantity-rule-id' => $id, 'quantity-rule-label' => (string) $rule['code']],
            ),
        ];

        return [
            'id' => $id,
            'code' => (string) $rule['code'],
            'title' => (string) $rule['title'],
            'priority' => (int) $rule['priority'],
            'active' => $rule['active'] ? 'active' : 'inactive',
            'active_label' => $rule['active'] ? $this->translator->trans('Active') : $this->translator->trans('Inactive'),
            'items' => (int) $rule['items'],
            'assignments' => (int) $rule['assignments'],
            '_actions' => $this->restricted->isRestricted() ? \array_slice($actions, 0, 1) : $actions,
        ];
    }
}
