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

use PHPUnit\Framework\TestCase;

/**
 * No browser reads these tests, so the script that posts a coupon condition is read here: a
 * condition built on a list (countries, products, categories, customers, groups, delivery
 * modules) holds every item the merchant selected, not the first one only.
 */
final class CouponConditionFormScriptTest extends TestCase
{
    public function testAMultipleSelectIsPostedWithEverySelectedOption(): void
    {
        $method = $this->method('saveCondition');

        self::assertStringContainsString('selectedOptions', $method, 'The `value` of a multiple select is its first selected option only: the script reads `selectedOptions`.');
        self::assertMatchesRegularExpression('/input\.multiple/', $method);
        self::assertMatchesRegularExpression('/selectedOptions\)\.forEach\(\(option\) => formData\.append\(input\.name, option\.value\)\)/', $method, 'Each selected option is appended under the name of the select.');
    }

    public function testOnlyTheTickedRadioButtonOfAGroupIsPosted(): void
    {
        $method = $this->method('saveCondition');

        self::assertMatchesRegularExpression(
            "/\\(input\\.type === 'checkbox' \\|\\| input\\.type === 'radio'\\) && !input\\.checked\\)/",
            $method,
            'A radio button that is not ticked is left out, or the last button of the group overwrites the ticked one on the server.',
        );
    }

    public function testSavingAndDeletingAreLockedWhileAConditionRequestRuns(): void
    {
        foreach (['saveCondition', 'deleteCondition'] as $name) {
            $method = $this->method($name);

            self::assertStringContainsString('|| this.conditionChangePending', $method, $name.' does nothing while a request runs: a second one would add the condition twice, or delete the one that moved into the position.');
            self::assertStringContainsString('this.lockConditionChanges(true);', $method);
            self::assertStringContainsString('.finally(() => this.lockConditionChanges(false));', $method, 'A refused or failed request releases the lock too.');
        }

        self::assertStringContainsString('return this.refreshSummaries();', $this->method('saveCondition'), 'The lock is held until the list is redrawn.');
        self::assertStringContainsString('return fetch(this.summariesUrlValue', $this->method('refreshSummaries'));
    }

    private function method(string $name): string
    {
        $script = (string) file_get_contents(\dirname(__DIR__, 3).'/assets/controllers/bo-coupon-form_controller.js');

        self::assertSame(1, preg_match('/^    '.$name.'\([^)\n]*\) \{.*?^    \}$/ms', $script, $matches), 'The controller has a '.$name.'() method.');

        return $matches[0];
    }
}
