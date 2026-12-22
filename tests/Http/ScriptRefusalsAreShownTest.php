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

use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Thelia\Model\ConfigQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

/**
 * No browser runs these scripts in the tests: what the server answers to a refused request, and
 * what the scripts do with the answer, are read here. A script that ignores a refusal leaves the
 * administrator on a page where nothing happens.
 */
final class ScriptRefusalsAreShownTest extends WebIntegrationTestCase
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
        $this->injector->clear();

        parent::tearDown();
    }

    public function testAConditionWithoutItsAmountIsRefusedWithASentenceAndTheEditorHasAPlaceForIt(): void
    {
        $coupon = $this->factory->coupon();
        $crawler = $this->client->request('GET', '/admin/coupon/update/'.$coupon->getId());
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertCount(1, $crawler->filter('[data-testid="coupon-condition-error"][data-bo-coupon-form-target="conditionAlert"]'), 'The editor has a place to say why a condition was refused.');
        self::assertNotSame('', (string) $crawler->filter('[data-controller="bo-coupon-form"]')->attr('data-bo-coupon-form-failure-message-value'));

        $token = (string) $crawler->filter('meta[name="bo-token"]')->attr('content');
        $this->client->request('POST', '/admin/coupon/'.$coupon->getId().'/condition/save', [
            'categoryCondition' => 'thelia.condition.match_for_total_amount',
            'price' => ['operator' => '>', 'value' => ''],
            'currency' => ['operator' => '==', 'value' => 'EUR'],
            '_token' => $token,
        ]);

        $response = $this->client->getResponse();
        self::assertSame(400, $response->getStatusCode());
        self::assertSame('Please check the parameters of this condition: some of them are missing or invalid.', (string) $response->getContent());
    }

    public function testAConditionWithoutAnyChoiceInItsListIsRefusedWithTheSameSentence(): void
    {
        $coupon = $this->factory->coupon();
        $crawler = $this->client->request('GET', '/admin/coupon/update/'.$coupon->getId());

        // A multiple select without any choice posts no value at all, only its operator.
        $this->client->request('POST', '/admin/coupon/'.$coupon->getId().'/condition/save', [
            'categoryCondition' => 'thelia.condition.for_some_customers',
            'customers' => ['operator' => 'in'],
            '_token' => (string) $crawler->filter('meta[name="bo-token"]')->attr('content'),
        ]);

        $response = $this->client->getResponse();
        self::assertSame(400, $response->getStatusCode());
        self::assertSame('Please check the parameters of this condition: some of them are missing or invalid.', (string) $response->getContent());
    }

    public function testTheCouponScriptNeverSwallowsARefusal(): void
    {
        $script = $this->asset('bo-coupon-form_controller.js');

        self::assertStringNotContainsString('.catch(() => {})', $script);
        self::assertStringContainsString('this.refuse(response)', $script);
        self::assertStringContainsString('showConditionAlert(this.sentenceOf(error))', $script);
        self::assertSame(3, substr_count($script, 'this.refuse(response)'), 'Saving, deleting and refreshing the conditions all report the refusal.');
        self::assertSame(0, substr_count($script, 'this.showConditionAlert(error.message)'), 'A failed fetch has no sentence: the generic message is shown, never a raw error.');
        self::assertSame(1, substr_count($script, "error instanceof TypeError ? '' : error.message"));
        self::assertMatchesRegularExpression("/static targets = \\[[^\\]]*'conditionAlert'/s", $script);
    }

    public function testTheUploadScriptShowsTheMessageOfTheServerAndKeepsAnErrorUntilItIsClosed(): void
    {
        $script = $this->asset('bo-file-upload_controller.js');

        self::assertStringContainsString('body.error', $script, 'The message is read from the JSON answer, not shown as raw JSON.');
        self::assertStringNotContainsString('throw new Error(await response.text())', $script);
        self::assertStringNotContainsString("'Uploading…'", $script, 'The labels come from the template, in the language of the administrator.');
        // The error branch returns before the timer that hides the other messages.
        self::assertMatchesRegularExpression("/kind === 'error'\\) \\{.*?return;\\s*\\}.*?setTimeout/s", $script);

        $template = (string) file_get_contents(__DIR__.'/../../file/_form.html.twig');
        self::assertStringContainsString('data-bo-file-upload-uploading-label-value=', $template);
        self::assertStringContainsString('data-bo-file-upload-error-label-value=', $template);
        self::assertStringContainsString('data-bo-file-upload-close-label-value=', $template);
    }

    private function asset(string $name): string
    {
        return (string) file_get_contents(__DIR__.'/../../assets/controllers/'.$name);
    }
}
