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
use Propel\Runtime\Propel;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Thelia\Controller\Admin\AdminController;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Model\ConfigQuery;
use Thelia\Model\LangQuery;
use Thelia\Model\SearchLog;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

final class SearchLogReportTest extends WebIntegrationTestCase
{
    private const TERMS_URL = '/admin/reports/search/terms';
    private const WITHOUT_RESULTS_URL = '/admin/reports/search/without-results';
    private const PERIOD = 'period=custom&from=2025-03-01&to=2025-03-07';
    private const EMPTY_PERIOD = 'period=custom&from=2019-01-01&to=2019-01-07';

    private AdminSessionInjector $injector;

    private FixtureFactory $factory;

    private int $languageId;

    private ?string $enabledBefore = null;

    private ?string $retentionBefore = null;

    protected function setUp(): void
    {
        parent::setUp();

        if (ConfigQuery::read('active-admin-template') !== 'default-twig') {
            self::markTestSkipped('The Twig back-office is not the active admin template of the test shop: its routes are not registered.');
        }

        if (!SearchLogContext::coreHasSearchLog()) {
            self::markTestSkipped('The installed core has no search log.');
        }

        Propel::disableInstancePooling();

        $this->injector = new AdminSessionInjector();
        $this->getService(EventDispatcherInterface::class)->addSubscriber($this->injector);

        $this->factory = new FixtureFactory($this->getPropelConnection());
        $admin = $this->factory->admin();
        $admin->eraseCredentials();
        $this->injector->setAdmin($admin);

        $this->languageId = (int) LangQuery::create()->findOneByByDefault(1)?->getId();
        $this->enabledBefore = ConfigQuery::read('search_log_enabled');
        ConfigQuery::write('search_log_enabled', '1');
        $this->retentionBefore = ConfigQuery::read('search_log_retention_days');
        ConfigQuery::write('search_log_retention_days', '3650');
    }

    protected function tearDown(): void
    {
        Propel::enableInstancePooling();

        if (isset($this->injector)) {
            ConfigQuery::write('search_log_enabled', $this->enabledBefore ?? '1');
            ConfigQuery::write('search_log_retention_days', $this->retentionBefore ?? '90');
            $this->getService(EventDispatcherInterface::class)->removeSubscriber($this->injector);
            $this->injector->clear();
        }

        parent::tearDown();
    }

    public function testTheSearchedTermsAreCountedAveragedConvertedAndComparedWithThePreviousPeriod(): void
    {
        $this->row('b243lamp', 4, '2025-03-02 10:00:00', true);
        $this->row('b243lamp', 2, '2025-03-03 10:00:00');
        $this->row('b243lamp', 0, '2025-03-07 23:30:00');
        $this->row('b243lamp', 6, '2025-02-25 10:00:00');
        $this->row('b243lamp', 6, '2025-03-08 00:00:00');
        $this->row('b243chair', 10, '2025-03-04 10:00:00');

        $crawler = $this->page(self::TERMS_URL.'?'.self::PERIOD.'&term=b243');

        self::assertSame(['b243lamp', 'b243chair'], $this->column($crawler, 'search-terms', 'term'));
        self::assertSame(['3', '1'], $this->column($crawler, 'search-terms', 'searches'));
        self::assertSame(['2', '10'], $this->column($crawler, 'search-terms', 'average_results'));
        self::assertSame(['33.3%', '0%'], $this->column($crawler, 'search-terms', 'conversion_rate'));
        self::assertSame(['+2', '+1'], $this->column($crawler, 'search-terms', 'trend'));
    }

    public function testChangingThePeriodChangesTheFigures(): void
    {
        $this->row('b243lamp', 4, '2025-03-02 10:00:00');
        $this->row('b243lamp', 4, '2025-02-20 10:00:00');

        $crawler = $this->page(self::TERMS_URL.'?period=custom&from=2025-02-15&to=2025-03-07&term=b243');
        self::assertSame(['2'], $this->column($crawler, 'search-terms', 'searches'));

        $crawler = $this->page(self::TERMS_URL.'?period=custom&from=2025-03-01&to=2025-03-07&term=b243');
        self::assertSame(['1'], $this->column($crawler, 'search-terms', 'searches'));
    }

