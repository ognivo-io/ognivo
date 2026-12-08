<?php

declare(strict_types=1);

namespace Tests\Fixtures\PhpStan;

final class OutsideStrictFixture
{
    public function legacyMethod(int $x, array $items): int
    {
        if ($x > 0) {
            foreach ($items as $item) {
                if ($item > 0) {
                    if ($item < 10) {
                        return 1;
                    }
                }
            }
        } elseif ($x < 0) {
            return -1;
        } else {
            return 0;
        }

        return 0;
    }
}
