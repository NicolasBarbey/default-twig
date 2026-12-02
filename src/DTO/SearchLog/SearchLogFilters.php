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

namespace BackOfficeDefaultTwigBundle\DTO\SearchLog;

use BackOfficeDefaultTwigBundle\DTO\Dashboard\DateRange;
use BackOfficeDefaultTwigBundle\UiComponents\DataTable\ListSort;
use Symfony\Component\HttpFoundation\Request;
use Thelia\Domain\Search\Log\Statistics\SearchLogFilter;

final readonly class SearchLogFilters
{
    public const SORTABLE_FIELDS = ['term', 'searches', 'average_results', 'conversion_rate', 'trend'];
    public const DEFAULT_SORT = 'searches';

    private const MAX_TERM_LENGTH = 255;

    public function __construct(
        public DateRange $range,
        public ?int $langId,
        public string $term,
        public ListSort $sort,
        public int $page,
    ) {
    }

    /**
     * @param list<int> $langIds
     */
    public static function fromRequest(Request $request, array $langIds): self
    {
        $langId = (int) $request->query->get('language_id', 0);

        return new self(
            DateRange::fromRequest($request),
            \in_array($langId, $langIds, true) ? $langId : null,
            mb_substr(trim((string) $request->query->get('term', '')), 0, self::MAX_TERM_LENGTH),
            ListSort::fromRequest($request, self::SORTABLE_FIELDS, self::DEFAULT_SORT, 'desc'),
            max(1, (int) $request->query->get('page', 1)),
        );
    }

    public function forCore(): SearchLogFilter
    {
        return new SearchLogFilter(
            $this->range->from,
            $this->range->to->modify('+1 second'),
            $this->langId,
            '' === $this->term ? null : $this->term,
        );
    }

    public function narrowed(): bool
    {
        return null !== $this->langId || '' !== $this->term;
    }

    public function periodOnly(): SearchLogFilter
    {
        return new SearchLogFilter($this->range->from, $this->range->to->modify('+1 second'));
    }

    /**
     * The period, the language and the term, which every link of the screen keeps.
     *
     * @return array<string, string|int>
     */
    public function queryParameters(): array
    {
        $parameters = ['period' => $this->range->preset];

        if (DateRange::PRESET_CUSTOM === $this->range->preset) {
            $parameters['from'] = $this->range->from->format('Y-m-d');
            $parameters['to'] = $this->range->to->format('Y-m-d');
        }

        if (null !== $this->langId) {
            $parameters['language_id'] = $this->langId;
        }

        if ('' !== $this->term) {
            $parameters['term'] = $this->term;
        }

        return $parameters;
    }
}
