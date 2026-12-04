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

namespace BackOfficeDefaultTwigBundle\Tests\Http;

use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Currency;
use Thelia\Model\CurrencyQuery;
use Thelia\Model\Map\ProductSaleElementsTableMap;
use Thelia\Model\Map\ProductTableMap;
use Thelia\Model\Product;
use Thelia\Model\ProductQuery;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

final class ProductQuantityConstraintsBackOfficeTest extends WebIntegrationTestCase
{
    private const GRID_URL = '/admin/product/combinations/update';
    private const DEFAULTS_URL = '/admin/product/quantity-defaults/save';
    private const TAB_URL = '/admin/products/combinations/tab?product_id=';

    private AdminSessionInjector $injector;

    private FixtureFactory $factory;

    protected function setUp(): void
    {
        parent::setUp();

        if (ConfigQuery::read('active-admin-template') !== 'default-twig') {
            self::markTestSkipped('The Twig back-office is not the active admin template of the test shop: its routes are not registered.');
        }

        if (!class_exists('Thelia\\Domain\\Catalog\\Quantity\\QuantityConstraints')) {
            self::markTestSkipped('The installed core has no quantity constraints per product yet.');
        }

        $this->injector = new AdminSessionInjector();
        $this->getService(EventDispatcherInterface::class)->addSubscriber($this->injector);
        $this->factory = new FixtureFactory($this->getPropelConnection());
        $this->loginAs($this->factory->admin());
    }

    protected function tearDown(): void
    {
        if (isset($this->injector)) {
            $this->getService(EventDispatcherInterface::class)->removeSubscriber($this->injector);
            $this->injector->clear();
        }

        parent::tearDown();
    }

    public function testTheFoldShowsEveryConstraintWithWhereItComesFromAndTheQuantitiesItAccepts(): void
    {
        [$product, $following, $own] = $this->productWithCombinations(2);
        $product->setMinQuantity('12.000000')->setQuantityStep('6.000000')->setMaxQuantity('60.000000')->setPackagingQuantity('6.000000')->setPackagingCode('carton')->save($this->getPropelConnection());
        $own->setMaxQuantity('24.000000')->save($this->getPropelConnection());

        $crawler = $this->client->request('GET', self::TAB_URL.$product->getId());
        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        self::assertSame('60', $crawler->filter(\sprintf('input[name="max_quantity[%d]"]', $following->getId()))->attr('value'));
        self::assertSame('6', $crawler->filter(\sprintf('input[name="packaging_quantity[%d]"]', $following->getId()))->attr('value'));
        self::assertSame('carton', $crawler->filter(\sprintf('select[name="packaging_code[%d]"] option[selected]', $following->getId()))->attr('value'));
        self::assertSame('24', $crawler->filter(\sprintf('input[name="max_quantity[%d]"]', $own->getId()))->attr('value'));

        $origin = static fn (ProductSaleElements $combination, string $field): string => (string) $crawler
            ->filter(\sprintf('[data-testid="quantity-rules-%d"] [data-testid="quantity-rules-origin-%s"] [data-origin]', $combination->getId(), $field))
            ->attr('data-origin');
        self::assertSame('product', $origin($following, 'max_quantity'));
        self::assertSame('own', $origin($own, 'max_quantity'));
        self::assertSame('product', $origin($own, 'min_quantity'));
        self::assertStringContainsString('60', $crawler->filter(\sprintf('[data-testid="quantity-rules-%d"] [data-testid="quantity-rules-origin-max_quantity"]', $own->getId()))->text(), 'An own value names the one of the product it replaces.');

        self::assertCount(0, $crawler->filter(\sprintf('[data-testid="quantity-rules-follow-product-%d"]', $following->getId())), 'Nothing to forget on a combination that follows its product.');
        self::assertCount(1, $crawler->filter(\sprintf('[data-testid="quantity-rules-follow-product-%d"]', $own->getId())));

        self::assertStringContainsString('12, 18, 24', $crawler->filter(\sprintf('[data-testid="quantity-rules-accepted-%d"]', $own->getId()))->text());
        self::assertStringContainsString('24', $crawler->filter(\sprintf('[data-testid="quantity-rules-accepted-%d"]', $own->getId()))->text());
        self::assertStringContainsString('60', $crawler->filter(\sprintf('[data-testid="quantity-rules-accepted-%d"]', $following->getId()))->text());
    }

