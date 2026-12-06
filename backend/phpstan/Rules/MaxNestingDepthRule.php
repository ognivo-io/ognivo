<?php

declare(strict_types=1);

namespace App\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Do_;
use PhpParser\Node\Stmt\For_;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\Switch_;
use PhpParser\Node\Stmt\TryCatch;
use PhpParser\Node\Stmt\While_;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor;
use PhpParser\NodeVisitorAbstract;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Enforces a maximum control-structure nesting depth of 2 inside methods and functions in strict paths.
 *
 * @implements Rule<FunctionLike>
 */
final readonly class MaxNestingDepthRule implements Rule
{
    private const int MAX_DEPTH = 2;

    /**
     * @param  list<string>  $strictPaths
     */
    public function __construct(
        private array $strictPaths,
        private string $baseDir,
    ) {}

    public function getNodeType(): string
    {
        return FunctionLike::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (! $node instanceof ClassMethod && ! $node instanceof Function_) {
            return [];
        }

        if (! StrictPathMatcher::matches($scope->getFile(), $this->strictPaths, $this->baseDir)) {
            return [];
        }

        $stmts = $node->getStmts();
        if ($stmts === null) {
            return [];
        }

        /** @var list<IdentifierRuleError> $errors */
        $errors = [];

        $traverser = new NodeTraverser;
        $traverser->addVisitor(new class($errors, self::MAX_DEPTH) extends NodeVisitorAbstract
        {
            private int $depth = 0;

            /**
             * @param  list<IdentifierRuleError>  $errors
             */
            public function __construct(
                private array &$errors,
                private int $maxDepth,
            ) {}

            public function enterNode(Node $node): ?int
            {
                if ($node instanceof Class_) {
                    return NodeVisitor::DONT_TRAVERSE_CHILDREN;
                }

                if (! $this->isCountedControlStructure($node)) {
                    return null;
                }

                $this->depth++;

                if ($this->depth > $this->maxDepth) {
                    $this->errors[] = RuleErrorBuilder::message(sprintf(
                        'Control structure nesting depth %d exceeds the maximum allowed depth of %d.',
                        $this->depth,
                        $this->maxDepth,
                    ))
                        ->identifier('ognivo.maxNestingDepth')
                        ->line($node->getStartLine())
                        ->build();
                }

                return null;
            }

            public function leaveNode(Node $node): ?int
            {
                if ($this->isCountedControlStructure($node)) {
                    $this->depth--;
                }

                return null;
            }

            private function isCountedControlStructure(Node $node): bool
            {
                return $node instanceof If_
                    || $node instanceof For_
                    || $node instanceof Foreach_
                    || $node instanceof While_
                    || $node instanceof Do_
                    || $node instanceof Switch_
                    || $node instanceof TryCatch;
            }
        });

        $traverser->traverse($stmts);

        return $errors;
    }
}
