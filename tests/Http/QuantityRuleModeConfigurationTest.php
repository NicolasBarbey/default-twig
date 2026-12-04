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
use Thelia\Domain\Catalog\Quantity\QuantityRuleMode;
use Thelia\Model\ConfigQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

final class QuantityRuleModeConfigurationTest extends WebIntegrationTestCase
{
    private AdminSessionInjector $injector;

    protected function setUp(): void
    {
        parent::setUp();

        if (ConfigQuery::read('active-admin-template') !== 'default-twig') {
            self::markTestSkipped('The Twig back-office is not the active admin template of the test shop: its routes are not registered.');
        }

        if (!enum_exists(QuantityRuleMode::class)) {
            self::markTestSkipped('The core installed has no quantity rule mode yet.');
        }

        $this->injector = new AdminSessionInjector();
        $this->getService(EventDispatcherInterface::class)->addSubscriber($this->injector);

        $admin = (new FixtureFactory($this->getPropelConnection()))->admin();
        $admin->eraseCredentials();
        $this->injector->setAdmin($admin);
    }

    protected function tearDown(): void
    {
        if (isset($this->injector)) {
            $this->getService(EventDispatcherInterface::class)->removeSubscriber($this->injector);
            $this->injector->clear();
        }

        ConfigQuery::resetCache();

        parent::tearDown();
    }

    public function testBothBehavioursAreOfferedAndTheStoredOneIsSelected(): void
    {
        ConfigQuery::write(QuantityRuleMode::CONFIG_KEY, QuantityRuleMode::RoundUp->value, false);

        $crawler = $this->client->request('GET', '/admin/configuration/store');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        $options = $crawler->filter('[data-testid="config-store-quantity-rule-mode"] option');
        self::assertSame([QuantityRuleMode::Refuse->value, QuantityRuleMode::RoundUp->value], $options->each(static fn ($option): string => (string) $option->attr('value')));
        self::assertSame(QuantityRuleMode::RoundUp->value, $crawler->filter('[data-testid="config-store-quantity-rule-mode"] option[selected]')->attr('value'));
    }

    public function testAShopWithoutTheSettingShowsTheRefusalItApplies(): void
    {
        ConfigQuery::create()->filterByName(QuantityRuleMode::CONFIG_KEY)->delete($this->getPropelConnection());
        ConfigQuery::resetCache();

        $crawler = $this->client->request('GET', '/admin/configuration/store');

        self::assertSame(QuantityRuleMode::Refuse->value, $crawler->filter('[data-testid="config-store-quantity-rule-mode"] option[selected]')->attr('value'));
    }

    public function testTheBehaviourIsSaved(): void
    {
        $this->submitStore(QuantityRuleMode::RoundUp->value);
        self::assertSame(QuantityRuleMode::RoundUp->value, $this->storedValue());

        $this->submitStore(QuantityRuleMode::Refuse->value);
        self::assertSame(QuantityRuleMode::Refuse->value, $this->storedValue());
    }

    public function testAnUnknownBehaviourIsRefused(): void
    {
        ConfigQuery::write(QuantityRuleMode::CONFIG_KEY, QuantityRuleMode::Refuse->value, false);

        $this->submitStore('round_down', false);

        self::assertSame(400, $this->client->getResponse()->getStatusCode());
        self::assertSame(QuantityRuleMode::Refuse->value, $this->storedValue());
    }

    private function submitStore(string $mode, bool $expectRedirect = true): void
    {
        $crawler = $this->client->request('GET', '/admin/configuration/store');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        $form = $crawler->filter('[data-testid="config-store-save-stay"]')->form([
            'thelia_configuration_store[store_name]' => 'Test Store',
            'thelia_configuration_store[store_email]' => 'store@test.com',
            'thelia_configuration_store[store_notification_emails]' => 'store@test.com',
            'thelia_configuration_store[store_address1]' => '1 Main Street',
            'thelia_configuration_store[store_zipcode]' => '75001',
            'thelia_configuration_store[store_city]' => 'Paris',
        ]);

        $form->disableValidation();
        $form->setValues(['thelia_configuration_store[quantity_rule_mode]' => $mode]);

        $this->client->submit($form);

        if ($expectRedirect) {
            self::assertSame(302, $this->client->getResponse()->getStatusCode(), 'A 400 means the form was rejected.');
        }
    }

    private function storedValue(): ?string
    {
        ConfigQuery::resetCache();

        return ConfigQuery::create()->findOneByName(QuantityRuleMode::CONFIG_KEY)?->getValue();
    }
}
