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

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Core\Template\TemplateDefinition;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Consent;
use Thelia\Model\CustomerTitle;
use Thelia\Model\GiftWrapping;
use Thelia\Model\Hook;
use Thelia\Model\Lang;
use Thelia\Model\LangQuery;
use Thelia\Model\Message;
use Thelia\Model\OrderReturnReason;
use Thelia\Model\TaxRule;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * A list sorted by title still shows the rows that have no title in the language it is read in.
 */
final class TitleSortKeepsUntitledRowsTest extends WebIntegrationTestCase
{
    private AdminSessionInjector $injector;

    private FixtureFactory $factory;

    private Lang $defaultLang;

    private Lang $otherLang;

    protected function setUp(): void
    {
        parent::setUp();

        if (ConfigQuery::read('active-admin-template') !== 'default-twig') {
            self::markTestSkipped('The Twig back-office is not the active admin template of the test shop: its routes are not registered.');
        }

        $this->injector = new AdminSessionInjector();
        $this->getService(EventDispatcherInterface::class)->addSubscriber($this->injector);
        $this->factory = new FixtureFactory($this->getPropelConnection());

        $admin = $this->factory->admin();
        $admin->eraseCredentials();
        $this->injector->setAdmin($admin);

        $this->defaultLang = Lang::getDefaultLanguage();
        $other = LangQuery::create()->filterByByDefault(0)->filterByActive(1)->orderByLocale()->findOne();
        self::assertNotNull($other, 'The test shop has a single active language.');
        $this->otherLang = $other;
    }

    protected function tearDown(): void
    {
        if (isset($this->injector)) {
            $this->getService(EventDispatcherInterface::class)->removeSubscriber($this->injector);
            $this->injector->clear();
        }
        ConfigQuery::resetCache();

        parent::tearDown();
    }

    /** @return iterable<string, array{string, string, string}> list url, table id, sort query */
    public static function lists(): iterable
    {
        yield 'attributes' => ['/admin/configuration/attributes', 'attributes', 'order=title'];
        yield 'consents' => ['/admin/configuration/consent', 'consents', 'order=title'];
        yield 'customer titles, short' => ['/admin/configuration/customer-titles', 'customer-titles', 'order=short'];
        yield 'customer titles, long' => ['/admin/configuration/customer-titles', 'customer-titles', 'order=long'];
        yield 'features' => ['/admin/configuration/features', 'features', 'order=title'];
        yield 'gift wrappings' => ['/admin/configuration/gift-wrapping', 'gift-wrappings', 'order=title'];
        yield 'hooks' => ['/admin/hooks', 'hooks', 'order=title'];
        yield 'messages' => ['/admin/configuration/messages', 'messages', 'order=title'];
        yield 'order return reasons' => ['/admin/configuration/order-return-reason', 'order-return-reasons', 'order=title'];
        yield 'order statuses' => ['/admin/configuration/order-status', 'order-statuses', 'order=title'];
        yield 'product association types' => ['/admin/configuration/product-association-type', 'product-association-types', 'order=title'];
        yield 'profiles' => ['/admin/configuration/profiles', 'profiles', 'order=title'];
        yield 'taxes' => ['/admin/configuration/taxes_rules', 'taxes', 'tax_order=title'];
        yield 'tax rules' => ['/admin/configuration/taxes_rules', 'tax-rules', 'tax_rule_order=title'];
        yield 'coupons' => ['/admin/coupon', 'coupons', 'order=title'];
        yield 'products' => ['/admin/products', 'products', 'product_order=title'];
    }

    #[DataProvider('lists')]
    public function testSortingByTitleKeepsTheRowsWithoutATitle(string $url, string $table, string $sort): void
    {
        [$id, $filter] = $this->rowTitledInOneLanguageOnly($table);

        $crawler = $this->client->request('GET', $url.'?'.$sort.$filter.'&lang='.$this->otherLang->getCode());

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-testid="datatable-'.$table.'-row"][data-row-id="'.$id.'"]'));
    }

    /** @return array{int, string} the id of the row and the query that narrows the list to it */
    private function rowTitledInOneLanguageOnly(string $table): array
    {
        $default = (string) $this->defaultLang->getLocale();
        $titled = ['locale' => $default, 'title' => 'Only in the default language'];
        $connection = $this->getPropelConnection();

        switch ($table) {
            case 'attributes':
                return [(int) $this->factory->attribute($titled)->getId(), ''];
            case 'features':
                return [(int) $this->factory->feature($titled)->getId(), ''];
            case 'order-statuses':
                return [(int) $this->factory->orderStatus($titled)->getId(), ''];
            case 'profiles':
                return [(int) $this->factory->profile($titled)->getId(), ''];
            case 'taxes':
                return [(int) $this->factory->tax($titled)->getId(), ''];
            case 'coupons':
                // The coupon list reads the default language of the shop.
                return [(int) $this->factory->coupon(['locale' => (string) $this->otherLang->getLocale(), 'title' => 'Only in the other language'])->getId(), ''];
            case 'products':
                $category = $this->factory->category();
                $product = $this->factory->product($category, $this->factory->taxRule(), $this->factory->currency(), $titled);

                return [(int) $product->getId(), '&category_id='.$category->getId()];
            case 'tax-rules':
                $model = (new TaxRule())->setIsDefault(false);
                break;
            case 'consents':
                $model = (new Consent())->setCode('untitled-sort');
                break;
            case 'customer-titles':
                $model = (new CustomerTitle())->setPosition('99')->setByDefault(0);
                $model->setLocale($default)->setShort('Mx')->setLong('Mixter')->save($connection);

                return [(int) $model->getId(), ''];
            case 'gift-wrappings':
                $model = (new GiftWrapping())->setCode('untitled-sort')->setTaxRuleId($this->factory->taxRule()->getId());
                break;
            case 'hooks':
                $model = (new Hook())->setCode('untitled.sort')->setType(TemplateDefinition::FRONT_OFFICE);
                break;
            case 'messages':
                $model = (new Message())->setName('untitled_sort');
                break;
            case 'order-return-reasons':
                // The screen only exists while the shop accepts returns.
                ConfigQuery::write('order_return_enabled', '1');
                $model = (new OrderReturnReason())->setCode('untitled-sort');
                break;
            case 'product-association-types':
                $model = $this->factory->productAssociationType('untitled-sort');
                break;
            default:
                self::fail('No fixture for '.$table);
        }

        $model->setLocale($default)->setTitle('Only in the default language')->save($connection);

        return [(int) $model->getId(), ''];
    }
}
