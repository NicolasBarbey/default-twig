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

namespace BackOfficeDefaultTwigBundle\Tests\Unit\EventListener;

use BackOfficeDefaultTwigBundle\EventListener\PostOnlyRouteListener;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\RouterInterface;

/**
 * A POST-only action of the theme answers 405 to a GET, even through a routed
 * sub-request. The error page of a failed POST, a GET sub-request that names its
 * controller, is left alone: refusing it would hide the error the merchant has to read.
 */
final class PostOnlyRouteListenerTest extends TestCase
{
    private const PATH = '/admin/coupon/7/condition/delete/0';

    public function testAGetOnAPostOnlyActionIsRefused(): void
    {
        $event = $this->event(Request::create(self::PATH, 'GET'), HttpKernelInterface::MAIN_REQUEST);

        (new PostOnlyRouteListener($this->postOnlyRouter()))($event);

        self::assertSame(Response::HTTP_METHOD_NOT_ALLOWED, $event->getResponse()?->getStatusCode());
    }

    public function testARoutedSubRequestIsRefusedToo(): void
    {
        $event = $this->event(Request::create(self::PATH, 'GET'), HttpKernelInterface::SUB_REQUEST);

        (new PostOnlyRouteListener($this->postOnlyRouter()))($event);

        self::assertSame(Response::HTTP_METHOD_NOT_ALLOWED, $event->getResponse()?->getStatusCode());
    }

    public function testTheErrorPageOfAFailedPostIsNotRefused(): void
    {
        $errorPage = Request::create(self::PATH, 'GET');
        $errorPage->attributes->set('_controller', 'error_controller');

        $event = $this->event($errorPage, HttpKernelInterface::SUB_REQUEST);

        (new PostOnlyRouteListener($this->postOnlyRouter()))($event);

        self::assertNull($event->getResponse());
    }

    private function event(Request $request, int $requestType): RequestEvent
    {
        return new RequestEvent($this->createStub(HttpKernelInterface::class), $request, $requestType);
    }

    /**
     * A router whose only route is a POST-only action of the theme on self::PATH.
     */
    private function postOnlyRouter(): RouterInterface
    {
        return new class implements RouterInterface {
            private RequestContext $context;

            public function __construct()
            {
                $this->context = new RequestContext();
            }

            public function setContext(RequestContext $context): void
            {
                $this->context = $context;
            }

            public function getContext(): RequestContext
            {
                return $this->context;
            }

            public function getRouteCollection(): RouteCollection
            {
                return new RouteCollection();
            }

            public function generate(string $name, array $parameters = [], int $referenceType = self::ABSOLUTE_PATH): string
            {
                return PostOnlyRouteListenerTest::class;
            }

            public function match(string $pathinfo): array
            {
                if ($this->context->getMethod() !== 'POST') {
                    throw new MethodNotAllowedException(['POST']);
                }

                return ['_controller' => 'BackOfficeDefaultTwigBundle\\Controller\\CouponController::conditionDelete'];
            }
        };
    }
}