    public function testAMaximumAndAPackagingAreWrittenOnTheCombinationThatChangesThemOnly(): void
    {
        [$product, $changed, $following] = $this->productWithCombinations(2);
        $product->setMaxQuantity('60.000000')->save($this->getPropelConnection());

        $this->postGrid($product, [
            [$changed, ['max_quantity' => '24', 'packaging_quantity' => '6', 'packaging_code' => 'carton']],
            [$following, ['max_quantity' => '60', 'packaging_quantity' => '', 'packaging_code' => '']],
        ]);

        self::assertSame([], $this->flashes());
        self::assertSame('24.000000', $this->fresh($changed)->getMaxQuantity());
        self::assertSame('6.000000', $this->fresh($changed)->getPackagingQuantity());
        self::assertSame('carton', $this->fresh($changed)->getPackagingCode());
        self::assertNull($this->fresh($following)->getMaxQuantity(), 'Sent back as shown, the maximum keeps following the product.');
        self::assertNull($this->fresh($following)->getPackagingQuantity());
        self::assertNull($this->fresh($following)->getPackagingCode());
    }

    public function testTheMinimumAndTheStepThatFollowTheProductKeepFollowingItWhenTheNewFieldsAreSaved(): void
    {
        [$product, $combination] = $this->productWithCombinations(1);
        $product->setMinQuantity('12.000000')->setQuantityStep('6.000000')->save($this->getPropelConnection());
        $combination->setMinQuantity(null)->setQuantityStep(null)->save($this->getPropelConnection());

        $this->postGrid($product, [[$combination, ['min_quantity' => '12', 'quantity_step' => '6', 'max_quantity' => '48']]]);

        self::assertSame([], $this->flashes());
        self::assertNull($this->fresh($combination)->getMinQuantity());
        self::assertNull($this->fresh($combination)->getQuantityStep());
        self::assertSame('48.000000', $this->fresh($combination)->getMaxQuantity());
    }

    public function testTheMaximumAndThePackagingThatFollowTheProductKeepFollowingItWhenSentBackUnchanged(): void
    {
        [$product, $combination] = $this->productWithCombinations(1);
        $product->setMaxQuantity('48.000000')->setPackagingQuantity('6.000000')->setPackagingCode('carton')->save($this->getPropelConnection());
        $combination->setMaxQuantity(null)->setPackagingQuantity(null)->setPackagingCode(null)->save($this->getPropelConnection());

        $this->postGrid($product, [[$combination, ['max_quantity' => '48', 'packaging_quantity' => '6', 'packaging_code' => 'carton']]]);

        self::assertSame([], $this->flashes());
        $fresh = $this->fresh($combination);
        self::assertSame([null, null, null], [$fresh->getMaxQuantity(), $fresh->getPackagingQuantity(), $fresh->getPackagingCode()]);
    }

    public function testADecimalMaximumOfTheProductSentBackUnchangedDoesNotRefuseACombinationSoldInWholeUnits(): void
    {
        [$product, $combination] = $this->productWithCombinations(1);
        $product->setMaxQuantity('2.500000')->save($this->getPropelConnection());
        $combination->setQuantityDecimals(0)->setMaxQuantity(null)->save($this->getPropelConnection());

        $crawler = $this->client->request('GET', self::TAB_URL.$product->getId());
        $shown = $crawler->filter('input[name="max_quantity['.$combination->getId().']"]')->attr('value');

        $this->postGrid($product, [[$combination, ['max_quantity' => (string) $shown]]]);

        self::assertSame([], $this->flashes());
        self::assertNull($this->fresh($combination)->getMaxQuantity());
    }

