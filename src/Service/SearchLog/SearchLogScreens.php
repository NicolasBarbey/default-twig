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

namespace BackOfficeDefaultTwigBundle\Service\SearchLog;

use BackOfficeDefaultTwigBundle\DTO\Dashboard\DateRange;
use BackOfficeDefaultTwigBundle\DTO\SearchLog\SearchLogFilters;
use BackOfficeDefaultTwigBundle\Service\Dashboard\PeriodOptions;
use BackOfficeDefaultTwigBundle\Service\Export\SpreadsheetCsv;
use BackOfficeDefaultTwigBundle\UiComponents\DataTable\ListSort;
use BackOfficeDefaultTwigBundle\UiComponents\DataTable\RowAction;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\Search\Log\SearchLogSettings;
use Thelia\Domain\Search\Log\Statistics\SearchedTerm;
use Thelia\Domain\Search\Log\Statistics\SearchLogStatistics;
use Thelia\Domain\Search\Log\Statistics\SearchLogTermOrder;
use Thelia\Domain\Search\Log\Statistics\TermWithoutResults;
use Thelia\Model\Lang;
use Thelia\Model\LangQuery;

final readonly class SearchLogScreens
{
    public const ROUTE_TERMS = 'admin.reports.search.terms';
    public const ROUTE_WITHOUT_RESULTS = 'admin.reports.search.without_results';
    public const ROUTE_TERMS_EXPORT = 'admin.reports.search.terms.export';
    public const ROUTE_WITHOUT_RESULTS_EXPORT = 'admin.reports.search.without_results.export';

    public const EMPTY_COLLECTION_OFF = 'collection_off';
    public const EMPTY_NO_SEARCH = 'no_search';
    public const EMPTY_NO_SEARCH_WITHOUT_RESULTS = 'no_search_without_results';
    public const EMPTY_NO_MATCH = 'no_match';

    private const SYNONYMS_ROUTE = 'admin.configuration.search_synonyms.default';
    private const REDIRECTS_ROUTE = 'admin.configuration.search_redirects.default';
    private const EXPORT_BATCH = 10000;
    private const DASHBOARD_TERMS = 5;

    public function __construct(
        private PeriodOptions $periodOptions,
        private UrlGeneratorInterface $urls,
        private TranslatorInterface $translator,
    ) {
    }

    public function filters(Request $request): SearchLogFilters
    {
        return SearchLogFilters::fromRequest($request, array_keys($this->languages()));
    }

    /**
     * @return array<string, mixed>
     */
    public function terms(SearchLogFilters $filters, string $locale): array
    {
        $statistics = new SearchLogStatistics();
        $trendAvailable = $this->trendAvailable($filters);
        $order = $trendAvailable || 'trend' !== $filters->sort->field ? SearchLogTermOrder::from($filters->sort->field) : SearchLogTermOrder::Searches;
        $descending = 'desc' === $filters->sort->direction;
        $page = $statistics->terms($filters->forCore(), $order, $descending, $filters->page);

        if ([] === $page->items && $page->total > 0) {
            $page = $statistics->terms($filters->forCore(), $order, $descending, $page->pageCount());
        }

        $languages = $this->languages();
        $decimal = new \NumberFormatter($locale, \NumberFormatter::DECIMAL);
        $decimal->setAttribute(\NumberFormatter::MAX_FRACTION_DIGITS, 2);
        $percent = new \NumberFormatter($locale, \NumberFormatter::PERCENT);
        $percent->setAttribute(\NumberFormatter::MAX_FRACTION_DIGITS, 1);

        $rows = array_map(static fn (SearchedTerm $term): array => [
            'term' => $term->term,
            'language' => $languages[$term->langId]['title'] ?? '',
            'searches' => (string) $term->searches,
            'average_results' => (string) $decimal->format($term->averageResults),
            'conversion_rate' => (string) $percent->format($term->conversionRate),
            'trend' => $trendAvailable ? self::signed($term->searches - $term->previousSearches) : '',
        ], $page->items);

        return ['trend_available' => $trendAvailable] + $this->screen(
            self::ROUTE_TERMS,
            self::ROUTE_TERMS_EXPORT,
            $filters,
            $rows,
            $page->total,
            $page->page,
            $page->pageCount(),
            0 === $page->total ? $this->emptyState($filters, false) : null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function termsWithoutResults(SearchLogFilters $filters, string $locale): array
    {
        $statistics = new SearchLogStatistics();
        $page = $statistics->termsWithoutResults($filters->forCore(), $filters->page);

        if ([] === $page->items && $page->total > 0) {
            $page = $statistics->termsWithoutResults($filters->forCore(), $page->pageCount());
        }

        $languages = $this->languages();
        $dates = new \IntlDateFormatter($locale, \IntlDateFormatter::MEDIUM, \IntlDateFormatter::SHORT);

        $rows = array_map(fn (TermWithoutResults $term): array => [
            'term' => $term->term,
            'language' => $languages[$term->langId]['title'] ?? '',
            'searches' => (string) $term->searches,
            'last_searched_at' => (string) $dates->format($term->lastSearchedAt),
            '_actions' => $this->shortcuts($term),
        ], $page->items);

        return $this->screen(
            self::ROUTE_WITHOUT_RESULTS,
            self::ROUTE_WITHOUT_RESULTS_EXPORT,
            $filters,
            $rows,
            $page->total,
            $page->page,
            $page->pageCount(),
            0 === $page->total ? $this->emptyState($filters, true) : null,
        );
    }

    /**
     * The five top terms and the searches of the terms still without results over the same seven
     * days as the screens the card leads to, counted the way those screens count them.
     *
     * @return array{terms: list<array{term: string, language: string, searches: int}>, searchesWithoutResults: int, collectionOff: bool}
     */
    public function dashboardSummary(): array
    {
        $filters = new SearchLogFilters(
            DateRange::fromPreset(DateRange::PRESET_SEVEN_DAYS),
            null,
            '',
            new ListSort(SearchLogFilters::DEFAULT_SORT, 'desc'),
            1,
        );
        $statistics = new SearchLogStatistics();
        $languages = $this->languages();

        return [
            'terms' => array_map(static fn (SearchedTerm $term): array => [
                'term' => $term->term,
                'language' => $languages[$term->langId]['title'] ?? '',
                'searches' => $term->searches,
            ], $statistics->terms($filters->forCore(), SearchLogTermOrder::Searches, true, 1, self::DASHBOARD_TERMS)->items),
            'searchesWithoutResults' => $statistics->searchesWithoutResults($filters->forCore()),
            'collectionOff' => !(new SearchLogSettings())->enabled(),
        ];
    }

    /**
     * @return iterable<list<string>>
     */
    public function exportTerms(SearchLogFilters $filters): iterable
    {
        yield ['term', 'language', 'searches', 'average_results', 'conversions', 'conversion_rate', 'previous_searches', 'trend'];

        $languages = $this->languages();
        $statistics = new SearchLogStatistics();
        $trendAvailable = $this->trendAvailable($filters);
        $order = $trendAvailable || 'trend' !== $filters->sort->field ? SearchLogTermOrder::from($filters->sort->field) : SearchLogTermOrder::Searches;
        $descending = 'desc' === $filters->sort->direction;
        $pageNumber = 1;

        do {
            $page = $statistics->terms($filters->forCore(), $order, $descending, $pageNumber, self::EXPORT_BATCH);

            foreach ($page->items as $term) {
                yield array_map(SpreadsheetCsv::asText(...), [
                    $term->term,
                    $languages[$term->langId]['locale'] ?? '',
                    (string) $term->searches,
                    (string) $term->averageResults,
                    (string) $term->conversions,
                    (string) $term->conversionRate,
                    $trendAvailable ? (string) $term->previousSearches : '',
                    $trendAvailable ? (string) ($term->searches - $term->previousSearches) : '',
                ]);
            }
        } while ($pageNumber++ < $page->pageCount());
    }

    /**
     * @return iterable<list<string>>
     */
    public function exportTermsWithoutResults(SearchLogFilters $filters): iterable
    {
        yield ['term', 'language', 'searches', 'last_searched_at'];

        $languages = $this->languages();
        $statistics = new SearchLogStatistics();
        $pageNumber = 1;

        do {
            $page = $statistics->termsWithoutResults($filters->forCore(), $pageNumber, self::EXPORT_BATCH);

            foreach ($page->items as $term) {
                yield array_map(SpreadsheetCsv::asText(...), [
                    $term->term,
                    $languages[$term->langId]['locale'] ?? '',
                    (string) $term->searches,
                    $term->lastSearchedAt->format('Y-m-d H:i:s'),
                ]);
            }
        } while ($pageNumber++ < $page->pageCount());
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return array<string, mixed>
     */
    private function screen(
        string $route,
        string $exportRoute,
        SearchLogFilters $filters,
        array $rows,
        int $total,
        int $currentPage,
        int $lastPage,
        ?string $emptyState,
    ): array {
        $kept = $filters->queryParameters();
        $sort = ['order' => $filters->sort->field, 'direction' => $filters->sort->direction];
        $withoutPeriod = array_diff_key($kept, ['period' => true, 'from' => true, 'to' => true]);

        return [
            'filters' => $filters,
            'rows' => $rows,
            'total' => $total,
            'current_page' => $currentPage,
            'last_page' => $lastPage,
            'empty_state' => $emptyState,
            'collection_off' => !(new SearchLogSettings())->enabled(),
            'languages' => array_values($this->languages()),
            'period_options' => $this->periodOptions->build($filters->range, $route, $withoutPeriod + $sort),
            'form_url' => $this->urls->generate($route),
            'export_url' => $this->urls->generate($exportRoute, $kept + $sort),
            'keep_params' => $kept,
            'page_params' => $kept + $sort,
            'tabs' => [
                $this->tab('terms', $this->translator->trans('Searched terms'), self::ROUTE_TERMS, $route, $kept),
                $this->tab('without-results', $this->translator->trans('Searches without results'), self::ROUTE_WITHOUT_RESULTS, $route, $kept),
            ],
        ];
    }

    /**
     * An empty table reads as a bug: say whether every search found something, whether the
     * language or the term filters out the searches of the period, whether the log is off, or
     * whether nobody searched over the period.
     */
    private function emptyState(SearchLogFilters $filters, bool $withoutResults): string
    {
        $statistics = new SearchLogStatistics();

        if ($withoutResults && $statistics->terms($filters->forCore(), perPage: 1)->total > 0) {
            return self::EMPTY_NO_SEARCH_WITHOUT_RESULTS;
        }

        if ($filters->narrowed() && $statistics->terms($filters->periodOnly(), perPage: 1)->total > 0) {
            return self::EMPTY_NO_MATCH;
        }

        if (!(new SearchLogSettings())->enabled()) {
            return self::EMPTY_COLLECTION_OFF;
        }

        return self::EMPTY_NO_SEARCH;
    }

    /**
     * The log keeps its rows a limited number of days: past that, the previous period reads as
     * empty and every term would show a rise it never had.
     */
    private function trendAvailable(SearchLogFilters $filters): bool
    {
        $previousStart = $filters->forCore()->previousPeriodStart();
        $oldestKept = new \DateTimeImmutable(\sprintf('-%d days', (new SearchLogSettings())->retentionDays()));

        return $previousStart >= $oldestKept;
    }

    /**
     * @return list<RowAction>
     */
    private function shortcuts(TermWithoutResults $term): array
    {
        $parameters = ['language_id' => $term->langId, 'term' => $term->term, 'create' => 1];

        return [
            new RowAction(
                kind: 'synonym',
                label: $this->translator->trans('Create a synonym'),
                href: $this->urls->generate(self::SYNONYMS_ROUTE, $parameters),
                grantedAttribute: AccessManager::CREATE,
                grantedSubject: AdminResources::CONFIG,
            ),
            new RowAction(
                kind: 'redirect',
                label: $this->translator->trans('Create a redirection'),
                href: $this->urls->generate(self::REDIRECTS_ROUTE, $parameters),
                grantedAttribute: AccessManager::CREATE,
                grantedSubject: AdminResources::CONFIG,
            ),
        ];
    }

    /**
     * @param array<string, string|int> $kept
     *
     * @return array{key: string, label: string, url: string, active: bool}
     */
    private function tab(string $key, string $label, string $route, string $currentRoute, array $kept): array
    {
        return [
            'key' => $key,
            'label' => $label,
            'url' => $this->urls->generate($route, $kept),
            'active' => $route === $currentRoute,
        ];
    }

    /**
     * @return array<int, array{id: int, title: string, locale: string}>
     */
    private function languages(): array
    {
        $languages = [];

        foreach (LangQuery::create()->orderByPosition()->find() as $lang) {
            \assert($lang instanceof Lang);
            $languages[(int) $lang->getId()] = [
                'id' => (int) $lang->getId(),
                'title' => (string) $lang->getTitle(),
                'locale' => (string) $lang->getLocale(),
            ];
        }

        return $languages;
    }

    private static function signed(int $value): string
    {
        return $value > 0 ? '+'.$value : (string) $value;
    }
}
