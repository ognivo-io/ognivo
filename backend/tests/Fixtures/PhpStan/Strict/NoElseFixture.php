<?php

declare(strict_types=1);

namespace Tests\Fixtures\PhpStan\Strict;

final class NoElseFixture
{
    public function withElse(int $x): int
    {
        if ($x > 0) {
            return 1;
        } else {
            return 0;
        }
    }

    public function withElseIf(int $x): int
    {
        if ($x > 0) {
            return 1;
        } elseif ($x < 0) {
            return -1;
        }

        return 0;
    }

    public function ignoredElse(int $x): int
    {
        if ($x > 0) {
            return 1;
            // @phpstan-ignore ognivo.noElse
        } else {
            return 0;
        }
    }
}
