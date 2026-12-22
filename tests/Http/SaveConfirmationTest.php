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

use BackOfficeDefaultTwigBundle\BackOfficeDefaultTwigBundle;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Model\ConfigQuery;
use Thelia\Model\CurrencyQuery;
use Thelia\Model\Product;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * A save that went through says so on the page it leads back to, on the sheets saved
 * by their form and on the two product tabs that save by themselves.
 */
final class SaveConfirmationTest extends WebIntegrationTestCase
{
    private const CONFIRMATION = 'Your changes have been saved.';

    private AdminSessionInjector $injector;

    private FixtureFactory $factory;

    protected function setUp(): void
    {
        parent::setUp();

        if (ConfigQuery::read('active-admin-template') !== BackOfficeDefaultTwigBundle::ACTIVE_TEMPLATE_NAME) {
            self::markTestSkipped(
                'The Twig back-office is not the active admin template of the test shop: its routes are not registered.',
            );
        }

        $this->injector = new AdminSessionInjector();
        $this->getService(EventDispatcherInterface::class)->addSubscriber($this->injector);
        $this->factory = new FixtureFactory($this->getPropelConnection());

        $admin = $this->factory->admin();
        $admin->eraseCredentials();
        $this->injector->setAdmin($admin);
    }

    protected function tearDown(): void
    {
        $this->injector->clear();

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function sheets(): iterable
    {
        yield 'category' => ['category'];
        yield 'folder' => ['folder'];
        yield 'content' => ['content'];
        yield 'brand' => ['brand'];
    }

    #[DataProvider('sheets')]
    public function testSavingASheetSaysSo(string $sheet): void
    {
        $url = match ($sheet) {
            'category' => $this->categoryUrl(),
            'folder' => '/admin/folders/update/'.$this->factory->folder()->getId(),
            'content' => '/admin/content/update/'.$this->factory->content($this->factory->folder())->getId(),
            'brand' => '/admin/brand/update/'.$this->factory->brand()->getId(),
        };

        $crawler = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('[data-testid="'.$sheet.'-edit-save-stay"]')->form());

        self::assertSame([self::CONFIRMATION], $this->messages('success'));
    }

    public function testSavingTheProductSheetSaysSo(): void
    {
        $product = $this->product();

        $crawler = $this->client->request('GET', '/admin/products/update?product_id='.$product->getId());
        $this->client->submit($crawler->filter('[data-testid="product-edit-save-stay"]')->form());

        self::assertSame([self::CONFIRMATION], $this->messages('success'));
    }

    public function testSavingThePricesAndStockTabSaysSo(): void
    {
        $product = $this->product();

        $crawler = $this->client->request('GET', '/admin/products/combinations/tab?product_id='.$product->getId());
        $this->client->submit($crawler->filter('form[data-testid="combinations-form"]')->form());

        self::assertSame([self::CONFIRMATION], $this->messages('success'));
    }

    public function testSavingTheAttributesAndFeaturesTabSaysSo(): void
    {
        $product = $this->product();
        // The tab carries its form only for a product with a template.
        $product->setTemplateId($this->factory->template()->getId())->save($this->getPropelConnection());

        $crawler = $this->client->request('GET', '/admin/products/attributes/tab?product_id='.$product->getId());
        $action = '/admin/product/'.$product->getId().'/update-attributes-and-features';
        $token = $crawler->filter('form[action$="'.$action.'"] input[name="_token"]')->attr('value');
        $this->client->request('POST', $action, ['_token' => $token]);

        self::assertSame([self::CONFIRMATION], $this->messages('success'));
    }

    public function testASaveThatLeavesARefusalAnnouncesNoSuccess(): void
    {
        $product = $this->product();

        $crawler = $this->client->request('GET', '/admin/products/combinations/tab?product_id='.$product->getId());
        $values = $crawler->filter('form[data-testid="combinations-form"]')->form()->getPhpValues();
        // A negative threshold costs its row, with a message of its own.
        foreach ($values['product_sale_element_id'] as $id) {
            $values['low_stock_threshold'][$id] = '-1';
        }
        $this->client->request('POST', '/admin/product/combinations/update', $values);

        $page = $this->client->followRedirect();
        self::assertCount(1, $page->filter('[data-testid="bo-flash-danger"]'));
        self::assertCount(0, $page->filter('[data-testid="bo-flash-success"]'));
    }

    /**
     * @return list<string> the messages of that type on the page the save leads to
     */
    private function messages(string $type): array
    {
        self::assertResponseRedirects();
        $page = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertCount(0, $page->filter('[data-testid="bo-flash-danger"]'), 'The save went through.');

        return $page->filter('[data-testid="bo-flash-'.$type.'"]')
            ->each(static fn (Crawler $alert): string => trim($alert->text()));
    }

    private function categoryUrl(): string
    {
        $category = $this->factory->category();
        // The factory creates no title, and a category without one fails the validation of the sheet on save.
        $category->setLocale('en_US')->setTitle('Category under edit')->save();

        return '/admin/categories/update?category_id='.$category->getId();
    }

    private function product(): Product
    {
        $currency = CurrencyQuery::create()->findOneByByDefault(1);

        return $this->factory->product(
            $this->factory->category(),
            $this->factory->taxRule(),
            $currency ?? $this->factory->currency(),
            ['title' => 'Product under edit', 'basePrice' => 25.0],
        );
    }
}
