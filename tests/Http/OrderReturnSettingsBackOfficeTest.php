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

use Symfony\Component\DomCrawler\Crawler;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Thelia\Action\OrderReturn;
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Domain\OrderReturn\Service\ReturnEligibilityChecker;
use Thelia\Model\Admin;
use Thelia\Model\ConfigQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * The return settings screen: what it shows of the stored values, what it writes, and what
 * it refuses.
 */
final class OrderReturnSettingsBackOfficeTest extends WebIntegrationTestCase
{
    private const URL = '/admin/configuration/order-returns';

    private const FORM = 'thelia_order_return_settings';

    private const KEYS = [
        ReturnEligibilityChecker::ENABLED_CONFIG_KEY,
        ReturnEligibilityChecker::WINDOW_CONFIG_KEY,
        ReturnEligibilityChecker::ORDER_STATUSES_CONFIG_KEY,
        ReturnEligibilityChecker::CUMULATIVE_QUANTITY_CONFIG_KEY,
        OrderReturn::RESTOCK_MODE_CONFIG_KEY,
        ReturnEligibilityChecker::UNANSWERED_REQUEST_DAYS_CONFIG_KEY,
    ];

    private AdminSessionInjector $injector;

    private FixtureFactory $factory;

    /** @var array<string, string|null> */
    private array $storedBefore = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (ConfigQuery::read('active-admin-template') !== 'default-twig') {
            self::markTestSkipped('The Twig back-office is not the active admin template of the test shop: its routes are not registered.');
        }

        ConfigQuery::resetCache();

        foreach (self::KEYS as $key) {
            $this->storedBefore[$key] = ConfigQuery::read($key);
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
        foreach ($this->storedBefore as $key => $value) {
            if (null === $value) {
                ConfigQuery::create()->filterByName($key)->delete();
            } else {
                ConfigQuery::write($key, $value, false);
            }
        }

        ConfigQuery::resetCache();

        if (isset($this->injector)) {
            $this->getService(EventDispatcherInterface::class)->removeSubscriber($this->injector);
            $this->injector->clear();
        }

        parent::tearDown();
    }

    public function testThePageShowsTheStoredValuesAndAStoredZeroStaysZero(): void
    {
        $this->store('1', '21', 'sent,paid', '0', OrderReturn::RESTOCK_MODE_NEVER, '0');

        $crawler = $this->client->request('GET', self::URL);

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertNotNull($crawler->filter($this->field('enabled'))->attr('checked'));
        self::assertSame('21', $crawler->filter($this->field('window_days'))->attr('value'));
        self::assertSame(['paid', 'sent'], $this->tickedValues($crawler, 'order_statuses'));
        self::assertSame([], $this->tickedValues($crawler, 'cumulative_quantity'), 'The stored 0 unticks the box.');
        self::assertSame([OrderReturn::RESTOCK_MODE_NEVER], $this->tickedValues($crawler, 'restock_mode'));
        self::assertSame('0', $crawler->filter($this->field('unanswered_request_days'))->attr('value'), 'A stored 0 is shown as 0, not as the default 30.');
        self::assertCount(1, $crawler->filter('[data-testid="order-return-settings-reasons-link"]'));
    }

    public function testAMissingSettingShowsItsDefault(): void
    {
        foreach (self::KEYS as $key) {
            ConfigQuery::create()->filterByName($key)->delete();
        }
        ConfigQuery::resetCache();

        $crawler = $this->client->request('GET', self::URL);

        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertNull($crawler->filter($this->field('enabled'))->attr('checked'));
        self::assertSame('14', $crawler->filter($this->field('window_days'))->attr('value'));
        self::assertSame([], $this->tickedValues($crawler, 'order_statuses'));
        self::assertSame(['1'], $this->tickedValues($crawler, 'cumulative_quantity'));
        self::assertSame([OrderReturn::RESTOCK_MODE_RESELLABLE], $this->tickedValues($crawler, 'restock_mode'));
        self::assertSame('30', $crawler->filter($this->field('unanswered_request_days'))->attr('value'));
    }

    public function testAValidPostWritesTheSixSettings(): void
    {
        $this->store('0', '14', '', '1', OrderReturn::RESTOCK_MODE_RESELLABLE, '30');
        $crawler = $this->client->request('GET', self::URL);
        $form = $crawler->filter('[data-testid="order-return-settings-form"]')->form();

        $values = $this->posted($form->getPhpValues(), [
            'enabled' => '1',
            'window_days' => '10',
            'order_statuses' => ['sent', 'paid'],
            'restock_mode' => OrderReturn::RESTOCK_MODE_AUTO,
            'unanswered_request_days' => '0',
        ]);
        unset($values[self::FORM]['cumulative_quantity']);

        $this->client->request('POST', $form->getUri(), $values);

        self::assertTrue($this->client->getResponse()->isRedirect());
        ConfigQuery::resetCache();
        self::assertSame('1', ConfigQuery::read(ReturnEligibilityChecker::ENABLED_CONFIG_KEY));
        self::assertSame('10', ConfigQuery::read(ReturnEligibilityChecker::WINDOW_CONFIG_KEY));
        // Posted as sent then paid, stored in the order of the statuses.
        self::assertSame('paid,sent', ConfigQuery::read(ReturnEligibilityChecker::ORDER_STATUSES_CONFIG_KEY));
        self::assertSame('0', ConfigQuery::read(ReturnEligibilityChecker::CUMULATIVE_QUANTITY_CONFIG_KEY));
        self::assertSame(OrderReturn::RESTOCK_MODE_AUTO, ConfigQuery::read(OrderReturn::RESTOCK_MODE_CONFIG_KEY));
        self::assertSame('0', ConfigQuery::read(ReturnEligibilityChecker::UNANSWERED_REQUEST_DAYS_CONFIG_KEY));
    }

