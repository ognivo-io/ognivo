<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use App\PHPStan\Rules\MaxNestingDepthRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/**
 * @extends RuleTestCase<MaxNestingDepthRule>
 */
final class MaxNestingDepthRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new MaxNestingDepthRule(
            strictPaths: ['tests/Fixtures/PhpStan/Strict'],
            baseDir: dirname(__DIR__, 3),
        );
    }

    public function test_enforces_max_nesting_depth_in_strict_paths(): void
    {
        $this->analyse(
            [__DIR__.'/../../Fixtures/PhpStan/Strict/MaxNestingDepthFixture.php'],
            [
                [
                    'Control structure nesting depth 3 exceeds the maximum allowed depth of 2.',
                    26,
                ],
                [
                    'Control structure nesting depth 3 exceeds the maximum allowed depth of 2.',
                    41,
                ],
            ],
        );
    }

    public function test_does_not_report_outside_strict_paths(): void
    {
        $this->analyse(
            [__DIR__.'/../../Fixtures/PhpStan/OutsideStrictFixture.php'],
            [],
        );
    }
}