    public function testFollowingTheProductAgainForgetsTheFiveConstraintsOfTheCombination(): void
    {
        [$product, $combination] = $this->productWithCombinations(1);
        $combination->setMinQuantity('2.000000')->setQuantityStep('2.000000')->setMaxQuantity('20.000000')->setPackagingQuantity('4.000000')->setPackagingCode('box')->save($this->getPropelConnection());

        $this->postGrid($product, [[$combination, ['min_quantity' => '2', 'quantity_step' => '2', 'max_quantity' => '20', 'packaging_quantity' => '4', 'packaging_code' => 'box', 'follow_product' => '1']]]);

        self::assertSame([], $this->flashes());
        $fresh = $this->fresh($combination);
        self::assertSame([null, null, null, null, null], [$fresh->getMinQuantity(), $fresh->getQuantityStep(), $fresh->getMaxQuantity(), $fresh->getPackagingQuantity(), $fresh->getPackagingCode()]);
    }

    public function testAMaximumBelowTheSmallestQuantityRefusesItsRowOnlyAndSaysWhy(): void
    {
        [$product, $refused, $other] = $this->productWithCombinations(2);

        $this->postGrid($product, [
            [$refused, ['min_quantity' => '6', 'max_quantity' => '4', 'quantity' => 3]],
            [$other, ['max_quantity' => '10', 'quantity' => 9]],
        ]);

        $danger = $this->flashes();
        self::assertCount(1, $danger);
        self::assertStringContainsString((string) $refused->getRef(), $danger[0]);
        self::assertNull($this->fresh($refused)->getMaxQuantity());
        self::assertSame(7.0, (float) $this->fresh($refused)->getQuantity(), 'Nothing of the refused row is written.');
        self::assertSame('10.000000', $this->fresh($other)->getMaxQuantity());
    }

    public function testAPackagingWithoutItsKindIsRefused(): void
    {
        [$product, $combination] = $this->productWithCombinations(1);

        $this->postGrid($product, [[$combination, ['packaging_quantity' => '6', 'packaging_code' => '']]]);

        self::assertCount(1, $this->flashes());
        self::assertNull($this->fresh($combination)->getPackagingQuantity());
    }

    public function testALineThatPostsNoneOfTheNewFieldsLeavesThemAsTheyAre(): void
    {
        [$product, $combination] = $this->productWithCombinations(1);
        $combination->setMaxQuantity('30.000000')->setPackagingQuantity('5.000000')->setPackagingCode('pack')->save($this->getPropelConnection());

        $this->postGrid($product, [[$combination, ['min_quantity' => '1', 'quantity_step' => '1']]], withConstraints: false);

        self::assertSame([], $this->flashes());
        self::assertSame('30.000000', $this->fresh($combination)->getMaxQuantity());
        self::assertSame('pack', $this->fresh($combination)->getPackagingCode());
    }

    public function testTheDefaultsOfTheProductAreSavedAndNothingElseOfTheProductChanges(): void
    {
        [$product] = $this->productWithCombinations(1);
        $reference = $product->getRef();
        $title = $product->setLocale('en_US')->getTitle();

        $this->saveDefaults($product, ['min_quantity' => '12', 'quantity_step' => '6', 'max_quantity' => '120', 'packaging_quantity' => '24', 'packaging_code' => 'carton']);

        self::assertSame([], $this->flashes());
        $fresh = $this->freshProduct($product);
        self::assertSame(['12.000000', '6.000000', '120.000000', '24.000000', 'carton'], [$fresh->getMinQuantity(), $fresh->getQuantityStep(), $fresh->getMaxQuantity(), $fresh->getPackagingQuantity(), $fresh->getPackagingCode()]);
        self::assertSame($reference, $fresh->getRef());
        self::assertSame($title, $fresh->setLocale('en_US')->getTitle());

        $crawler = $this->client->request('GET', self::TAB_URL.$product->getId());
        self::assertSame('12, 18, 24, 30… up to 120', trim(str_replace('Accepted quantities:', '', $crawler->filter('[data-testid="quantity-defaults-accepted"]')->text())));
    }

