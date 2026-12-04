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

use BackOfficeDefaultTwigBundle\Form\Pricing\QuantityRuleType;
use BackOfficeDefaultTwigBundle\Repository\CustomerGroupRepository;
use BackOfficeDefaultTwigBundle\Repository\QuantityRuleAssignmentRepository;
use BackOfficeDefaultTwigBundle\Repository\QuantityRuleItemRepository;
use BackOfficeDefaultTwigBundle\Repository\QuantityRuleRepository;
use BackOfficeDefaultTwigBundle\Service\Admin\AdminAccessChecker;
use BackOfficeDefaultTwigBundle\Service\Admin\AdminFormErrorRenderer;
use BackOfficeDefaultTwigBundle\Service\Admin\AdminFormValidator;
use BackOfficeDefaultTwigBundle\Service\Admin\AdminLogger;
use BackOfficeDefaultTwigBundle\Service\CatalogRestriction\BoundedSearch;
use BackOfficeDefaultTwigBundle\Service\I18n\EditLocaleResolver;
use BackOfficeDefaultTwigBundle\Service\QuantityRule\QuantityRuleItemPresenter;
use BackOfficeDefaultTwigBundle\Service\QuantityRule\QuantityRuleListPresenter;
use BackOfficeDefaultTwigBundle\Service\QuantityRule\QuantityRuleRefusedException;
use BackOfficeDefaultTwigBundle\Service\QuantityRule\QuantityRuleWriteGate;
use BackOfficeDefaultTwigBundle\Service\QuantityRule\QuantityRuleWriter;
use BackOfficeDefaultTwigBundle\Service\SaleUnit\RestrictedAdminGuard;
use BackOfficeDefaultTwigBundle\UiComponents\DataTable\ListSort;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Form\Exception\FormValidationException;
use Thelia\Model\ProductQuery;
use Thelia\Model\QuantityRule;

#[Route('/admin/pricing/quantity-rules', name: 'admin.pricing.quantity_rule.')]
final class QuantityRuleController
{
    public const DELETION_LABEL = 'Quantity rule set deletion';
    public const CREATION_LABEL = 'Quantity rule set creation';
    public const UPDATE_LABEL = 'Quantity rule set update';

    public const TABS = ['settings', 'items', 'assignments'];

    private const RESOURCE = QuantityRuleWriteGate::RESOURCE;
    private const LIST_ROUTE = 'admin.pricing.quantity_rule.list';
    private const VIEW_ROUTE = 'admin.pricing.quantity_rule.view';
    private const LIST_TEMPLATE = '@BackOfficeDefaultTwig/pricing/quantity-rule/list.html.twig';
    private const VIEW_TEMPLATE = '@BackOfficeDefaultTwig/pricing/quantity-rule/view.html.twig';
    private const CREATION_FORM = 'thelia_quantity_rule_creation';
    private const MODIFICATION_FORM = 'thelia_quantity_rule_modification';

    public function __construct(
        private readonly AdminAccessChecker $access,
        private readonly AdminFormValidator $validator,
        private readonly AdminFormErrorRenderer $errorRenderer,
        private readonly AdminLogger $adminLogger,
        private readonly QuantityRuleRepository $rules,
        private readonly QuantityRuleItemRepository $items,
        private readonly QuantityRuleAssignmentRepository $assignments,
        private readonly CustomerGroupRepository $customerGroups,
        private readonly QuantityRuleWriter $writer,
        private readonly QuantityRuleWriteGate $gate,
        private readonly QuantityRuleListPresenter $presenter,
        private readonly QuantityRuleItemPresenter $itemPresenter,
        private readonly BoundedSearch $search,
        private readonly EditLocaleResolver $editLocale,
        private readonly RestrictedAdminGuard $restricted,
        private readonly FormFactoryInterface $formFactory,
        private readonly \Twig\Environment $twig,
        private readonly UrlGeneratorInterface $urls,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('', name: 'list', methods: ['GET'])]
    public function list(Request $request): Response
    {
        if ($denied = $this->access->check(self::RESOURCE, [], AccessManager::VIEW)) {
            return $denied;
        }

        $sort = ListSort::fromRequest($request, QuantityRuleRepository::SORTABLE_FIELDS, 'priority');
        $filters = [
            'q' => trim((string) $request->query->get('q', '')),
            'active' => match ((string) $request->query->get('active')) {
                '1' => true,
                '0' => false,
                default => null,
            },
        ];

        $result = $this->rules->search(
            '' === $filters['q'] ? null : $filters['q'],
            $filters['active'],
            $sort->field,
            $sort->direction,
            (int) $request->query->get('page', 1),
            $request->getLocale(),
        );

        return new Response($this->twig->render(self::LIST_TEMPLATE, [
            'rows' => $this->presenter->rows($result['rows']),
            'total' => $result['total'],
            'current_page' => $result['page'],
            'last_page' => $result['lastPage'],
            'filters' => $filters,
            'create_form' => $this->creationForm($request->getLocale())->createView(),
            'sort_field' => $sort->field,
            'sort_direction' => $sort->direction,
            'can_write' => !$this->restricted->isRestricted(),
        ]));
    }