    public function testNothingIsWrittenWithoutTheTokenOrTheRightToUpdate(): void
    {
        $this->store('0', '14', '', '1', OrderReturn::RESTOCK_MODE_RESELLABLE, '30');
        $crawler = $this->client->request('GET', self::URL);
        $form = $crawler->filter('[data-testid="order-return-settings-form"]')->form();
        $values = $this->posted($form->getPhpValues(), ['enabled' => '1', 'window_days' => '99']);

        $withoutToken = $values;
        unset($withoutToken[self::FORM]['_token']);
        $this->client->request('POST', $form->getUri(), $withoutToken);

        $this->injector->setAdmin($this->restricted([AdminResources::ORDER_RETURN_REASON => [AccessManager::VIEW]]));
        $this->client->request('POST', $form->getUri(), $values);

        ConfigQuery::resetCache();
        self::assertSame('0', ConfigQuery::read(ReturnEligibilityChecker::ENABLED_CONFIG_KEY));
        self::assertSame('14', ConfigQuery::read(ReturnEligibilityChecker::WINDOW_CONFIG_KEY));
    }

    public function testANegativeNumberOfDaysIsRefusedAndNothingIsWritten(): void
    {
        $this->store('0', '14', '', '1', OrderReturn::RESTOCK_MODE_RESELLABLE, '30');
        $crawler = $this->client->request('GET', self::URL);
        $form = $crawler->filter('[data-testid="order-return-settings-form"]')->form();

        foreach (['window_days', 'unanswered_request_days'] as $field) {
            $this->client->request('POST', $form->getUri(), $this->posted($form->getPhpValues(), ['enabled' => '1', $field => '-1']));

            ConfigQuery::resetCache();
            self::assertSame('0', ConfigQuery::read(ReturnEligibilityChecker::ENABLED_CONFIG_KEY), $field);
            self::assertSame('14', ConfigQuery::read(ReturnEligibilityChecker::WINDOW_CONFIG_KEY), $field);
            self::assertSame('30', ConfigQuery::read(ReturnEligibilityChecker::UNANSWERED_REQUEST_DAYS_CONFIG_KEY), $field);
        }
    }

    public function testThePageIsNotShownWithoutTheRightToView(): void
    {
        $this->injector->setAdmin($this->restricted([AdminResources::STORE => [AccessManager::VIEW]]));

        $this->client->request('GET', self::URL);

        self::assertNotSame(200, $this->client->getResponse()->getStatusCode());
    }

    private function store(string $enabled, string $window, string $statuses, string $cumulative, string $restock, string $unanswered): void
    {
        ConfigQuery::write(ReturnEligibilityChecker::ENABLED_CONFIG_KEY, $enabled, false);
        ConfigQuery::write(ReturnEligibilityChecker::WINDOW_CONFIG_KEY, $window, false);
        ConfigQuery::write(ReturnEligibilityChecker::ORDER_STATUSES_CONFIG_KEY, $statuses, false);
        ConfigQuery::write(ReturnEligibilityChecker::CUMULATIVE_QUANTITY_CONFIG_KEY, $cumulative, false);
        ConfigQuery::write(OrderReturn::RESTOCK_MODE_CONFIG_KEY, $restock, false);
        ConfigQuery::write(ReturnEligibilityChecker::UNANSWERED_REQUEST_DAYS_CONFIG_KEY, $unanswered, false);
        ConfigQuery::resetCache();
    }

    private function field(string $name): string
    {
        return \sprintf('[name="%s[%s]"]', self::FORM, $name);
    }

    /**
     * @return list<string> the values of the ticked boxes or radios of a field, sorted
     */
    private function tickedValues(Crawler $crawler, string $name): array
    {
        $values = $crawler->filter(\sprintf('input[name^="%s[%s]"][checked]', self::FORM, $name))->each(
            static fn (Crawler $input): string => (string) $input->attr('value'),
        );
        sort($values);

        return $values;
    }

    /**
     * @param array<string, mixed> $phpValues what the crawler form carries, token included
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function posted(array $phpValues, array $overrides): array
    {
        $phpValues[self::FORM] = array_merge($phpValues[self::FORM], $overrides);

        return $phpValues;
    }

    private function restricted(array $grants): Admin
    {
        $admin = $this->factory->restrictedAdmin($grants);
        $admin->eraseCredentials();

        return $admin;
    }
}
