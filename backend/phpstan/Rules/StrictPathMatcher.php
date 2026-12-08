<?php

declare(strict_types=1);

namespace App\PHPStan\Rules;

/**
 * Matches analysed file paths against configured strict-rule path prefixes.
 */
final class StrictPathMatcher
{
    /**
     * @param  list<string>  $strictPaths
     */
    public static function matches(string $filePath, array $strictPaths, string $baseDir): bool
    {
        $normalizedFile = str_replace('\\', '/', $filePath);
        $normalizedBase = rtrim(str_replace('\\', '/', $baseDir), '/').'/';

        $relative = str_starts_with($normalizedFile, $normalizedBase)
            ? substr($normalizedFile, strlen($normalizedBase))
            : ltrim($normalizedFile, '/');

        foreach ($strictPaths as $prefix) {
            $normalizedPrefix = trim(str_replace('\\', '/', $prefix), '/');
            if ($normalizedPrefix === '') {
                continue;
            }

            if ($relative === $normalizedPrefix || str_starts_with($relative, $normalizedPrefix.'/')) {
                return true;
            }
        }

        return false;
    }
}
