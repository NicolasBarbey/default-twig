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

namespace BackOfficeDefaultTwigBundle\Controller\Reporting;

use BackOfficeDefaultTwigBundle\Service\Admin\AdminAccessChecker;
use BackOfficeDefaultTwigBundle\Service\Export\SpreadsheetCsv;
use BackOfficeDefaultTwigBundle\Service\SearchLog\SearchLogContext;
use BackOfficeDefaultTwigBundle\Service\SearchLog\SearchLogScreens;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;
use Thelia\Core\Security\AccessManager;
use Twig\Environment;

final class SearchLogController
{
    private const TERMS_TEMPLATE = '@BackOfficeDefaultTwig/reports/search/terms.html.twig';
    private const WITHOUT_RESULTS_TEMPLATE = '@BackOfficeDefaultTwig/reports/search/without_results.html.twig';

    public function __construct(
        private readonly AdminAccessChecker $access,
        private readonly SearchLogScreens $screens,
        private readonly Environment $twig,
    ) {
    }

    #[Route('/admin/reports/search/terms', name: SearchLogScreens::ROUTE_TERMS, methods: ['GET'])]
    public function terms(Request $request): Response
    {
        if ($denied = $this->access->check(SearchLogContext::RESOURCE, [], AccessManager::VIEW)) {
            return $denied;
        }

        if (!SearchLogContext::coreHasSearchLog()) {
            return new Response($this->twig->render(self::TERMS_TEMPLATE, ['unavailable' => true]));
        }

        return new Response($this->twig->render(
            self::TERMS_TEMPLATE,
            $this->screens->terms($this->screens->filters($request), $request->getLocale()),
        ));
    }

    #[Route('/admin/reports/search/without-results', name: SearchLogScreens::ROUTE_WITHOUT_RESULTS, methods: ['GET'])]
    public function withoutResults(Request $request): Response
    {
        if ($denied = $this->access->check(SearchLogContext::RESOURCE, [], AccessManager::VIEW)) {
            return $denied;
        }

        if (!SearchLogContext::coreHasSearchLog()) {
            return new Response($this->twig->render(self::WITHOUT_RESULTS_TEMPLATE, ['unavailable' => true]));
        }

        return new Response($this->twig->render(
            self::WITHOUT_RESULTS_TEMPLATE,
            $this->screens->termsWithoutResults($this->screens->filters($request), $request->getLocale()),
        ));
    }

    #[Route('/admin/reports/search/terms/export', name: SearchLogScreens::ROUTE_TERMS_EXPORT, methods: ['GET'])]
    public function exportTerms(Request $request): Response
    {
        if ($denied = $this->access->check(SearchLogContext::RESOURCE, [], AccessManager::VIEW)) {
            return $denied;
        }

        if (!SearchLogContext::coreHasSearchLog()) {
            return new Response('', Response::HTTP_NOT_FOUND);
        }

        return $this->csv('searched-terms', $this->screens->exportTerms($this->screens->filters($request)));
    }

    #[Route('/admin/reports/search/without-results/export', name: SearchLogScreens::ROUTE_WITHOUT_RESULTS_EXPORT, methods: ['GET'])]
    public function exportWithoutResults(Request $request): Response
    {
        if ($denied = $this->access->check(SearchLogContext::RESOURCE, [], AccessManager::VIEW)) {
            return $denied;
        }

        if (!SearchLogContext::coreHasSearchLog()) {
            return new Response('', Response::HTTP_NOT_FOUND);
        }

        return $this->csv('searches-without-results', $this->screens->exportTermsWithoutResults($this->screens->filters($request)));
    }

    /**
     * @param iterable<list<string>> $lines
     */
    private function csv(string $name, iterable $lines): StreamedResponse
    {
        $response = new StreamedResponse(static function () use ($lines): void {
            $handle = fopen('php://output', 'w');
            if ($handle === false) {
                return;
            }

            foreach ($lines as $line) {
                fwrite($handle, SpreadsheetCsv::line($line));
            }

            fclose($handle);
        });

        $response->headers->set('Content-Type', 'text/csv; charset=utf-8');
        $response->headers->set('Content-Disposition', 'attachment; filename="'.$name.'-'.date('Y-m-d').'.csv"');

        return $response;
    }
}
