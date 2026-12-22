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
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Model\CategoryAssociatedContent;
use Thelia\Model\ConfigQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * The data attributes of a row action are what its dialog reads: named without the
 * "data-" prefix, which the table adds itself.
 */
final class RowActionDataAttributesTest extends WebIntegrationTestCase
{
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

    public function testTheButtonThatRemovesARelatedContentNamesIt(): void
    {
        $category = $this->factory->category();
        $content = $this->factory->content($this->factory->folder());
        (new CategoryAssociatedContent())
            ->setCategoryId($category->getId())
            ->setContentId($content->getId())
            ->setPosition(1)
            ->save($this->getPropelConnection());

        $crawler = $this->client->request('GET', '/admin/categories/update?category_id='.$category->getId());
        self::assertResponseIsSuccessful();

        $button = $crawler->filter('[data-bs-target="#category-related-content-delete"]');
        self::assertGreaterThan(0, $button->count());
        self::assertSame((string) $content->getId(), $button->first()->attr('data-content-id'));
    }

    public function testTheButtonThatRemovesAModuleFromAHookNamesIt(): void
    {
        $crawler = $this->client->request('GET', '/admin/module-hooks');
        self::assertResponseIsSuccessful();

        $button = $crawler->filter('[data-bs-target="#module-hook-delete-modal"]');
        self::assertGreaterThan(0, $button->count(), 'The test shop has modules on hooks.');
        self::assertMatchesRegularExpression('/^\d+$/', (string) $button->first()->attr('data-module-hook-id'));
        self::assertSame('bo-module-hooks#prefillDelete', $button->first()->attr('data-action'));
    }
}
