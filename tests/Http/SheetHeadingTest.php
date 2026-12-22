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
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Model\ConfigQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * The category, folder, content and brand sheets are headed by their title and id, as the
 * product sheet is, and by their type when the edit language has no title.
 */
final class SheetHeadingTest extends WebIntegrationTestCase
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

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function sheets(): iterable
    {
        yield 'category' => ['category', 'Category'];
        yield 'folder' => ['folder', 'Folder'];
        yield 'content' => ['content', 'Content'];
        yield 'brand' => ['brand', 'Brand'];
    }

    #[DataProvider('sheets')]
    public function testTheHeadingShowsTheTitleBeforeTheId(string $sheet, string $type): void
    {
        [$object, $url] = $this->sheet($sheet);
        // The edit language is the default language of the shop.
        $object->setLocale('en_US')->setTitle('Chairs <b>& stools</b>')->save();

        self::assertSame('Chairs <b>& stools</b> #'.$object->getId(), $this->heading($sheet, $url));
    }

    #[DataProvider('sheets')]
    public function testAnUntitledSheetIsHeadedByItsType(string $sheet, string $type): void
    {
        [$object, $url] = $this->sheet($sheet);
        $object->setLocale('en_US')->setTitle('')->save();

        self::assertSame($type.' #'.$object->getId(), $this->heading($sheet, $url));
    }

    private function heading(string $sheet, string $url): string
    {
        $crawler = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();

        return trim((string) preg_replace('/\s+/', ' ', $crawler->filter('[data-testid="'.$sheet.'-edit-page"] h1')->text()));
    }

    /**
     * @return array{object, string}
     */
    private function sheet(string $sheet): array
    {
        if ($sheet === 'content') {
            $content = $this->factory->content($this->factory->folder());

            return [$content, '/admin/content/update/'.$content->getId()];
        }

        $object = match ($sheet) {
            'category' => $this->factory->category(),
            'folder' => $this->factory->folder(),
            'brand' => $this->factory->brand(),
        };

        return [$object, match ($sheet) {
            'category' => '/admin/categories/update?category_id='.$object->getId(),
            'folder' => '/admin/folders/update/'.$object->getId(),
            'brand' => '/admin/brand/update/'.$object->getId(),
        }];
    }
}
