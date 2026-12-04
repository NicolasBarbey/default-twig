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

namespace BackOfficeDefaultTwigBundle\Controller\Catalog;

use BackOfficeDefaultTwigBundle\Service\Admin\AdminAccessChecker;
use BackOfficeDefaultTwigBundle\Service\Admin\AdminFlash;
use BackOfficeDefaultTwigBundle\Service\Admin\AdminLogger;
use BackOfficeDefaultTwigBundle\Service\Product\AcceptedQuantities;
use BackOfficeDefaultTwigBundle\Service\Product\ProductQuantityDefaults;
use BackOfficeDefaultTwigBundle\Service\SaleUnit\RestrictedAdminGuard;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Exception\TokenAuthenticationException;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\Catalog\Quantity\InvalidQuantityRuleException;
use Thelia\Domain\Catalog\Quantity\PackagingCode;
use Thelia\Domain\Catalog\Quantity\QuantityConstraints;
use Thelia\Domain\Catalog\Quantity\QuantityRuleMode;
use Thelia\Domain\Catalog\Quantity\QuantityScale;
use Thelia\Domain\Catalog\Quantity\UnreadableQuantityException;
use Thelia\Model\ConfigQuery;
use Thelia\Model\ProductQuery;
use Thelia\Tools\TokenProvider;
use Twig\Environment;

final class ProductQuantityDefaultsController
{
    private const RESOURCE = AdminResources::PRODUCT;

    public function __construct(
        private readonly AdminAccessChecker $access,
        private readonly AdminLogger $adminLogger,
        private readonly AdminFlash $flashes,
        private readonly ProductQuantityDefaults $defaults,
        private readonly AcceptedQuantities $acceptedQuantities,
        private readonly RestrictedAdminGuard $restricted,
        private readonly Environment $twig,
        private readonly UrlGeneratorInterface $urls,
        private readonly TokenProvider $tokens,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('/admin/products/quantity-defaults/panel', name: 'admin.product.quantity-defaults.panel', methods: ['GET'])]
    public function panel(Request $request): Response
    {
        if ($denied = $this->access->check(self::RESOURCE, [], AccessManager::VIEW)) {
            return $denied;
        }

        $productId = (int) ($request->attributes->get('product_id') ?? $request->query->get('product_id', 0));
        $product = ProductQuery::create()->findPk($productId);

        if (null === $product) {
            return new Response('', Response::HTTP_NO_CONTENT);
        }

        $locale = $request->getLocale();
        $defaults = QuantityConstraints::fromProduct($product);

        return new Response($this->twig->render('@BackOfficeDefaultTwig/catalog/product/_quantity_defaults.html.twig', [
            'product_id' => $productId,
            'values' => $this->values($defaults, $locale),
            'packaging_choices' => array_map(
                static fn (PackagingCode $packaging): array => ['code' => $packaging->value, 'label' => $packaging->label($locale)],
                PackagingCode::cases(),
            ),
            'accepted' => $this->accepted($defaults, $locale),
            'rounds_up' => QuantityRuleMode::RoundUp === QuantityRuleMode::fromConfig(ConfigQuery::read(QuantityRuleMode::CONFIG_KEY)),
            'can_edit' => !$this->restricted->isRestricted() && $this->access->can(self::RESOURCE, AccessManager::UPDATE),
        ]));
    }

    #[Route('/admin/product/quantity-defaults/save', name: 'admin.product.quantity-defaults.save', methods: ['POST'])]
    public function save(Request $request): Response
    {
        if ($denied = $this->access->check(self::RESOURCE, [], AccessManager::UPDATE)) {
            return $denied;
        }

        if ($denied = $this->restricted->denyIfRestricted(self::RESOURCE, AccessManager::UPDATE)) {
            return $denied;
        }

        $form = $request->request;
        $productId = (int) $form->get('product_id', 0);
        $product = ProductQuery::create()->findPk($productId);

        if (null === $product) {
            return new RedirectResponse($this->urls->generate('admin.products.default'));
        }

        $redirect = new RedirectResponse($this->urls->generate('admin.products.update', ['product_id' => $productId, 'current_tab' => 'pse']).'#quantity-defaults');

        try {
            $this->tokens->checkToken((string) $form->get('_token', ''));
        } catch (TokenAuthenticationException) {
            $this->flashes->add($request, 'danger', $this->translator->trans('Invalid security token, please try again.'));

            return $redirect;
        }

        try {
            $this->defaults->save($product, $this->defaults->read($form));
        } catch (InvalidQuantityRuleException|UnreadableQuantityException $refusal) {
            $this->flashes->add($request, 'danger', $this->translator->trans('The quantity rules of the product were not saved: %reason%', ['%reason%' => $refusal->getMessage()]));

            return $redirect;
        }

        $this->adminLogger->log(self::RESOURCE, AccessManager::UPDATE, \sprintf('Quantity rules of product %d saved', $productId), $productId);
        $this->flashes->add($request, 'success', $this->translator->trans('The quantity rules of the product have been saved.'));

        return $redirect;
    }

    /**
     * @return array<string, string>
     */
    private function values(QuantityConstraints $defaults, string $locale): array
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
            ProductQuantityDefaults::MIN_QUANTITY => $written($defaults->minQuantity),
            ProductQuantityDefaults::QUANTITY_STEP => $written($defaults->step),
            ProductQuantityDefaults::MAX_QUANTITY => $written($defaults->maxQuantity),
            ProductQuantityDefaults::PACKAGING_QUANTITY => $written($defaults->packagingQuantity),
            ProductQuantityDefaults::PACKAGING_CODE => (string) $defaults->packagingCode?->value,
        ];
    }

    private function accepted(QuantityConstraints $defaults, string $locale): ?string
    {
        try {
            return $this->acceptedQuantities->of($this->defaults->ruleOf($defaults, QuantityScale::MAXIMUM_DECIMALS), $locale);
        } catch (InvalidQuantityRuleException) {
            return null;
        }
    }
}
