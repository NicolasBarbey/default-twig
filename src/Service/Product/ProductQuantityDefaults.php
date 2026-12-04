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

namespace BackOfficeDefaultTwigBundle\Service\Product;

use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Thelia\Core\Event\Product\ProductUpdateEvent;
use Thelia\Core\Event\TheliaEvents;
use Thelia\Domain\Catalog\Quantity\InvalidQuantityRuleException;
use Thelia\Domain\Catalog\Quantity\PackagingCode;
use Thelia\Domain\Catalog\Quantity\QuantityConstraints;
use Thelia\Domain\Catalog\Quantity\QuantityPolicy;
use Thelia\Domain\Catalog\Quantity\QuantityRule;
use Thelia\Domain\Catalog\Quantity\QuantityScale;
use Thelia\Domain\Catalog\Quantity\UnreadableQuantityException;
use Thelia\Model\Lang;
use Thelia\Model\Product;
use Thelia\Model\ProductI18nQuery;
use Thelia\Model\ProductSaleElementsQuery;

final readonly class ProductQuantityDefaults
{
    public const MIN_QUANTITY = 'min_quantity';
    public const QUANTITY_STEP = 'quantity_step';
    public const MAX_QUANTITY = 'max_quantity';
    public const PACKAGING_QUANTITY = 'packaging_quantity';
    public const PACKAGING_CODE = 'packaging_code';

    public function __construct(
        private QuantityPolicy $policy,
        private TranslatorInterface $translator,
        private EventDispatcherInterface $dispatcher,
    ) {
    }

    /**
     * @throws InvalidQuantityRuleException
     * @throws UnreadableQuantityException
     */
    public function read(InputBag $form): QuantityConstraints
    {
        $reading = new QuantityRule(decimals: QuantityScale::MAXIMUM_DECIMALS);
        $packagingCode = trim((string) $form->get(self::PACKAGING_CODE, ''));

        return new QuantityConstraints(
            $this->number((string) $form->get(self::MIN_QUANTITY, ''), $reading, 'Minimum quantity'),
            $this->number((string) $form->get(self::QUANTITY_STEP, ''), $reading, 'Sold by'),
            $this->number((string) $form->get(self::MAX_QUANTITY, ''), $reading, 'Maximum quantity'),
            $this->number((string) $form->get(self::PACKAGING_QUANTITY, ''), $reading, 'Packaging of'),
            '' === $packagingCode ? null : (PackagingCode::tryFrom($packagingCode) ?? throw new InvalidQuantityRuleException($this->translator->trans('This packaging is not known.'))),
        );
    }

    /**
     * @throws InvalidQuantityRuleException when the product or one of its combinations could not be sold with them
     */
    public function save(Product $product, QuantityConstraints $defaults): void
    {
        if (null !== $defaults->packagingQuantity && null === $defaults->packagingCode) {
            throw new InvalidQuantityRuleException($this->translator->trans('Choose what the packaging is: a box, a carton…'));
        }

        $this->ruleOf($defaults, QuantityScale::MAXIMUM_DECIMALS);

        foreach (ProductSaleElementsQuery::create()->filterByProductId($product->getId())->find() as $combination) {
            try {
                QuantityRule::measureOf($combination)->withConstraints(QuantityConstraints::fromProductSaleElements($combination)->over($defaults));
            } catch (InvalidQuantityRuleException $refusal) {
                throw new InvalidQuantityRuleException($this->translator->trans('%reason% (combination %reference%)', ['%reason%' => $refusal->getMessage(), '%reference%' => (string) $combination->getRef()]), 0, $refusal);
            }
        }

        $locale = $this->writtenLocaleOf($product);
        $product->setLocale($locale);

        $event = new ProductUpdateEvent((int) $product->getId());
        $event
            ->setRef((string) $product->getRef())
            ->setLocale($locale)
            ->setTitle((string) $product->getTitle())
            ->setChapo((string) $product->getChapo())
            ->setDescription((string) $product->getDescription())
            ->setPostscriptum((string) $product->getPostscriptum())
            ->setVisible((bool) $product->getVisible())
            ->setVirtual((bool) $product->getVirtual())
            ->setBrandId(null !== $product->getBrandId() ? (int) $product->getBrandId() : null)
            ->setDefaultCategory((int) $product->getDefaultCategoryId())
            ->setQuantityConstraints($defaults);

        $this->dispatcher->dispatch($event, TheliaEvents::PRODUCT_UPDATE);
    }

    private function writtenLocaleOf(Product $product): string
    {
        $defaultLocale = Lang::getDefaultLanguage()->getLocale();
        $locales = ProductI18nQuery::create()->filterById($product->getId())->select(['locale'])->find()->getData();

        return \in_array($defaultLocale, $locales, true) || [] === $locales ? (string) $defaultLocale : (string) $locales[0];
    }

    /**
     * @throws InvalidQuantityRuleException
     */
    public function ruleOf(QuantityConstraints $defaults, int $decimals = 0): QuantityRule
    {
        return (new QuantityRule(decimals: $decimals))->withConstraints($defaults);
    }

    /**
     * @throws InvalidQuantityRuleException
     * @throws UnreadableQuantityException
     */
    private function number(string $input, QuantityRule $reading, string $label): ?float
    {
        if ('' === trim($input)) {
            return null;
        }

        $quantity = $this->policy->parse(trim($input), $reading);
        if (QuantityScale::micro($quantity) <= 0) {
            throw new InvalidQuantityRuleException($this->translator->trans('« %field% » must be greater than zero.', ['%field%' => $this->translator->trans($label)]));
        }

        return $quantity;
    }
}
