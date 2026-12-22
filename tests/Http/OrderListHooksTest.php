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
use Thelia\Core\Event\Hook\HookRenderEvent;
use Thelia\Core\Template\TemplateDefinition;
use Thelia\Model\ConfigQuery;
use Thelia\Model\OrderStatus;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * What the orders list tells the modules that hook into it: the order of a row, and the filters of the
 * search in progress under the list.
 */
final class OrderListHooksTest extends WebIntegrationTestCase
{
    private const ROW_HOOK_EVENT = 'hook.'.TemplateDefinition::BACK_OFFICE.'.orders.table-row';

    private const BOTTOM_HOOK_EVENT = 'hook.'.TemplateDefinition::BACK_OFFICE.'.orders.bottom';

    private AdminSessionInjector $injector;

    private FixtureFactory $factory;

    /** @var list<array{string, callable}> */
    private array $listeners = [];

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
        $dispatcher = $this->getService(EventDispatcherInterface::class);
        foreach ($this->listeners as [$eventName, $listener]) {
            $dispatcher->removeListener($eventName, $listener);
        }
        if (isset($this->injector)) {
            $this->injector->clear();
        }

        parent::tearDown();
    }

    public function testTheRowHookGetsTheIdAndTheReferenceOfItsOrder(): void
    {
        $order = $this->factory->order($this->factory->customer($this->factory->customerTitle()), ['statusCode' => OrderStatus::CODE_PAID]);

        $seen = [];
        $this->listen(self::ROW_HOOK_EVENT, static function (HookRenderEvent $event) use (&$seen): void {
            $seen[] = [$event->getArgument('order_id'), $event->getArgument('order_ref')];
        });

        $this->client->request('GET', '/admin/orders?q='.urlencode((string) $order->getRef()));
        self::assertResponseIsSuccessful();

        self::assertSame([[$order->getId(), $order->getRef()]], $seen, 'The hook is told which order its row belongs to.');
    }

    public function testTheBottomHookGetsTheFiltersOfTheSearchInProgress(): void
    {
        $order = $this->factory->order($this->factory->customer($this->factory->customerTitle()), ['statusCode' => OrderStatus::CODE_PAID]);

        $filters = null;
        $this->listen(self::BOTTOM_HOOK_EVENT, static function (HookRenderEvent $event) use (&$filters): void {
            $filters = $event->getArgument('filters');
        });

        $this->client->request('GET', '/admin/orders?q='.urlencode((string) $order->getRef()).'&status_ids[]=2');
        self::assertResponseIsSuccessful();

        self::assertSame(['status_ids' => [2], 'q' => (string) $order->getRef()], $filters, 'The filters come as the query string carries them.');
    }

    public function testTheBottomHookGetsNoFilterOnAnUnfilteredList(): void
    {
        $filters = 'unset';
        $this->listen(self::BOTTOM_HOOK_EVENT, static function (HookRenderEvent $event) use (&$filters): void {
            $filters = $event->getArgument('filters');
        });

        $this->client->request('GET', '/admin/orders');
        self::assertResponseIsSuccessful();

        self::assertSame([], $filters);
    }

    private function listen(string $eventName, callable $listener): void
    {
        $this->getService(EventDispatcherInterface::class)->addListener($eventName, $listener);
        $this->listeners[] = [$eventName, $listener];
    }
}
