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

namespace BackOfficeDefaultTwigBundle\Controller\Configuration;

use BackOfficeDefaultTwigBundle\Form\Configuration\OrderReturnSettingsType;
use BackOfficeDefaultTwigBundle\Repository\OrderStatusRepository;
use BackOfficeDefaultTwigBundle\Service\Admin\AdminAccessChecker;
use BackOfficeDefaultTwigBundle\Service\Admin\AdminFlash;
use BackOfficeDefaultTwigBundle\Service\Admin\AdminFormErrorRenderer;
use BackOfficeDefaultTwigBundle\Service\Admin\AdminFormValidator;
use BackOfficeDefaultTwigBundle\Service\Admin\AdminLogger;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Thelia\Action\OrderReturn;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\OrderReturn\Service\ReturnEligibilityChecker;
use Thelia\Model\ConfigQuery;
use Twig\Environment;

/**
 * The settings of the product returns. This screen is what switches the feature on, so it
 * is reachable while the feature is off, on the access right of the return reasons.
 */
#[Route('/admin/configuration/order-returns', name: 'admin.order-return-settings.')]
final class OrderReturnSettingsController
{
    private const RESOURCE = AdminResources::ORDER_RETURN_REASON;
    private const FORM_NAME = 'thelia_order_return_settings';
    private const TEMPLATE = '@BackOfficeDefaultTwig/configuration/order-return-settings/index.html.twig';

    public function __construct(
        private readonly AdminAccessChecker $access,
        private readonly AdminFormValidator $validator,
        private readonly AdminFormErrorRenderer $errorRenderer,
        private readonly AdminLogger $adminLogger,
        private readonly AdminFlash $flash,
        private readonly FormFactoryInterface $formFactory,
        private readonly UrlGeneratorInterface $urls,
        private readonly TranslatorInterface $translator,
        private readonly OrderStatusRepository $orderStatuses,
        private readonly Environment $twig,
    ) {
    }

    #[Route('', name: 'default', methods: ['GET'])]
    public function show(Request $request): Response
    {
        if ($denied = $this->access->check(self::RESOURCE, [], AccessManager::VIEW)) {
            return $denied;
        }

        return new Response($this->twig->render(self::TEMPLATE, [
            'form' => $this->createForm($request)->createView(),
        ]));
    }

    #[Route('/save', name: 'save', methods: ['POST'])]
    public function save(Request $request): Response
    {
        if ($denied = $this->access->check(self::RESOURCE, [], AccessManager::UPDATE)) {
            return $denied;
        }

        $form = $this->createForm($request);

        try {
            $data = $this->validator->validate($form)->getData();

            ConfigQuery::write(ReturnEligibilityChecker::ENABLED_CONFIG_KEY, $data[OrderReturnSettingsType::FIELD_ENABLED] ? '1' : '0', false);
            ConfigQuery::write(ReturnEligibilityChecker::WINDOW_CONFIG_KEY, (string) $data[OrderReturnSettingsType::FIELD_WINDOW_DAYS], false);
            ConfigQuery::write(ReturnEligibilityChecker::ORDER_STATUSES_CONFIG_KEY, implode(',', $data[OrderReturnSettingsType::FIELD_ORDER_STATUSES] ?? []), false);
            ConfigQuery::write(ReturnEligibilityChecker::CUMULATIVE_QUANTITY_CONFIG_KEY, $data[OrderReturnSettingsType::FIELD_CUMULATIVE_QUANTITY] ? '1' : '0', false);
            ConfigQuery::write(OrderReturn::RESTOCK_MODE_CONFIG_KEY, (string) $data[OrderReturnSettingsType::FIELD_RESTOCK_MODE], false);
            ConfigQuery::write(ReturnEligibilityChecker::UNANSWERED_REQUEST_DAYS_CONFIG_KEY, (string) $data[OrderReturnSettingsType::FIELD_UNANSWERED_REQUEST_DAYS], false);

            $this->adminLogger->log(self::RESOURCE, AccessManager::UPDATE, 'Return settings changed', null);
            $this->flash->add($request, 'success', $this->translator->trans('Configuration saved successfully.'));
        } catch (\Throwable $exception) {
            $this->errorRenderer->fail(
                $this->translator->trans('Return settings failed.'),
                $exception,
                $form,
            );
        }

        return new RedirectResponse($this->urls->generate('admin.order-return-settings.default'));
    }

    private function createForm(Request $request): FormInterface
    {
        return $this->formFactory->createNamed(
            self::FORM_NAME,
            OrderReturnSettingsType::class,
            self::readData(),
            ['order_status_choices' => $this->orderStatusChoices($request->getLocale())],
        );
    }

    /**
     * @return array<string, string> status code by title, the code standing for the title when it has none
     */
    private function orderStatusChoices(string $locale): array
    {
        $choices = [];

        foreach ($this->orderStatuses->findLocalized($locale) as $status) {
            $code = (string) $status->getCode();
            $title = (string) $status->getTitle();

            $choices[$title !== '' ? $title : $code] = $code;
        }

        return $choices;
    }

    /**
     * What is stored, a missing key reading as its default: a stored '0' is a value.
     *
     * @return array<string, mixed>
     */
    private static function readData(): array
    {
        $restockMode = (string) ConfigQuery::read(OrderReturn::RESTOCK_MODE_CONFIG_KEY, OrderReturn::RESTOCK_MODE_RESELLABLE);
        $codes = array_filter(array_map('trim', explode(',', (string) ConfigQuery::read(ReturnEligibilityChecker::ORDER_STATUSES_CONFIG_KEY, ''))));

        return [
            OrderReturnSettingsType::FIELD_ENABLED => '1' === ConfigQuery::read(ReturnEligibilityChecker::ENABLED_CONFIG_KEY, '0'),
            OrderReturnSettingsType::FIELD_WINDOW_DAYS => (int) ConfigQuery::read(ReturnEligibilityChecker::WINDOW_CONFIG_KEY, (string) ReturnEligibilityChecker::DEFAULT_WINDOW_DAYS),
            OrderReturnSettingsType::FIELD_ORDER_STATUSES => $codes,
            OrderReturnSettingsType::FIELD_CUMULATIVE_QUANTITY => '0' !== ConfigQuery::read(ReturnEligibilityChecker::CUMULATIVE_QUANTITY_CONFIG_KEY, '1'),
            OrderReturnSettingsType::FIELD_RESTOCK_MODE => \in_array($restockMode, [OrderReturn::RESTOCK_MODE_AUTO, OrderReturn::RESTOCK_MODE_RESELLABLE, OrderReturn::RESTOCK_MODE_NEVER], true)
                ? $restockMode
                : OrderReturn::RESTOCK_MODE_RESELLABLE,
            OrderReturnSettingsType::FIELD_UNANSWERED_REQUEST_DAYS => (int) ConfigQuery::read(ReturnEligibilityChecker::UNANSWERED_REQUEST_DAYS_CONFIG_KEY, (string) ReturnEligibilityChecker::DEFAULT_UNANSWERED_REQUEST_DAYS),
        ];
    }
}
