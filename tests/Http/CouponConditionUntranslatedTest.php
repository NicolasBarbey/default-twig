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

use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Model\ConfigQuery;
use Thelia\Model\CouponI18n;
use Thelia\Model\CouponI18nQuery;
use Thelia\Model\Map\CouponI18nTableMap;
use Thelia\Model\Map\CouponTableMap;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * A coupon without a translation in Propel's default locale keeps conditions that can be
 * saved, listed, reordered and deleted.
 */
final class CouponConditionUntranslatedTest extends WebIntegrationTestCase
{
    private AdminSessionInjector $injector;

    private FixtureFactory $factory;

    protected function setUp(): void
    {
        parent::setUp();

        if (ConfigQuery::read('active-admin-template') !== 'default-twig') {
            self::markTestSkipped('The Twig back-office is not the active admin template of the test shop: its routes are not registered.');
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
        if (isset($this->injector)) {
            $this->getService(EventDispatcherInterface::class)->removeSubscriber($this->injector);
            $this->injector->clear();
        }

        parent::tearDown();
    }

    public function testTheConditionsOfACouponTranslatedInFrenchOnlyAreSavedAndDeleted(): void
    {
        $couponId = (int) $this->factory->coupon()->getId();
        CouponI18nQuery::create()->filterById($couponId)->delete($this->getPropelConnection());
        (new CouponI18n())
            ->setId($couponId)
            ->setLocale('fr_FR')
            ->setTitle('Remise de printemps')
            ->setShortDescription('Remise')
            ->setDescription('Remise de printemps')
            ->save($this->getPropelConnection());
        $crawler = $this->client->request('GET', '/admin/coupon/update/'.$couponId);
        $token = (string) $crawler->filter('meta[name="bo-token"]')->attr('content');

        $this->forgetLoadedCoupons();
        $this->client->request('POST', '/admin/coupon/'.$couponId.'/condition/save', [
            'categoryCondition' => 'thelia.condition.match_for_total_amount',
            'price' => ['operator' => '>', 'value' => '100'],
            'currency' => ['operator' => '==', 'value' => 'EUR'],
            '_token' => $token,
        ]);
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), 'The condition is saved.');

        $this->forgetLoadedCoupons();
        $this->client->request('GET', '/admin/coupon/draw/conditionsSummaries/'.$couponId);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('data-condition-index="0"', (string) $this->client->getResponse()->getContent());

        $this->forgetLoadedCoupons();
        $this->client->request('POST', '/admin/coupon/'.$couponId.'/condition/delete/0', ['_token' => $token]);
        self::assertSame(200, $this->client->getResponse()->getStatusCode(), 'The condition is deleted.');

        self::assertSame(
            ['fr_FR'],
            CouponI18nQuery::create()->filterById($couponId)->select(['locale'])->find($this->getPropelConnection())->getData(),
            'No empty translation is created on the way.',
        );
    }

    /**
     * Each request of the back office runs in its own process: none of them finds the coupon,
     * or a translation, already loaded by the previous one.
     */
    private function forgetLoadedCoupons(): void
    {
        CouponTableMap::clearInstancePool();
        CouponI18nTableMap::clearInstancePool();
    }
}