    public function testTheDefaultsAreWrittenThroughTheProductUpdateEventSoItsListenersSeeThem(): void
    {
        [$product] = $this->productWithCombinations(1);
        $seen = [];
        $this->client->getContainer()->get('event_dispatcher')->addListener(
            \Thelia\Core\Event\TheliaEvents::PRODUCT_UPDATE,
            static function (\Thelia\Core\Event\Product\ProductUpdateEvent $event) use (&$seen): void {
                $seen[] = [$event->getProductId(), $event->getQuantityConstraints()?->maxQuantity];
            },
        );

        $this->saveDefaults($product, ['max_quantity' => '40']);

        self::assertSame([], $this->flashes());
        self::assertSame([[(int) $product->getId(), 40.0]], $seen);
    }

    public function testEmptyFieldsClearTheDefaults(): void
    {
        [$product] = $this->productWithCombinations(1);
        $product->setMinQuantity('12.000000')->setMaxQuantity('120.000000')->save($this->getPropelConnection());

        $this->saveDefaults($product, ['min_quantity' => '', 'quantity_step' => '', 'max_quantity' => '', 'packaging_quantity' => '', 'packaging_code' => '']);

        self::assertSame([], $this->flashes());
        self::assertNull($this->freshProduct($product)->getMinQuantity());
        self::assertNull($this->freshProduct($product)->getMaxQuantity());
    }

    public function testDefaultsACombinationCouldNotSellWithAreRefusedAndNameIt(): void
    {
        [$product, $combination] = $this->productWithCombinations(1);
        $combination->setMinQuantity('12.000000')->save($this->getPropelConnection());

        $this->saveDefaults($product, ['max_quantity' => '6']);

        $danger = $this->flashes();
        self::assertCount(1, $danger);
        self::assertStringContainsString((string) $combination->getRef(), $danger[0]);
        self::assertNull($this->freshProduct($product)->getMaxQuantity());
    }

    public function testTheRightToUpdateTheProductAndAValidTokenAreNeededToSaveTheDefaults(): void
    {
        [$product] = $this->productWithCombinations(1);
        $token = $this->tokenOf($product, 'quantity-defaults-form');

        $this->loginAs($this->factory->restrictedAdmin([AdminResources::PRODUCT => [AccessManager::VIEW]]));
        $this->saveDefaults($product, ['max_quantity' => '50'], $token);
        self::assertSame(403, $this->client->getResponse()->getStatusCode());
        self::assertNull($this->freshProduct($product)->getMaxQuantity());

        $this->loginAs($this->factory->admin());
        $this->saveDefaults($product, ['max_quantity' => '50'], 'forged');
        self::assertNotSame([], $this->flashes());
        self::assertNull($this->freshProduct($product)->getMaxQuantity());
    }

    public function testAnAdministratorWhoMayOnlyReadSeesTheDefaultsWithoutSaving(): void
    {
        [$product] = $this->productWithCombinations(1);
        $this->loginAs($this->factory->restrictedAdmin([AdminResources::PRODUCT => [AccessManager::VIEW]]));

        $crawler = $this->client->request('GET', self::TAB_URL.$product->getId());

        self::assertCount(1, $crawler->filter('[data-testid="quantity-defaults-section"]'));
        self::assertCount(0, $crawler->filter('[data-testid="quantity-defaults-submit"]'));
        self::assertNotNull($crawler->filter('[data-testid="quantity-defaults-max"]')->attr('disabled'));
    }

    /**
     * @param array<string, string> $values
     */
    private function saveDefaults(Product $product, array $values, ?string $token = null): void
    {
        $this->client->request('POST', self::DEFAULTS_URL, $values + [
            '_token' => $token ?? $this->tokenOf($product, 'quantity-defaults-form'),
            'product_id' => $product->getId(),
        ]);
    }

