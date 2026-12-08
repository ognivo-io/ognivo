<?php

declare(strict_types=1);

namespace App\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Stmt\If_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Forbids `else` and `elseif` branches inside configured strict paths.
 *
 * @implements Rule<If_>
 */
final readonly class NoElseRule implements Rule
{
    /**
     * @param  list<string>  $strictPaths
     */
    public function __construct(
        private array $strictPaths,
        private string $baseDir,
    ) {}

    public function getNodeType(): string
    {
        return If_::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (! StrictPathMatcher::matches($scope->getFile(), $this->strictPaths, $this->baseDir)) {
            return [];
        }

        $errors = [];

        foreach ($node->elseifs as $elseif) {
            $errors[] = RuleErrorBuilder::message('Using "elseif" is forbidden in strict paths. Use early returns or match instead.')
                ->identifier('ognivo.noElse')
                ->line($elseif->getStartLine())
                ->build();
        }

        if ($node->else !== null) {
            $errors[] = RuleErrorBuilder::message('Using "else" is forbidden in strict paths. Use early returns instead.')
                ->identifier('ognivo.noElse')
                ->line($node->else->getStartLine())
                ->build();
        }

        return $errors;
    }
}