    public function testTheTermsAreSortedOnTheRequestedColumn(): void
    {
        $this->row('b243alpha', 1, '2025-03-02 10:00:00');
        $this->row('b243alpha', 1, '2025-03-03 10:00:00');
        $this->row('b243alpha', 1, '2025-02-25 10:00:00');
        $this->row('b243alpha', 1, '2025-02-26 10:00:00');
        $this->row('b243alpha', 1, '2025-02-27 10:00:00');
        $this->row('b243beta', 9, '2025-03-02 10:00:00');

        $byTrend = $this->page(self::TERMS_URL.'?'.self::PERIOD.'&term=b243&order=trend&direction=desc');
        self::assertSame(['b243beta', 'b243alpha'], $this->column($byTrend, 'search-terms', 'term'));

        $bySearches = $this->page(self::TERMS_URL.'?'.self::PERIOD.'&term=b243&order=searches&direction=desc');
        self::assertSame(['b243alpha', 'b243beta'], $this->column($bySearches, 'search-terms', 'term'));

        $byResults = $this->page(self::TERMS_URL.'?'.self::PERIOD.'&term=b243&order=average_results&direction=asc');
        self::assertSame(['b243alpha', 'b243beta'], $this->column($byResults, 'search-terms', 'term'));
    }

    public function testTheSearchesWithoutResultsAreListedFromTheMostFrequentWithTheirShortcuts(): void
    {
        $this->row('b243unicorn', 0, '2025-03-02 10:00:00');
        $this->row('b243unicorn', 0, '2025-03-03 10:00:00');
        $this->row('b243dragon', 0, '2025-03-04 10:00:00');
        $this->row('b243lamp', 3, '2025-03-04 10:00:00');

        $crawler = $this->page(self::WITHOUT_RESULTS_URL.'?'.self::PERIOD.'&term=b243');

        self::assertSame(['b243unicorn', 'b243dragon'], $this->column($crawler, 'search-without-results', 'term'));
        self::assertSame(['2', '1'], $this->column($crawler, 'search-without-results', 'searches'));

        $synonym = $crawler->filter('[data-testid="datatable-search-without-results-row"]')->first()->filter('[data-testid="datatable-action-synonym"]');
        self::assertCount(1, $synonym);
        self::assertSame(
            '/admin/configuration/search-synonyms?language_id='.$this->languageId.'&term=b243unicorn&create=1',
            (string) $synonym->attr('href'),
        );
        self::assertCount(1, $crawler->filter('[data-testid="datatable-search-without-results-row"]')->first()->filter('[data-testid="datatable-action-redirect"]'));
    }

    public function testAShortcutOpensTheSynonymFormFilledWithTheTerm(): void
    {
        $crawler = $this->page('/admin/configuration/search-synonyms?language_id='.$this->languageId.'&term=b243unicorn&create=1');

        self::assertCount(1, $crawler->filter('[data-testid="search-synonym-create-reopen"]'), 'The creation form opens by itself.');
        self::assertSame('b243unicorn', $crawler->filter('#search-synonym-create-modal input[name="thelia_search_synonym_create[term]"]')->attr('value'));

        $crawler = $this->page('/admin/configuration/search-redirects?language_id='.$this->languageId.'&term=b243unicorn&create=1');

        self::assertSame('b243unicorn', $crawler->filter('input[name="thelia_search_redirect_create[term]"]')->attr('value'));
    }

    public function testTheShortcutsAreHiddenFromAnAdministratorWhoCannotCreateASynonym(): void
    {
        $this->row('b243unicorn', 0, '2025-03-02 10:00:00');
        $reader = $this->factory->restrictedAdmin([SearchLogContext::RESOURCE => [AccessManager::VIEW]]);
        $reader->eraseCredentials();
        $this->injector->setAdmin($reader);

        $crawler = $this->page(self::WITHOUT_RESULTS_URL.'?'.self::PERIOD.'&term=b243');

        self::assertSame(['b243unicorn'], $this->column($crawler, 'search-without-results', 'term'));
        self::assertCount(0, $crawler->filter('[data-testid="datatable-action-synonym"]'));
        self::assertCount(0, $crawler->filter('[data-testid="datatable-action-redirect"]'));
    }

    public function testAnAdministratorWithoutTheSearchLogRightIsRefused(): void
    {
        $nobody = $this->factory->restrictedAdmin([
            AdminResources::CUSTOMER => [AccessManager::VIEW],
            AdminController::RESOURCE_CODE => [AccessManager::VIEW],
        ]);
        $nobody->eraseCredentials();
        $this->injector->setAdmin($nobody);

        foreach ([self::TERMS_URL, self::WITHOUT_RESULTS_URL, self::TERMS_URL.'/export', self::WITHOUT_RESULTS_URL.'/export'] as $url) {
            $this->client->request('GET', $url);
            self::assertSame(403, $this->client->getResponse()->getStatusCode(), $url);
        }

        $crawler = $this->page('/admin/home');
        self::assertCount(0, $crawler->filter('[data-testid="bo-nav-search-terms"]'));
        self::assertCount(0, $crawler->filter('[data-testid="dashboard-searches"]'));
    }

