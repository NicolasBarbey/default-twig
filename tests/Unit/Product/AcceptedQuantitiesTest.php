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

namespace BackOfficeDefaultTwigBundle\Tests\Unit\Product;

use BackOfficeDefaultTwigBundle\Service\Product\AcceptedQuantities;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\IdentityTranslator;
use Thelia\Domain\Catalog\Quantity\QuantityRule;

final class AcceptedQuantitiesTest extends TestCase
{
    protected function setUp(): void
    {
        if (!property_exists(QuantityRule::class, 'maxQuantity')) {
            self::markTestSkipped('The installed core has no maximum quantity yet.');
        }
    }

    public function testTheFirstMultipleOfTheStepFromTheMinimumOpensTheList(): void
    {
        self::assertSame('12, 18, 24, 30… with no maximum', $this->of(new QuantityRule(minQuantity: 7, step: 6)));
    }

    public function testTheLargestQuantityIsTheLastMultipleOfTheStepUnderTheMaximum(): void
    {
        self::assertSame('6, 12, 18, 24… up to 120', $this->of(new QuantityRule(step: 6, maxQuantity: 125)));
    }

    public function testAShortListEndsAtTheMaximum(): void
    {
        self::assertSame('Only 6, 12', $this->of(new QuantityRule(minQuantity: 6, step: 6, maxQuantity: 12)));
    }

    public function testAQuantitySoldByMeasureIsWrittenWithTheDecimalSeparatorOfTheLanguageAndListedApart(): void
    {
        self::assertSame('0,5; 0,75; 1; 1,25… with no maximum', $this->of(new QuantityRule(minQuantity: 0.5, step: 0.25, decimals: 2), 'fr_FR'));
    }

    private function of(QuantityRule $rule, string $locale = 'en_US'): string
    {
        return (new AcceptedQuantities(new IdentityTranslator()))->of($rule, $locale);
    }
}
