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

use BackOfficeDefaultTwigBundle\Service\SearchLog\SearchLogContext;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Model\ConfigQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * On a core that predates the search log the back office stays sound: no menu entry, no
 * dashboard card, no link from the conversion report, and the routes answer a message or a
 * 404 instead of a 500. The core is played absent by naming another class for the statistics.
 */
final class SearchLogWithoutCoreTest extends WebIntegrationTestCase
{
    private ?AdminSessionInjector $injector = null;

    protected function setUp(): void
    {
        parent::setUp();

        if (ConfigQuery::read('active-admin-template') !== 'default-twig') {
            self::markTestSkipped('The Twig back-office is not the active admin template of the test shop: its routes are not registered.');
        }

        SearchLogContext::pretendTheStatisticsAre('Thelia\Domain\Search\Log\Statistics\ClassThatDoesNotExist');

        $this->injector = new AdminSessionInjector();
        $this->getService(EventDispatcherInterface::class)->addSubscriber($this->injector);
        $admin = (new FixtureFactory($this->getPropelConnection()))->admin();
        $admin->eraseCredentials();
        $this->injector->setAdmin($admin);
    }

    protected function tearDown(): void
    {
        SearchLogContext::pretendTheStatisticsAre(null);

        if (null !== $this->injector) {
            $this->getService(EventDispatcherInterface::class)->removeSubscriber($this->injector);
            $this->injector->clear();
        }

        parent::tearDown();
    }

    public function testTheScreensAnswerAMessageAndTheExportsA404(): void
    {
        foreach (['/admin/reports/search/terms', '/admin/reports/search/without-results'] as $url) {
            $this->assertPageRenders($url);
            self::assertCount(1, $this->client->getCrawler()->filter('[data-testid="report-search-unavailable"]'), $url);
        }

        foreach (['/admin/reports/search/terms/export', '/admin/reports/search/without-results/export'] as $url) {
            $this->client->request('GET', $url);
            self::assertSame(404, $this->client->getResponse()->getStatusCode(), $url);
        }
    }

    public function testNeitherTheMenuNorTheDashboardNorTheConversionReportOfferTheSearches(): void
    {
        $this->assertPageRenders('/admin/home');
        $crawler = $this->client->getCrawler();
        self::assertCount(0, $crawler->filter('[data-testid="bo-nav-search-terms"]'));
        self::assertCount(0, $crawler->filter('[data-testid="dashboard-searches"]'));

        $this->assertPageRenders('/admin/reports/conversion');
        self::assertCount(0, $this->client->getCrawler()->filter('[data-testid="report-link-search-without-results"]'));
    }
}
