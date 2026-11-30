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

/**
 * The theme installs on a core that may predate the search log: its screens, its menu entries
 * and its dashboard card exist only on a core that carries the statistics. The class is named
 * by a string, so that a core without it is only a `false` here.
 */
final class SearchLogContext
{
    public const RESOURCE = 'admin.search.log';

    private const STATISTICS = 'Thelia\Domain\Search\Log\Statistics\SearchLogStatistics';

    private static ?string $statisticsOverride = null;

    public static function coreHasSearchLog(): bool
    {
        return class_exists(self::$statisticsOverride ?? self::STATISTICS);
    }

    /**
     * @internal for the tests: null restores the real class
     */
    public static function pretendTheStatisticsAre(?string $class): void
    {
        self::$statisticsOverride = $class;
    }
}
