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
use Thelia\Core\Security\AccessManager;
use Thelia\Core\Security\Resource\AdminResources;
use Thelia\Model\Company;
use Thelia\Model\ConfigQuery;
use Thelia\Model\Customer;
use Thelia\Model\Map\QuantityRuleAssignmentTableMap;
use Thelia\Model\Map\QuantityRuleItemTableMap;
use Thelia\Model\Map\QuantityRuleTableMap;
use Thelia\Model\ProductSaleElements;
use Thelia\Model\ProductSaleElementsQuery;
use Thelia\Model\QuantityRule;
use Thelia\Model\QuantityRuleAssignmentQuery;
use Thelia\Model\QuantityRuleItem;
use Thelia\Model\QuantityRuleItemQuery;
use Thelia\Model\QuantityRuleQuery;
use Thelia\Test\FixtureFactory;
use Thelia\Test\WebIntegrationTestCase;
use Thelia\Tests\Support\BackOffice\AdminSessionInjector;

final class QuantityRuleSetBackOfficeTest extends WebIntegrationTestCase
{
    private const LIST_URL = '/admin/pricing/quantity-rules';

    private AdminSessionInjector $injector;

    private FixtureFactory $factory;

    protected function setUp(): void
    {
        parent::setUp();

        if (ConfigQuery::read('active-admin-template') !== 'default-twig') {
            self::markTestSkipped('The Twig back-office is not the active admin template of the test shop: its routes are not registered.');
        }

        if (!class_exists(QuantityRule::class)) {
            self::markTestSkipped('This core has no quantity rule sets.');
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

    public function testTheListShowsTheSetsWithTheirCountsAndFiltersThem(): void
    {
        $pro = $this->rule('pro-q7a');
        $this->rule('retail-q7a', 50, 0);
        [, $pse] = $this->productWithAPse('Q7A-1');
        $this->item($pro, null, $pse, ['min_quantity' => '2']);
        $group = $this->factory->customerGroup();
        $this->assignment($pro, ['customer_group_id' => $group->getId()]);

        $crawler = $this->client->request('GET', self::LIST_URL);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertGreaterThan(0, $crawler->filter('[data-testid="quantity-rules-page"]')->count());
        $row = $crawler->filter('table tbody tr')->reduce(static fn ($tr): bool => str_contains($tr->text(), 'pro-q7a'))->first();
        self::assertCount(1, $row);
        self::assertMatchesRegularExpression('/\b1\b.*\b1\b/s', $row->text(), 'The counts of lines and of assignments are shown.');

        $crawler = $this->client->request('GET', self::LIST_URL.'?q=retail-q7a&active=0');
        self::assertStringContainsString('retail-q7a', $crawler->filter('table')->text());
        self::assertStringNotContainsString('pro-q7a', $crawler->filter('table')->text());

        $crawler = $this->client->request('GET', self::LIST_URL.'?q=q7a&active=1');
        self::assertStringContainsString('pro-q7a', $crawler->filter('table')->text());
        self::assertStringNotContainsString('retail-q7a', $crawler->filter('table')->text());
    }

    public function testASetIsCreatedAndItsSettingsAreSaved(): void
    {
        $token = $this->formToken(self::LIST_URL, 'thelia_quantity_rule_creation');

        $this->client->request('POST', self::LIST_URL.'/create', ['thelia_quantity_rule_creation' => [
            'code' => 'new-q7b',
            'title' => 'New set',
            'priority' => '30',
            'active' => '1',
            'locale' => 'en_US',
            '_token' => $token,
        ]]);

        $rule = QuantityRuleQuery::create()->findOneByCode('new-q7b');
        self::assertNotNull($rule, 'The set is in the database.');
        self::assertSame(30, $rule->getPriority());
        self::assertSame(1, $rule->getActive());
        self::assertTrue($this->client->getResponse()->isRedirect(self::LIST_URL.'/'.$rule->getId()));

        $saveToken = $this->formToken(self::LIST_URL.'/'.$rule->getId().'?tab=settings', 'thelia_quantity_rule_modification');
        $this->client->request('POST', self::LIST_URL.'/'.$rule->getId().'/save', ['thelia_quantity_rule_modification' => [
            'id' => (string) $rule->getId(),
            'code' => 'new-q7b',
            'title' => 'Renamed',
            'priority' => '5',
            'locale' => 'en_US',
            '_token' => $saveToken,
        ]]);

        QuantityRuleTableMap::clearInstancePool();
        $saved = QuantityRuleQuery::create()->findPk($rule->getId());
        self::assertSame(5, $saved?->getPriority());
        self::assertSame(0, $saved->getActive(), 'An unchecked switch turns the set off.');
        self::assertSame('Renamed', $saved->setLocale('en_US')->getTitle());
    }

    public function testASavedSetRefusesADuplicateCode(): void
    {
        $this->rule('taken-q7c');
        $rule = $this->rule('other-q7c');
        $token = $this->formToken(self::LIST_URL.'/'.$rule->getId().'?tab=settings', 'thelia_quantity_rule_modification');

        $this->client->request('POST', self::LIST_URL.'/'.$rule->getId().'/save', ['thelia_quantity_rule_modification' => [
            'id' => (string) $rule->getId(), 'code' => 'taken-q7c', 'priority' => '1', 'locale' => 'en_US', '_token' => $token,
        ]]);

        QuantityRuleTableMap::clearInstancePool();
        self::assertSame('other-q7c', QuantityRuleQuery::create()->findPk($rule->getId())?->getCode());
    }

    public function testASetIsDeletedWithItsLinesAndAssignments(): void
    {
        $rule = $this->rule('gone-q7d');
        [, $pse] = $this->productWithAPse('Q7D-1');
        $this->item($rule, null, $pse, ['min_quantity' => '2']);
        $this->assignment($rule, ['customer_group_id' => $this->factory->customerGroup()->getId()]);

        $this->client->request('POST', self::LIST_URL.'/delete', ['quantity_rule_id' => $rule->getId(), '_token' => $this->sessionToken()]);

        QuantityRuleTableMap::clearInstancePool();
        self::assertNull(QuantityRuleQuery::create()->findPk($rule->getId()));
        self::assertSame(0, QuantityRuleItemQuery::create()->filterByQuantityRuleId($rule->getId())->count());
        self::assertSame(0, QuantityRuleAssignmentQuery::create()->filterByQuantityRuleId($rule->getId())->count());
    }

    public function testACombinationLineIsAddedWithItsConstraintsAndShowsTheAcceptedQuantities(): void
    {
        $rule = $this->rule('items-q7e');
        [$product, $pse] = $this->productWithAPse('Q7E-1');
        $token = $this->sessionToken();

        $this->client->request('POST', self::LIST_URL.'/'.$rule->getId().'/items/add', [
            '_token' => $token,
            'product_id' => (string) $product->getId(),
            'pse_id' => (string) $pse->getId(),
            'min_quantity' => '6',
            'quantity_step' => '6',
            'max_quantity' => '60',
            'packaging_quantity' => '12',
            'packaging_code' => 'carton',
        ]);

        QuantityRuleItemTableMap::clearInstancePool();
        $item = QuantityRuleItemQuery::create()->filterByQuantityRuleId($rule->getId())->findOne();
        self::assertNotNull($item, 'The line is in the database.');
        self::assertSame($pse->getId(), $item->getProductSaleElementsId());
        self::assertNull($item->getProductId(), 'A line targets a combination or a product, not both.');
        self::assertSame(6.0, (float) $item->getMinQuantity());
        self::assertSame(6.0, (float) $item->getQuantityStep());
        self::assertSame(60.0, (float) $item->getMaxQuantity());
        self::assertSame(12.0, (float) $item->getPackagingQuantity());
        self::assertSame('carton', $item->getPackagingCode());

        $crawler = $this->client->request('GET', self::LIST_URL.'/'.$rule->getId().'?tab=items');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        $accepted = $crawler->filter(\sprintf('[data-testid="quantity-rule-item-accepted-%d"]', $item->getId()));
        self::assertSame(1, $accepted->count());
        self::assertStringContainsString('6', $accepted->text(), 'The accepted quantities are shown for the line.');
        self::assertSame('6', $crawler->filter(\sprintf('[data-testid="quantity-rule-item-%d-min"]', $item->getId()))->attr('value'));
    }

    public function testAProductLineIsAddedAndASecondOneForTheSameTargetIsRefused(): void
    {
        $rule = $this->rule('product-q7f');
        [$product] = $this->productWithAPse('Q7F-1');
        $token = $this->sessionToken();
        $payload = ['_token' => $token, 'product_id' => (string) $product->getId(), 'pse_id' => '', 'max_quantity' => '10'];

        $this->client->request('POST', self::LIST_URL.'/'.$rule->getId().'/items/add', $payload);
        $this->client->request('POST', self::LIST_URL.'/'.$rule->getId().'/items/add', $payload);

        QuantityRuleItemTableMap::clearInstancePool();
        $items = QuantityRuleItemQuery::create()->filterByQuantityRuleId($rule->getId())->find();
        self::assertCount(1, $items, 'A set has one line per product.');
        self::assertSame($product->getId(), $items[0]->getProductId());
        self::assertNull($items[0]->getProductSaleElementsId());
    }

    public function testALineACombinationCannotSellWithIsRefusedAndNothingIsWritten(): void
    {
        $rule = $this->rule('refused-q7g');
        [, $pse] = $this->productWithAPse('Q7G-1');
        $token = $this->sessionToken();

        $this->client->request('POST', self::LIST_URL.'/'.$rule->getId().'/items/add', [
            '_token' => $token,
            'pse_id' => (string) $pse->getId(),
            'quantity_step' => '0.5',
        ]);
        $this->client->followRedirect();

        self::assertStringContainsString('Q7G-1', (string) $this->client->getResponse()->getContent(), 'The refusal names the combination.');
        QuantityRuleItemTableMap::clearInstancePool();
        self::assertSame(0, QuantityRuleItemQuery::create()->filterByQuantityRuleId($rule->getId())->count(), 'The refused line is not written.');

        $item = $this->item($rule, null, $pse, ['min_quantity' => '2']);
        $this->client->request('POST', self::LIST_URL.'/'.$rule->getId().'/items/'.$item->getId().'/update', ['_token' => $token, 'quantity_step' => '0.5']);

        QuantityRuleItemTableMap::clearInstancePool();
        $unchanged = QuantityRuleItemQuery::create()->findPk($item->getId());
        self::assertSame(2.0, (float) $unchanged?->getMinQuantity(), 'The refused update leaves the line as it was.');
        self::assertNull($unchanged->getQuantityStep());
    }

    public function testALineIsUpdatedAndRemoved(): void
    {
        $rule = $this->rule('update-q7h');
        [, $pse] = $this->productWithAPse('Q7H-1');
        $item = $this->item($rule, null, $pse, ['min_quantity' => '2', 'max_quantity' => '20']);
        $token = $this->sessionToken();

        $this->client->request('POST', self::LIST_URL.'/'.$rule->getId().'/items/'.$item->getId().'/update', [
            '_token' => $token,
            'min_quantity' => '4',
            'quantity_step' => '2',
            'max_quantity' => '',
            'packaging_quantity' => '',
            'packaging_code' => '',
        ]);

        QuantityRuleItemTableMap::clearInstancePool();
        $saved = QuantityRuleItemQuery::create()->findPk($item->getId());
        self::assertSame(4.0, (float) $saved?->getMinQuantity());
        self::assertSame(2.0, (float) $saved->getQuantityStep());
        self::assertNull($saved->getMaxQuantity(), 'An emptied field goes back to the catalogue value.');

        $this->client->request('POST', self::LIST_URL.'/'.$rule->getId().'/items/'.$item->getId().'/delete', ['_token' => $token]);

        QuantityRuleItemTableMap::clearInstancePool();
        self::assertNull(QuantityRuleItemQuery::create()->findPk($item->getId()));
    }

    public function testALineOrAnAssignmentOfAnotherSetIsNeitherChangedNorRemovedThroughThisSet(): void
    {
        $mine = $this->rule('mine-q7p');
        $other = $this->rule('other-q7p');
        [, $pse] = $this->productWithAPse('Q7P-1');
        $item = $this->item($other, null, $pse, ['min_quantity' => '2']);
        $group = $this->factory->customerGroup();
        $this->assignment($other, ['customer_group_id' => $group->getId()]);
        $assignment = QuantityRuleAssignmentQuery::create()->filterByQuantityRuleId($other->getId())->findOne();
        $token = $this->sessionToken();
        $base = self::LIST_URL.'/'.$mine->getId();

        $this->client->request('POST', $base.'/items/'.$item->getId().'/update', ['_token' => $token, 'min_quantity' => '9', 'quantity_step' => '', 'max_quantity' => '', 'packaging_quantity' => '', 'packaging_code' => '']);
        $this->client->request('POST', $base.'/items/'.$item->getId().'/delete', ['_token' => $token]);
        $this->client->request('POST', $base.'/assignments/'.$assignment?->getId().'/delete', ['_token' => $token]);

        QuantityRuleItemTableMap::clearInstancePool();
        QuantityRuleAssignmentTableMap::clearInstancePool();
        self::assertSame(2.0, (float) QuantityRuleItemQuery::create()->findPk($item->getId())?->getMinQuantity());
        self::assertNotNull(QuantityRuleAssignmentQuery::create()->findPk($assignment?->getId()));
    }

    public function testACustomerOrACompanyIsNotAssignedByAnAdministratorWhoMayNotReadThem(): void
    {
        $rule = $this->rule('pick-q7q');
        $customer = $this->customer('Hidden', 'Picker');
        $company = (new Company())->setName('Hidden Q7Q');
        $company->save($this->getPropelConnection());
        $token = $this->sessionToken();

        $catalogOnly = $this->factory->restrictedAdmin([AdminResources::PRODUCT => [AccessManager::VIEW, AccessManager::CREATE, AccessManager::UPDATE, AccessManager::DELETE]]);
        $catalogOnly->eraseCredentials();
        $this->injector->setAdmin($catalogOnly);
        $base = self::LIST_URL.'/'.$rule->getId().'/assignments';

        $this->client->request('POST', $base.'/customers/add', ['_token' => $token, 'customer_id' => $customer->getId()]);
        self::assertSame(403, $this->client->getResponse()->getStatusCode());
        $this->client->request('POST', $base.'/companies/add', ['_token' => $token, 'company_id' => $company->getId()]);
        self::assertSame(403, $this->client->getResponse()->getStatusCode());

        $crawler = $this->client->request('GET', self::LIST_URL.'/'.$rule->getId().'?tab=assignments&customer_search=Picker&company_search=Hidden');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        self::assertStringNotContainsString('Hidden Q7Q', $crawler->html());
        self::assertSame(0, QuantityRuleAssignmentQuery::create()->filterByQuantityRuleId($rule->getId())->count());
    }

    public function testTheProductSearchOffersTheCombinationsOfTheProductChosen(): void
    {
        $rule = $this->rule('search-q7i');
        [$product] = $this->productWithAPse('Q7I-1');

        $crawler = $this->client->request('GET', self::LIST_URL.'/'.$rule->getId().'?tab=items&product_search=PROD-Q7I');
        self::assertSame(1, $crawler->filter(\sprintf('[data-testid="quantity-rule-product-result-%d"]', $product->getId()))->count());

        $crawler = $this->client->request('GET', self::LIST_URL.'/'.$rule->getId().'?tab=items&product_search=PROD-Q7I&pick_product='.$product->getId());
        self::assertSame(1, $crawler->filter('[data-testid="quantity-rule-item-add-form"]')->count());
        self::assertStringContainsString('Q7I-1', $crawler->filter('[data-testid="quantity-rule-item-add-target"]')->text());
    }

    public function testASetIsAssignedToGroupsCustomersAndCompaniesAndUnassigned(): void
    {
        $rule = $this->rule('assign-q7j');
        $groupA = $this->factory->customerGroup();
        $groupB = $this->factory->customerGroup();
        $customer = $this->customer('Zelda', 'Assignable');
        $company = (new Company())->setName('Acme Q7J');
        $company->save($this->getPropelConnection());
        $token = $this->sessionToken();
        $base = self::LIST_URL.'/'.$rule->getId().'/assignments';

        $this->client->request('POST', $base.'/groups', ['_token' => $token, 'group_ids' => [(string) $groupA->getId(), (string) $groupB->getId()]]);
        self::assertSame(2, QuantityRuleAssignmentQuery::create()->filterByQuantityRuleId($rule->getId())->filterByCustomerGroupId(null, \Propel\Runtime\ActiveQuery\Criteria::ISNOTNULL)->count());

        $this->client->request('POST', $base.'/groups', ['_token' => $token, 'group_ids' => [(string) $groupB->getId()]]);
        self::assertSame(1, QuantityRuleAssignmentQuery::create()->filterByQuantityRuleId($rule->getId())->filterByCustomerGroupId(null, \Propel\Runtime\ActiveQuery\Criteria::ISNOTNULL)->count(), 'The set of groups is replaced, not added to.');

        $this->client->request('POST', $base.'/customers/add', ['_token' => $token, 'customer_id' => $customer->getId()]);
        $this->client->request('POST', $base.'/customers/add', ['_token' => $token, 'customer_id' => $customer->getId()]);
        self::assertSame(1, QuantityRuleAssignmentQuery::create()->filterByQuantityRuleId($rule->getId())->filterByCustomerId($customer->getId())->count(), 'A customer is assigned once.');

        $this->client->request('POST', $base.'/companies/add', ['_token' => $token, 'company_id' => $company->getId()]);
        $this->client->request('POST', $base.'/companies/add', ['_token' => $token, 'company_id' => $company->getId()]);
        self::assertSame(1, QuantityRuleAssignmentQuery::create()->filterByQuantityRuleId($rule->getId())->filterByCompanyId($company->getId())->count(), 'A company is assigned once.');

        $crawler = $this->client->request('GET', self::LIST_URL.'/'.$rule->getId().'?tab=assignments&company_search=Acme+Q7J&customer_search=Assignable');
        self::assertSame(1, $crawler->filter(\sprintf('[data-testid="quantity-rule-company-%d"]', $company->getId()))->count());
        self::assertSame(1, $crawler->filter(\sprintf('[data-testid="quantity-rule-customer-%d"]', $customer->getId()))->count());

        foreach ([
            QuantityRuleAssignmentQuery::create()->filterByCustomerId($customer->getId())->findOne(),
            QuantityRuleAssignmentQuery::create()->filterByCompanyId($company->getId())->findOne(),
        ] as $assignment) {
            $this->client->request('POST', $base.'/'.$assignment?->getId().'/delete', ['_token' => $token]);
        }

        QuantityRuleAssignmentTableMap::clearInstancePool();
        self::assertSame(1, QuantityRuleAssignmentQuery::create()->filterByQuantityRuleId($rule->getId())->count(), 'Only the assignment to the group stays.');
    }

    public function testACompanyIsFoundByItsNameAndOfferedForAssignment(): void
    {
        $rule = $this->rule('company-q7k');
        $company = (new Company())->setName('Findable Q7K Industries');
        $company->save($this->getPropelConnection());

        $crawler = $this->client->request('GET', self::LIST_URL.'/'.$rule->getId().'?tab=assignments&company_search=Findable+Q7K');
        self::assertSame(1, $crawler->filter(\sprintf('[data-testid="quantity-rule-company-add-%d"]', $company->getId()))->count());

        $crawler = $this->client->request('GET', self::LIST_URL.'/'.$rule->getId().'?tab=assignments&company_search=Fi');
        self::assertSame(1, $crawler->filter('[data-testid="quantity-rule-company-search-short"]')->count());
    }

    public function testAnAdministratorWithoutTheRightIsRefusedOnEveryScreen(): void
    {
        $rule = $this->rule('denied-q7l');
        $token = $this->sessionToken();

        $nobody = $this->factory->restrictedAdmin([AdminResources::CUSTOMER => [AccessManager::VIEW]]);
        $nobody->eraseCredentials();
        $this->injector->setAdmin($nobody);

        foreach ([
            ['GET', self::LIST_URL, []],
            ['GET', self::LIST_URL.'/'.$rule->getId(), []],
            ['POST', self::LIST_URL.'/'.$rule->getId().'/items/add', ['_token' => $token]],
            ['POST', self::LIST_URL.'/'.$rule->getId().'/assignments/groups', ['_token' => $token]],
            ['POST', self::LIST_URL.'/delete', ['quantity_rule_id' => $rule->getId(), '_token' => $token]],
        ] as [$method, $url, $payload]) {
            $this->client->request($method, $url, $payload);
            self::assertSame(403, $this->client->getResponse()->getStatusCode(), $method.' '.$url);
        }

        self::assertNotNull(QuantityRuleQuery::create()->findPk($rule->getId()), 'Nothing was deleted.');
    }

    public function testTheRightToViewReadsButWritesNothing(): void
    {
        $rule = $this->rule('viewer-q7m');
        [, $pse] = $this->productWithAPse('Q7M-1');
        $item = $this->item($rule, null, $pse, ['min_quantity' => '2']);
        $customer = $this->customer('View', 'Only');
        $token = $this->sessionToken();

        $viewer = $this->factory->restrictedAdmin([AdminResources::PRODUCT => [AccessManager::VIEW]]);
        $viewer->eraseCredentials();
        $this->injector->setAdmin($viewer);

        foreach (['', '?tab=settings', '?tab=items', '?tab=assignments'] as $suffix) {
            $this->client->request('GET', self::LIST_URL.'/'.$rule->getId().$suffix);
            self::assertSame(200, $this->client->getResponse()->getStatusCode(), 'The right to view opens the sheet'.$suffix);
        }

        $base = self::LIST_URL.'/'.$rule->getId();
        $writes = [
            $base.'/items/add' => ['pse_id' => (string) $pse->getId(), 'min_quantity' => '3'],
            $base.'/items/'.$item->getId().'/update' => ['min_quantity' => '9'],
            $base.'/items/'.$item->getId().'/delete' => [],
            $base.'/assignments/customers/add' => ['customer_id' => (string) $customer->getId()],
            self::LIST_URL.'/delete' => ['quantity_rule_id' => $rule->getId()],
        ];
        foreach ($writes as $url => $payload) {
            $this->client->request('POST', $url, ['_token' => $token] + $payload);
            self::assertSame(403, $this->client->getResponse()->getStatusCode(), $url);
        }

        QuantityRuleItemTableMap::clearInstancePool();
        self::assertSame(1, QuantityRuleItemQuery::create()->filterByQuantityRuleId($rule->getId())->count());
        self::assertSame(2.0, (float) QuantityRuleItemQuery::create()->findPk($item->getId())?->getMinQuantity());
        self::assertSame(0, QuantityRuleAssignmentQuery::create()->filterByQuantityRuleId($rule->getId())->count());
        self::assertNotNull(QuantityRuleQuery::create()->findPk($rule->getId()));
    }

    public function testEveryWriteIsRefusedWithoutTheToken(): void
    {
        $rule = $this->rule('token-q7n');
        [, $pse] = $this->productWithAPse('Q7N-1');
        $item = $this->item($rule, null, $pse, ['min_quantity' => '2']);
        $group = $this->factory->customerGroup();
        $customer = $this->customer('No', 'Token');
        $company = (new Company())->setName('No Token Q7N');
        $company->save($this->getPropelConnection());
        $base = self::LIST_URL.'/'.$rule->getId();

        $writes = [
            self::LIST_URL.'/delete' => ['quantity_rule_id' => $rule->getId()],
            $base.'/items/add' => ['pse_id' => (string) $pse->getId(), 'min_quantity' => '3'],
            $base.'/items/'.$item->getId().'/update' => ['min_quantity' => '9'],
            $base.'/items/'.$item->getId().'/delete' => [],
            $base.'/assignments/groups' => ['group_ids' => [(string) $group->getId()]],
            $base.'/assignments/customers/add' => ['customer_id' => (string) $customer->getId()],
            $base.'/assignments/companies/add' => ['company_id' => (string) $company->getId()],
        ];

        foreach ($writes as $url => $payload) {
            $this->client->request('POST', $url, $payload + ['_token' => 'not-the-token']);
        }

        $token = $this->sessionToken();
        foreach ($writes as $url => $payload) {
            $this->client->request('POST', $url.'?_token='.$token, $payload);
        }

        QuantityRuleItemTableMap::clearInstancePool();
        QuantityRuleTableMap::clearInstancePool();
        self::assertNotNull(QuantityRuleQuery::create()->findPk($rule->getId()), 'The set is still there.');
        self::assertSame(1, QuantityRuleItemQuery::create()->filterByQuantityRuleId($rule->getId())->count(), 'No line was added or deleted.');
        self::assertSame(2.0, (float) QuantityRuleItemQuery::create()->findPk($item->getId())?->getMinQuantity(), 'The line was not changed.');
        self::assertSame(0, QuantityRuleAssignmentQuery::create()->filterByQuantityRuleId($rule->getId())->count(), 'Nothing was assigned.');
    }

    private function formToken(string $page, string $formName): string
    {
        $crawler = $this->client->request('GET', $page);
        $token = $crawler->filter(\sprintf('input[name="%s[_token]"]', $formName));
        self::assertGreaterThan(0, $token->count(), \sprintf('The page renders the %s form.', $formName));

        return (string) $token->attr('value');
    }

    private function sessionToken(string $page = self::LIST_URL): string
    {
        $html = (string) $this->client->request('GET', $page)->html();
        self::assertSame(1, preg_match('/<meta name="bo-token" content="([^"]+)"/', $html, $matches), 'The page renders the back-office token.');

        return $matches[1];
    }

    private function rule(string $code, int $priority = 100, int $active = 1): QuantityRule
    {
        $rule = (new QuantityRule())->setCode($code)->setPriority($priority)->setActive($active);
        $rule->save($this->getPropelConnection());

        return $rule;
    }

    /**
     * @param array<string, string> $columns
     */
    private function item(QuantityRule $rule, ?\Thelia\Model\Product $product, ?ProductSaleElements $pse, array $columns): QuantityRuleItem
    {
        $item = (new QuantityRuleItem())
            ->setQuantityRuleId($rule->getId())
            ->setProductId($product?->getId())
            ->setProductSaleElementsId($pse?->getId());

        foreach ($columns as $column => $value) {
            $item->setByName($column, $value, \Propel\Runtime\Map\TableMap::TYPE_FIELDNAME);
        }

        $item->save($this->getPropelConnection());

        return $item;
    }

    /**
     * @param array<string, int> $targets
     */
    private function assignment(QuantityRule $rule, array $targets): void
    {
        $assignment = (new \Thelia\Model\QuantityRuleAssignment())->setQuantityRuleId($rule->getId());
        foreach ($targets as $column => $value) {
            $assignment->setByName($column, $value, \Propel\Runtime\Map\TableMap::TYPE_FIELDNAME);
        }

        $assignment->save($this->getPropelConnection());
    }

    /**
     * @return array{0: \Thelia\Model\Product, 1: ProductSaleElements}
     */
    private function productWithAPse(string $reference): array
    {
        $currency = \Thelia\Model\CurrencyQuery::create()->findOneByByDefault(1);
        self::assertNotNull($currency);
        $product = $this->factory->product($this->factory->category(), $this->factory->taxRule(), $currency, ['ref' => 'PROD-'.$reference]);
        $pse = ProductSaleElementsQuery::create()->filterByProductId($product->getId())->findOne($this->getPropelConnection());
        self::assertNotNull($pse);
        $pse->setRef($reference)->save($this->getPropelConnection());

        return [$product, $pse];
    }

    private function customer(string $firstname, string $lastname): Customer
    {
        return $this->factory->customer($this->factory->customerTitle(), ['firstname' => $firstname, 'lastname' => $lastname]);
    }
}