    #[Route('/create', name: 'create', methods: ['POST'])]
    public function create(Request $request): Response
    {
        if ($denied = $this->access->check(self::RESOURCE, [], AccessManager::CREATE)) {
            return $denied;
        }

        if ($denied = $this->restricted->denyIfRestricted(self::RESOURCE, AccessManager::CREATE)) {
            return $denied;
        }

        $listRedirect = new RedirectResponse($this->urls->generate(self::LIST_ROUTE));
        $form = $this->creationForm($request->getLocale());

        try {
            $data = $this->validator->validate($form)->getData();
            $rule = $this->write(null, $data);
        } catch (FormValidationException|QuantityRuleRefusedException $refusal) {
            $this->errorRenderer->refuse($this->translator->trans(self::CREATION_LABEL), $refusal->getMessage(), null, $refusal);

            return $listRedirect;
        } catch (\Throwable $failure) {
            $this->errorRenderer->refuse($this->translator->trans(self::CREATION_LABEL), $this->translator->trans(QuantityRuleWriteGate::GENERIC_FAILURE), null, $failure);

            return $listRedirect;
        }

        $this->adminLogger->log(self::RESOURCE, AccessManager::CREATE, \sprintf('Quantity rule set %s created', $rule->getCode()), (int) $rule->getId());

        return new RedirectResponse($this->urls->generate(self::VIEW_ROUTE, ['quantity_rule_id' => $rule->getId()]));
    }

    #[Route('/{quantity_rule_id}', name: 'view', methods: ['GET'], requirements: ['quantity_rule_id' => '\d+'])]
    public function view(int $quantity_rule_id, Request $request): Response
    {
        if ($denied = $this->access->check(self::RESOURCE, [], AccessManager::VIEW)) {
            return $denied;
        }

        $rule = $this->rules->find($quantity_rule_id);
        if (null === $rule) {
            return new RedirectResponse($this->urls->generate(self::LIST_ROUTE));
        }

        $tab = (string) $request->query->get('tab', 'items');
        $tab = \in_array($tab, self::TABS, true) ? $tab : 'items';

        $editLang = $this->editLocale->resolveFromRequest($request);
        $locale = $editLang->getLocale() ?? 'en_US';

        $context = [
            'quantity_rule' => $rule->setLocale($locale),
            'tab' => $tab,
            'can_write' => !$this->restricted->isRestricted(),
            'edit_language_id' => (int) $editLang->getId(),
            'item_count' => $this->rules->countItems($quantity_rule_id),
            'assignment_count' => $this->rules->countAssignments($quantity_rule_id),
        ];

        if ('settings' === $tab) {
            $context['form'] = $this->modificationForm($rule, $locale)->createView();
        }

        if ('items' === $tab) {
            $context += $this->itemsContext($quantity_rule_id, $request);
        }

        if ('assignments' === $tab) {
            $context += $this->assignmentsContext($quantity_rule_id, $request);
        }

        return new Response($this->twig->render(self::VIEW_TEMPLATE, $context));
    }

    #[Route('/{quantity_rule_id}/save', name: 'save', methods: ['POST'], requirements: ['quantity_rule_id' => '\d+'])]
    public function save(int $quantity_rule_id, Request $request): Response
    {
        if ($denied = $this->access->check(self::RESOURCE, [], AccessManager::UPDATE)) {
            return $denied;
        }

        if ($denied = $this->restricted->denyIfRestricted(self::RESOURCE, AccessManager::UPDATE)) {
            return $denied;
        }

        $rule = $this->rules->find($quantity_rule_id);
        if (null === $rule) {
            return new RedirectResponse($this->urls->generate(self::LIST_ROUTE));
        }

        $redirect = new RedirectResponse($this->urls->generate(self::VIEW_ROUTE, ['quantity_rule_id' => $quantity_rule_id, 'tab' => 'settings']));
        $form = $this->formFactory->createNamed(self::MODIFICATION_FORM, QuantityRuleType::class, null, ['include_id' => true]);

        try {
            $data = $this->validator->validate($form)->getData();
            $this->write($rule, $data);
        } catch (FormValidationException|QuantityRuleRefusedException $refusal) {
            $this->errorRenderer->refuse($this->translator->trans(self::UPDATE_LABEL), $refusal->getMessage(), null, $refusal);

            return $redirect;
        } catch (\Throwable $failure) {
            $this->errorRenderer->refuse($this->translator->trans(self::UPDATE_LABEL), $this->translator->trans(QuantityRuleWriteGate::GENERIC_FAILURE), null, $failure);

            return $redirect;
        }

        $this->adminLogger->log(self::RESOURCE, AccessManager::UPDATE, \sprintf('Quantity rule set %s updated', $rule->getCode()), $quantity_rule_id);

        return $redirect;
    }

