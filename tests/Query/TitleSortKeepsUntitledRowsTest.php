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

namespace BackOfficeDefaultTwigBundle\Tests\Query;

use BackOfficeDefaultTwigBundle\Repository\BrandRepository;
use BackOfficeDefaultTwigBundle\Repository\SaleRepository;
use Thelia\Test\IntegrationTestCase;

/**
 * Sorting by a translated column never changes which rows are listed: the rows
 * with no title in the language read sort together, then by id.
 */
final class TitleSortKeepsUntitledRowsTest extends IntegrationTestCase
{
    public function testTheBrandListKeepsTheBrandsWithoutATitleInTheLanguageRead(): void
    {
        $factory = $this->createFixtureFactory();
        $first = $factory->brand(['locale' => 'en_US', 'title' => 'Zed']);
        $second = $factory->brand(['locale' => 'en_US', 'title' => 'Abc']);

        foreach (['asc', 'desc'] as $direction) {
            $ids = [];
            foreach ((new BrandRepository())->findAllSorted('title', $direction, 'fr_FR') as $brand) {
                $ids[] = (int) $brand->getId();
            }

            self::assertSame(
                [(int) $first->getId(), (int) $second->getId()],
                array_values(array_intersect($ids, [(int) $first->getId(), (int) $second->getId()])),
            );
        }
    }

    public function testTheSaleListKeepsTheSalesWithoutATitleInTheLanguageRead(): void
    {
        $factory = $this->createFixtureFactory();
        $first = $factory->sale(['locale' => 'en_US', 'title' => 'Zed', 'saleLabel' => 'Zed']);
        $second = $factory->sale(['locale' => 'en_US', 'title' => 'Abc', 'saleLabel' => 'Abc']);

        foreach (['title', 'label'] as $field) {
            foreach (['asc', 'desc'] as $direction) {
                $ids = [];
                foreach ((new SaleRepository())->findAllSorted($field, $direction, 'fr_FR') as $sale) {
                    $ids[] = (int) $sale->getId();
                }

                self::assertSame(
                    [(int) $first->getId(), (int) $second->getId()],
                    array_values(array_intersect($ids, [(int) $first->getId(), (int) $second->getId()])),
                    $field.' '.$direction,
                );
            }
        }
    }
}
