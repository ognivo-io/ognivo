<?php

declare(strict_types=1);

namespace Tests\Unit\PHPStan;

use App\PHPStan\Rules\NoElseRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/**
 * @extends RuleTestCase<NoElseRule>
 */
final class NoElseRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new NoElseRule(
            strictPaths: ['tests/Fixtures/PhpStan/Strict'],
            baseDir: dirname(__DIR__, 3),
        );
    }

    public function test_reports_else_and_elseif_in_strict_paths_and_honours_ignore(): void
    {
        $this->analyse(
            [__DIR__.'/../../Fixtures/PhpStan/Strict/NoElseFixture.php'],
            [
                [
                    'Using "else" is forbidden in strict paths. Use early returns instead.',
                    13,
                ],
                [
                    'Using "elseif" is forbidden in strict paths. Use early returns or match instead.',
                    22,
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