    #[Route('/delete', name: 'delete', methods: ['POST'])]
    public function delete(Request $request): Response
    {
        $quantityRuleId = (int) $request->request->get('quantity_rule_id', 0);
        $rule = $this->rules->find($quantityRuleId);

        return $this->gate->run($request, AccessManager::DELETE, self::DELETION_LABEL, $this->urls->generate(self::LIST_ROUTE), $quantityRuleId > 0 ? $quantityRuleId : null, 'Quantity rule set deleted.', function () use ($rule): string {
            if (null === $rule) {
                throw new QuantityRuleRefusedException($this->translator->trans('This quantity rule set does not exist.'));
            }

            $code = (string) $rule->getCode();
            $this->writer->delete($rule);

            return \sprintf('Quantity rule set %s deleted', $code);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function itemsContext(int $quantityRuleId, Request $request): array
    {
        $locale = $request->getLocale();
        $search = trim((string) $request->query->get('q', ''));
        $result = $this->items->search($quantityRuleId, '' === $search ? null : $search, (int) $request->query->get('page', 1), $locale);

        $productSearch = trim((string) $request->query->get('product_search', ''));
        $pickedId = (int) $request->query->get('pick_product', 0);
        $picked = $pickedId > 0 ? ProductQuery::create()->findPk($pickedId) : null;
        $combinations = [];
        if (null !== $picked) {
            foreach ($this->items->saleElementsOf($pickedId, null) as $saleElement) {
                $combinations[] = ['id' => (int) $saleElement->getId(), 'reference' => (string) $saleElement->getRef()];
            }
        }

        return [
            'items' => $this->itemPresenter->rows($result['rows'], $locale),
            'items_total' => $result['total'],
            'current_page' => $result['page'],
            'last_page' => $result['lastPage'],
            'search' => $search,
            'product_search' => $productSearch,
            'product_search_minimum' => BoundedSearch::MINIMUM_LENGTH,
            'product_search_limit' => BoundedSearch::LIMIT,
            'product_search_too_short' => '' !== $productSearch && !BoundedSearch::accepts($productSearch),
            'product_results' => $this->search->products($productSearch, $locale),
            'picked_product' => null === $picked ? null : ['id' => $pickedId, 'reference' => (string) $picked->getRef(), 'combinations' => $combinations],
            'packaging_choices' => $this->itemPresenter->packagingChoices($locale),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function assignmentsContext(int $quantityRuleId, Request $request): array
    {
        $canPickCustomers = $this->access->canView(AdminResources::CUSTOMER);
        $canPickCompanies = $this->access->canView(AdminResources::COMPANY);
        $customerTerm = $canPickCustomers ? trim((string) $request->query->get('customer_search', '')) : '';
        $companyTerm = $canPickCompanies ? trim((string) $request->query->get('company_search', '')) : '';
        $minimum = QuantityRuleAssignmentRepository::SEARCH_MINIMUM_LENGTH;
        $assigned = $this->assignments->customersPage($quantityRuleId, $canPickCustomers, (int) $request->query->get('assigned_page', 1));

        return [
            'can_pick_customers' => $canPickCustomers,
            'can_pick_companies' => $canPickCompanies,
            'assigned_page' => $assigned['page'],
            'assigned_last_page' => $assigned['lastPage'],
            'group_choices' => $this->customerGroups->findChoices($request->getLocale()),
            'assigned_group_ids' => $this->assignments->groupIds($quantityRuleId),
            'assigned_customers' => $assigned['rows'],
            'assigned_customers_total' => $this->assignments->countCustomers($quantityRuleId),
            'assigned_companies' => $this->assignments->assignedCompanies($quantityRuleId, $canPickCompanies),
            'search_minimum' => $minimum,
            'search_limit' => QuantityRuleAssignmentRepository::SEARCH_LIMIT,
            'customer_search' => $customerTerm,
            'customer_search_too_short' => '' !== $customerTerm && mb_strlen($customerTerm) < $minimum,
            'customer_results' => $this->assignments->searchCustomers($quantityRuleId, $customerTerm),
            'company_search' => $companyTerm,
            'company_search_too_short' => '' !== $companyTerm && mb_strlen($companyTerm) < $minimum,
            'company_results' => $this->assignments->searchCompanies($quantityRuleId, $companyTerm),
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    private function write(?QuantityRule $rule, array $data): QuantityRule
    {
        return $this->writer->save(
            $rule,
            (string) $data['code'],
            (int) ($data['priority'] ?? 100),
            (bool) ($data['active'] ?? false),
            (string) $data['locale'],
            isset($data['title']) ? (string) $data['title'] : null,
        );
    }

    private function creationForm(string $locale): FormInterface
    {
        return $this->formFactory->createNamed(self::CREATION_FORM, QuantityRuleType::class, [
            'locale' => $locale,
            'priority' => 100,
            'active' => true,
        ]);
    }

    private function modificationForm(QuantityRule $rule, string $editLocale): FormInterface
    {
        return $this->formFactory->createNamed(self::MODIFICATION_FORM, QuantityRuleType::class, [
            'id' => (int) $rule->getId(),
            'locale' => $editLocale,
            'code' => $rule->getCode(),
            'title' => $rule->getTitle(),
            'priority' => (int) $rule->getPriority(),
            'active' => 1 === $rule->getActive(),
        ], ['include_id' => true]);
    }
}
