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

namespace BackOfficeDefaultTwigBundle\Tests\Unit\Coupon;

use BackOfficeDefaultTwigBundle\Repository\CustomerGroupRepository;
use BackOfficeDefaultTwigBundle\Service\Coupon\CouponConditionsRenderer;
use BackOfficeDefaultTwigBundle\Service\Customer\CustomerChoiceProvider;
use BackOfficeDefaultTwigBundle\Service\I18n\CountryStateProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Translation\IdentityTranslator;
use Thelia\Condition\ConditionFactory;
use Thelia\Condition\Exception\InvalidConditionValueException;
use Thelia\Condition\Implementation\ConditionInterface;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * A list of a condition (customers, products, countries...) posts nothing when no
 * choice is left in it: the condition must be refused, not built without that value.
 */
final class CouponConditionsRendererTest extends TestCase
{
    private const SERVICE_ID = 'thelia.condition.for_some_customers';

    public function testAListLeftWithoutAnyChoiceIsRefused(): void
    {
        $factory = $this->createMock(ConditionFactory::class);
        $factory->expects(self::never())->method('build');

        $this->expectException(InvalidConditionValueException::class);

        $this->renderer($factory)->buildConditionFromRequest($this->request(['customers' => ['operator' => 'in']]));
    }

    public function testEveryChoiceOfAListReachesTheCondition(): void
    {
        $condition = $this->createStub(ConditionInterface::class);
        $factory = $this->createMock(ConditionFactory::class);
        $factory->expects(self::once())
            ->method('build')
            ->with(self::SERVICE_ID, ['customers' => 'in'], ['customers' => ['3', '7', '12']])
            ->willReturn($condition);

        $built = $this->renderer($factory)->buildConditionFromRequest(
            $this->request(['customers' => ['operator' => 'in', 'value' => ['3', '7', '12']]]),
        );

        self::assertSame($condition, $built);
    }

    public function testASingleValueLeftEmptyStillReachesTheCondition(): void
    {
        $condition = $this->createStub(ConditionInterface::class);
        $factory = $this->createMock(ConditionFactory::class);
        $factory->expects(self::once())
            ->method('build')
            ->with(self::SERVICE_ID, ['price' => '>='], ['price' => ''])
            ->willReturn($condition);

        $this->renderer($factory)->buildConditionFromRequest($this->request(['price' => ['operator' => '>=', 'value' => '']]));
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function request(array $fields): Request
    {
        return new Request([], ['categoryCondition' => self::SERVICE_ID] + $fields);
    }

    private function renderer(ConditionFactory&MockObject $factory): CouponConditionsRenderer
    {
        $container = new Container();
        $container->set(self::SERVICE_ID, new \stdClass());

        return new CouponConditionsRenderer(
            new Environment(new ArrayLoader()),
            new IdentityTranslator(),
            (new \ReflectionClass(CountryStateProvider::class))->newInstanceWithoutConstructor(),
            (new \ReflectionClass(CustomerChoiceProvider::class))->newInstanceWithoutConstructor(),
            (new \ReflectionClass(CustomerGroupRepository::class))->newInstanceWithoutConstructor(),
            $factory,
            $container,
            new RequestStack(),
        );
    }
}