    public function testTheThreeEmptyCasesSayWhatHappened(): void
    {
        $this->row('b243lamp', 3, '2025-03-02 10:00:00');

        $crawler = $this->page(self::WITHOUT_RESULTS_URL.'?'.self::PERIOD.'&term=b243');
        self::assertCount(1, $crawler->filter('[data-testid="report-search-empty-no_search_without_results"]'));

        $crawler = $this->page(self::TERMS_URL.'?'.self::EMPTY_PERIOD);
        self::assertCount(1, $crawler->filter('[data-testid="report-search-empty-no_search"]'));
        self::assertCount(0, $crawler->filter('[data-testid="datatable-search-terms"]'));

        ConfigQuery::write('search_log_enabled', '0');

        self::assertCount(1, $this->page('/admin/home')->filter('[data-testid="dashboard-searches-collection-off"]'), 'The card says the log is off too.');

        $crawler = $this->page(self::WITHOUT_RESULTS_URL.'?'.self::EMPTY_PERIOD);
        self::assertCount(1, $crawler->filter('[data-testid="report-search-empty-collection_off"]'));

        $crawler = $this->page(self::TERMS_URL.'?'.self::PERIOD.'&term=b243');
        self::assertSame(['b243lamp'], $this->column($crawler, 'search-terms', 'term'));
        self::assertCount(1, $crawler->filter('[data-testid="report-search-collection-off"]'), 'Older figures stay, with a word that nothing new comes in.');
    }

    public function testAFilterThatMatchesNothingSaysSoRatherThanThatNobodySearched(): void
    {
        $this->row('b243lamp', 3, '2025-03-02 10:00:00');
        $this->row('b243sofa', 0, '2025-03-02 11:00:00');
        $otherLanguageId = (int) LangQuery::create()->filterById($this->languageId, '<>')->filterByActive(1)->findOne()?->getId();

        $crawler = $this->page(self::TERMS_URL.'?'.self::PERIOD.'&term=b243nothing');
        self::assertCount(1, $crawler->filter('[data-testid="report-search-empty-no_match"]'));

        $crawler = $this->page(self::WITHOUT_RESULTS_URL.'?'.self::PERIOD.'&term=b243nothing');
        self::assertCount(1, $crawler->filter('[data-testid="report-search-empty-no_match"]'));

        $crawler = $this->page(self::TERMS_URL.'?'.self::PERIOD.'&language_id='.$otherLanguageId);
        self::assertCount(1, $crawler->filter('[data-testid="report-search-empty-no_match"]'));

        ConfigQuery::write('search_log_enabled', '0');

        $crawler = $this->page(self::TERMS_URL.'?'.self::PERIOD.'&term=b243nothing');
        self::assertCount(1, $crawler->filter('[data-testid="report-search-empty-no_match"]'), 'The period holds searches: turning the log on is not the answer.');
        self::assertCount(1, $crawler->filter('[data-testid="report-search-collection-off"]'));
    }

    public function testTheExportHoldsTheFilteredTermsAndDisarmsAFormula(): void
    {
        $this->row('=b243cmd', 0, '2025-03-02 10:00:00');
        $this->row('b243lamp', 2, '2025-03-02 11:00:00');

        ob_start();
        $this->client->request('GET', self::TERMS_URL.'/export?'.self::PERIOD.'&term=b243&order=term&direction=asc');
        $body = (string) ob_get_clean().$this->client->getInternalResponse()->getContent();

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertStringStartsWith('text/csv', (string) $this->client->getResponse()->headers->get('Content-Type'));
        $lines = array_values(array_filter(explode("\n", $body)));
        self::assertSame('term,language,searches,average_results,conversions,conversion_rate,previous_searches,trend', $lines[0]);
        self::assertCount(3, $lines);
        self::assertStringStartsWith("'=b243cmd,", $lines[1]);
        self::assertStringStartsWith('b243lamp,', $lines[2]);

        ob_start();
        $this->client->request('GET', self::WITHOUT_RESULTS_URL.'/export?'.self::PERIOD.'&term=b243');
        $body = (string) ob_get_clean().$this->client->getInternalResponse()->getContent();
        $lines = array_values(array_filter(explode("\n", $body)));
        self::assertSame('term,language,searches,last_searched_at', $lines[0]);
        self::assertCount(2, $lines);
        self::assertStringStartsWith("'=b243cmd,", $lines[1]);
    }