    /**
     * @param list<array{ProductSaleElements, array<string, mixed>}> $rows
     */
    private function postGrid(Product $product, array $rows, bool $withConstraints = true): void
    {
        $payload = [
            '_token' => $this->tokenOf($product, 'combinations-form'),
            'product_id' => $product->getId(),
            'tax_rule' => $product->getTaxRuleId(),
        ];

        $read = static fn (ProductSaleElements $combination): array => [
            'min_quantity' => rtrim(rtrim((string) ($combination->getMinQuantity() ?? '1'), '0'), '.'),
            'quantity_step' => rtrim(rtrim((string) ($combination->getQuantityStep() ?? '1'), '0'), '.'),
            'quantity_decimals' => '0',
        ];

        foreach ($rows as [$combination, $values]) {
            $id = (int) $combination->getId();
            $payload['product_sale_element_id'][] = $id;
            $payload['reference'][$id] = $combination->getRef();
            $payload['quantity'][$id] = $values['quantity'] ?? $combination->getQuantity();
            $payload['ean_code'][$id] = '';
            $payload['mpn'][$id] = '';
            $payload['manufacturer_brand_id'][$id] = 0;

            foreach ($values + $read($combination) as $field => $value) {
                if ('quantity' === $field) {
                    continue;
                }
                $payload[$field][$id] = $value;
            }

            if ($withConstraints) {
                foreach (['max_quantity', 'packaging_quantity', 'packaging_code'] as $field) {
                    $payload[$field][$id] ??= '';
                }
            }
        }

        $this->client->request('POST', self::GRID_URL, $payload);
    }

    /**
     * @return list<string>
     */
    private function flashes(): array
    {
        self::assertTrue($this->client->getResponse()->isRedirection(), 'The save redirects to the product sheet. '.$this->client->getResponse()->getStatusCode().' '.substr((string) $this->client->getResponse()->getContent(), 0, 800));

        $crawler = $this->client->followRedirect();
        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        return $crawler->filter('[data-testid="bo-flash-danger"]')->each(static fn ($alert): string => trim($alert->text()));
    }

    private function loginAs(\Thelia\Model\Admin $admin): void
    {
        $admin->eraseCredentials();
        $this->injector->setAdmin($admin);
    }

    /**
     * @return list<Product|ProductSaleElements> the product, then its combinations
     */
    private function productWithCombinations(int $count): array
    {
        $product = $this->factory->product($this->factory->category(), $this->factory->taxRule(), $this->defaultCurrency(), ['basePrice' => 25.0, 'baseQuantity' => 7, 'title' => 'Boxed screws']);
        $default = ProductSaleElementsQuery::create()->filterByProductId($product->getId())->findOne($this->getPropelConnection());
        self::assertNotNull($default);
        $attribute = $this->factory->attribute(['title' => 'Size']);
        $this->factory->attributeCombination($default, $this->factory->attributeAv($attribute, ['title' => 'Size 0']));

        $combinations = [$default];
        for ($index = 1; $index < $count; ++$index) {
            $combination = $this->factory->productSaleElement($product, ['quantity' => 7]);
            $this->factory->productPrice($combination, $this->defaultCurrency());
            $this->factory->attributeCombination($combination, $this->factory->attributeAv($attribute, ['title' => 'Size '.$index]));
            $combinations[] = $combination;
        }

        foreach ($combinations as $combination) {
            $combination->setMinQuantity(null)->setQuantityStep(null)->save($this->getPropelConnection());
        }

        return [$product, ...$combinations];
    }

    private function defaultCurrency(): Currency
    {
        return CurrencyQuery::create()->findOneByByDefault(1, $this->getPropelConnection())
            ?? $this->factory->currency(['byDefault' => 1]);
    }

    private function tokenOf(Product $product, string $formTestId): string
    {
        $crawler = $this->client->request('GET', self::TAB_URL.$product->getId());
        $token = $crawler->filter(\sprintf('form[data-testid="%s"] input[name="_token"]', $formTestId))->first();

        self::assertGreaterThan(0, $token->count(), \sprintf('The "%s" form renders no token field. %d', $formTestId, $this->client->getResponse()->getStatusCode()));

        return (string) $token->attr('value');
    }

    private function fresh(ProductSaleElements $combination): ProductSaleElements
    {
        ProductSaleElementsTableMap::clearInstancePool();
        $fresh = ProductSaleElementsQuery::create()->findPk($combination->getId(), $this->getPropelConnection());
        self::assertNotNull($fresh);

        return $fresh;
    }

    private function freshProduct(Product $product): Product
    {
        ProductTableMap::clearInstancePool();
        $fresh = ProductQuery::create()->findPk($product->getId(), $this->getPropelConnection());
        self::assertNotNull($fresh);

        return $fresh;
    }
}
