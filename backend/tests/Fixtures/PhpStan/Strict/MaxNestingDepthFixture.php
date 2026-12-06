<?php

declare(strict_types=1);

namespace Tests\Fixtures\PhpStan\Strict;

final class MaxNestingDepthFixture
{
    public function depthTwoAllowed(array $items): int
    {
        $count = 0;
        foreach ($items as $item) {
            if ($item > 0) {
                $count++;
            }
        }

        return $count;
    }

    public function depthThreeFlagged(array $items): int
    {
        $count = 0;
        foreach ($items as $item) {
            if ($item > 0) {
                if ($item < 10) {
                    $count++;
                }
            }
        }

        return $count;
    }

    public function closureTransparency(array $items): array
    {
        $result = [];
        if ($items !== []) {
            $result = array_filter($items, static function (int $item): bool {
                if ($item > 0) {
                    if ($item < 10) {
                        return true;
                    }
                }

                return false;
            });
        }

        return $result;
    }

    public function matchNotCounted(int $x): int
    {
        if ($x > 0) {
            return match ($x) {
                1 => (static function () use ($x): int {
                    if ($x === 1) {
                        return 10;
                    }

                    return 0;
                })(),
                default => 20,
            };
        }

        return 0;
    }

    public function nestedClassAnalyzedSeparately(bool $flag, array $items): object
    {
        if ($flag) {
            foreach ($items as $item) {
                return new class($item)
                {
                    public function __construct(private int $v) {}

                    public function check(): bool
                    {
                        if ($this->v > 0) {
                            if ($this->v < 100) {
                                return true;
                            }
                        }

                        return false;
                    }
                };
            }
        }

        return new \stdClass;
    }

    public function ignoredNesting(array $items): int
    {
        $count = 0;
        foreach ($items as $item) {
            if ($item > 0) {
                // @phpstan-ignore ognivo.maxNestingDepth
                if ($item < 10) {
                    $count++;
                }
            }
        }

        return $count;
    }
}