    public function testTheDashboardCountsTheSearchesWithoutResultsOfTheTermsTheScreenListsOverTheSameSevenDays(): void
    {
        $before = $this->dashboardCount();
        $yesterday = (new \DateTimeImmutable('-1 day'))->format('Y-m-d H:i:s');
        $eightDaysAgo = (new \DateTimeImmutable('-8 days'))->setTime(12, 0)->format('Y-m-d H:i:s');

        foreach (range(1, 20) as $hour) {
            $this->row('b243recent', 3, (new \DateTimeImmutable('-1 day'))->setTime($hour, 0)->format('Y-m-d H:i:s'));
            $this->row('b243old', 3, (new \DateTimeImmutable('-8 days'))->setTime($hour, 0)->format('Y-m-d H:i:s'));
        }
        $this->row('b243vain', 0, $yesterday);
        $this->row('b243vain', 0, $yesterday);
        $this->row('b243found', 0, (new \DateTimeImmutable('-2 days'))->format('Y-m-d H:i:s'));
        $this->row('b243found', 4, $yesterday);
        $this->row('b243longago', 0, $eightDaysAgo);

        $crawler = $this->page('/admin/home');
        $terms = $crawler->filter('[data-testid="dashboard-searches"] [data-testid="dashboard-searched-term"]')->each(static fn (Crawler $item): string => $item->text());

        self::assertStringContainsString('b243recent', $terms[0]);
        self::assertSame([], array_filter($terms, static fn (string $term): bool => str_contains($term, 'b243old')), 'A search of eight days ago is out of the card.');
        self::assertSame($before + 2, $this->dashboardCount(), 'Only b243vain is still without results this week and counts its two searches: a term found since and a search of eight days ago do not count.');
        self::assertCount(1, $crawler->filter('[data-testid="bo-nav-search-terms"]'));
    }

    public function testAPageBeyondTheLastShowsTheLastPage(): void
    {
        $this->row('b243lamp', 4, '2025-03-02 10:00:00');

        $crawler = $this->page(self::TERMS_URL.'?'.self::PERIOD.'&term=b243&page=99');

        self::assertSame(['b243lamp'], $this->column($crawler, 'search-terms', 'term'));
    }

    public function testNoTrendIsShownWhenThePreviousPeriodGoesBeyondTheRetention(): void
    {
        ConfigQuery::write('search_log_retention_days', '30');
        $this->row('b243lamp', 4, (new \DateTimeImmutable('-2 days'))->format('Y-m-d H:i:s'));

        $crawler = $this->page(self::TERMS_URL.'?period=30days&term=b243&order=trend&direction=desc');

        self::assertCount(1, $crawler->filter('[data-testid="report-search-trend-unavailable"]'));
        self::assertSame([''], $this->column($crawler, 'search-terms', 'trend'));
        self::assertCount(0, $crawler->filter('[data-testid="datatable-search-terms-sort-trend"]'), 'A trend that is not shown is not offered as a sort.');

        $export = $this->export(self::TERMS_URL.'/export?period=30days&term=b243');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(2, $export, implode("\n", $export));
        self::assertStringEndsWith(',,', $export[1], 'The export leaves the previous searches and the trend empty too.');

        $crawler = $this->page(self::TERMS_URL.'?period=7days&term=b243');
        self::assertCount(0, $crawler->filter('[data-testid="report-search-trend-unavailable"]'));
        self::assertSame(['+1'], $this->column($crawler, 'search-terms', 'trend'));
    }

    private function row(string $term, int $results, string $createdAt, bool $converted = false): void
    {
        (new SearchLog())
            ->setTerm($term)
            ->setLangId($this->languageId)
            ->setResultCount($results)
            ->setSearchKey(bin2hex(random_bytes(16)))
            ->setConverted($converted ? 1 : 0)
            ->setCreatedAt(new \DateTime($createdAt))
            ->save($this->getPropelConnection());
    }

    private function dashboardCount(): int
    {
        $text = trim($this->page('/admin/home')->filter('[data-testid="dashboard-searches-without-results"]')->text());
        self::assertSame(1, preg_match('/^(\d+)\b/', $text, $match), $text);

        return (int) $match[1];
    }

    /**
     * @return list<string>
     */
    private function export(string $url): array
    {
        ob_start();
        $this->client->request('GET', $url);

        $output = (string) ob_get_clean();

        return array_values(array_filter(explode("\n", $output.$this->client->getInternalResponse()->getContent())));
    }

    private function page(string $url): Crawler
    {
        $this->assertPageRenders($url);

        return $this->client->getCrawler();
    }

    /**
     * @return list<string>
     */
    private function column(Crawler $crawler, string $table, string $column): array
    {
        return array_values($crawler->filter('[data-testid="datatable-'.$table.'-row"] [data-testid="datatable-'.$table.'-cell-'.$column.'"]')->each(
            static fn (Crawler $cell): string => trim($cell->text()),
        ));
    }
}
