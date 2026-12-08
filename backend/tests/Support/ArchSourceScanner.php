<?php

declare(strict_types=1);

namespace Tests\Support;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionMethod;
use SplFileInfo;

/**
 * Reusable source-scanning and reflection helpers for architectural tests.
 */
final class ArchSourceScanner
{
    /**
     * @var list<string>
     */
    public const array FORBIDDEN_LEGACY_IPAM_IDENTIFIERS = [
        'is_'.'floating',
        'ptr_'.'record',
        'anti_'.'spoofing',
        'ip'.'Addresses',
        'ip_pool_'.'id',
    ];

    /**
     * Collect all PHP files under the given directory with normalized relative paths.
     *
     * @return list<array{path: string, relative: string, filename: string}>
     */
    public static function collectPhpFiles(string $directory): array
    {
        if (! is_dir($directory)) {
            return [];
        }

        $basePath = str_replace('\\', '/', $directory);
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($basePath, RecursiveDirectoryIterator::SKIP_DOTS)
        );

        $files = [];

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $path = str_replace('\\', '/', $file->getPathname());
            $files[] = [
                'path' => $path,
                'relative' => ltrim(substr($path, strlen($basePath)), '/'),
                'filename' => $file->getFilename(),
            ];
        }

        usort($files, static fn (array $a, array $b): int => $a['relative'] <=> $b['relative']);

        return $files;
    }

    /**
     * Strip PHP comments and docblocks from source code.
     */
    public static function stripComments(string $content): string
    {
        $stripped = '';
        foreach (token_get_all($content) as $token) {
            if (is_array($token) && ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT)) {
                continue;
            }
            $stripped .= is_array($token) ? $token[1] : $token;
        }

        return $stripped;
    }

    /**
     * Scan source for forbidden legacy IPAM identifiers.
     *
     * @return list<string>
     */
    public static function scanForbiddenLegacyIpamIdentifiers(string $filename, string $content): array
    {
        $violations = [];

        foreach (self::FORBIDDEN_LEGACY_IPAM_IDENTIFIERS as $identifier) {
            if (str_contains($content, $identifier)) {
                $violations[] = sprintf('%s contains forbidden identifier "%s"', $filename, $identifier);
            }
        }

        return $violations;
    }

    /**
     * Scan source for direct status writes outside App\States.
     *
     * @return list<string>
     */
    public static function scanDirectStatusWrites(string $relativePath, string $content): array
    {
        if (str_starts_with($relativePath, 'States/')) {
            return [];
        }

        $violations = [];

        if (preg_match('/DB::table\(\s*[\'"]vps_plans[\'"]\s*\)[^;]*->update\s*\(/s', $content) === 1) {
            $violations[] = sprintf('%s performs direct DB::table(vps_plans)->update()', $relativePath);
        }

        if (preg_match('/DB::table\(\s*[\'"]vps_plan_versions[\'"]\s*\)[^;]*->update\s*\(/s', $content) === 1) {
            $violations[] = sprintf('%s performs direct DB::table(vps_plan_versions)->update()', $relativePath);
        }

        if (preg_match('/DB::table\(\s*[\'"]vps_plan_changes[\'"]\s*\)[^;]*->update\s*\(/s', $content) === 1) {
            $violations[] = sprintf('%s performs direct DB::table(vps_plan_changes)->update()', $relativePath);
        }

        if (preg_match_all('/->update\(\s*\[[^\]]*[\'"]status[\'"]\s*=>[^\]]*\]/s', $content, $matches) > 0) {
            foreach ($matches[0] as $match) {
                if (! str_contains($match, 'IpAllocationStatus')) {
                    $violations[] = sprintf('%s performs direct ->update([..., status => ...])', $relativePath);
                }
            }
        }

        if (preg_match('/->forceFill\(\s*\[[^\]]*[\'"]status[\'"]\s*=>/s', $content) === 1) {
            $violations[] = sprintf('%s performs direct ->forceFill([..., status => ...])', $relativePath);
        }

        if (str_contains($content, 'VpsPlanChange') || str_contains($content, 'vps_plan_changes')) {
            if (preg_match('/->fill\(\s*\[[^\]]*[\'"]status[\'"]\s*=>/s', $content) === 1) {
                $violations[] = sprintf('%s performs direct ->fill([..., status => ...]) on VpsPlanChange', $relativePath);
            }

            if (preg_match('/\$(?!this\b)[a-zA-Z_][a-zA-Z0-9_]*->status\s*=(?![=>])/s', $content) === 1) {
                $violations[] = sprintf('%s assigns ->status directly on a model outside App\\States', $relativePath);
            }
        }

        return $violations;
    }

    /**
     * Scan source for direct writes/deletes on vps_plan_versions outside the sole writer.
     *
     * @return list<string>
     */
    public static function scanDirectVpsPlanVersionWrites(string $relativePath, string $content): array
    {
        if ($relativePath === 'Services/Vps/VpsPlanVersionService.php') {
            return [];
        }

        $violations = [];

        if (preg_match('/DB::table\(\s*[\'"]vps_plan_versions[\'"]\s*\)[^;]*->(?:insert|update|upsert|delete)\s*\(/s', $content) === 1) {
            $violations[] = sprintf('%s writes/deletes vps_plan_versions directly via DB::table()', $relativePath);
        }

        if (preg_match('/VpsPlanVersion\s*::[^;]*?(?:->update|->delete|::create|::insert|::upsert|::destroy)\s*\(/s', $content) === 1) {
            $violations[] = sprintf('%s writes/deletes VpsPlanVersion directly', $relativePath);
        }

        if (preg_match('/->(?:versions|draftVersion)\(\)[^;]*->(?:create|insert|update|upsert|delete|destroy)\s*\(/s', $content) === 1) {
            $violations[] = sprintf('%s mutates vps_plan_versions via relation outside VpsPlanVersionService', $relativePath);
        }

        return $violations;
    }

    /**
     * Verify that a FQCN resolves to a final readonly concrete class.
     *
     * @return list<string>
     */
    public static function inspectFinalReadonlyClass(string $relative, string $fqcn): array
    {
        if (enum_exists($fqcn) || interface_exists($fqcn) || trait_exists($fqcn) || ! class_exists($fqcn)) {
            return [sprintf('%s (%s) must declare a concrete class', $relative, $fqcn)];
        }

        $reflection = new ReflectionClass($fqcn);
        $violations = [];

        if (! $reflection->isFinal()) {
            $violations[] = sprintf('%s (%s) must be final', $relative, $fqcn);
        }

        if (! $reflection->isReadOnly()) {
            $violations[] = sprintf('%s (%s) must be readonly', $relative, $fqcn);
        }

        return $violations;
    }

    /**
     * Assert that every PHP file in a directory resolves to a final readonly concrete class.
     *
     * @return list<string>
     */
    public static function assertFinalReadonlyClasses(string $directory, string $baseNamespace): array
    {
        $violations = [];

        foreach (self::collectPhpFiles($directory) as $entry) {
            $relative = $entry['relative'];
            $fqcn = $baseNamespace.'\\'.str_replace('/', '\\', substr($relative, 0, -4));

            array_push($violations, ...self::inspectFinalReadonlyClass($relative, $fqcn));
        }

        return $violations;
    }

    /**
     * Scan DTO / ValueObject source for App\States\ references and app()/config() helper calls.
     *
     * @return list<string>
     */
    public static function scanDecoupledStatesAndHelpers(string $label, string $relative, string $content): array
    {
        $ignoredPrecedingTokens = [
            T_OBJECT_OPERATOR,
            T_NULLSAFE_OBJECT_OPERATOR,
            T_DOUBLE_COLON,
            T_FUNCTION,
            T_CONST,
            T_CLASS,
            T_NEW,
        ];

        $tokens = token_get_all($content);
        $significantTokens = [];
        $strippedSource = '';

        foreach ($tokens as $token) {
            if (is_array($token) && ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT)) {
                continue;
            }

            $strippedSource .= is_array($token) ? $token[1] : $token;

            if (is_array($token) && $token[0] === T_WHITESPACE) {
                continue;
            }

            $significantTokens[] = $token;
        }

        $violations = [];

        if (str_contains($strippedSource, 'App\\States\\') || str_contains($strippedSource, 'App\\\\States\\\\')) {
            $violations[] = sprintf('%s/%s references App\\States\\', $label, $relative);
        }

        $tokenCount = count($significantTokens);
        for ($i = 0; $i < $tokenCount; $i++) {
            $token = $significantTokens[$i];
            if (! is_array($token)) {
                continue;
            }

            if ($token[0] !== T_STRING && $token[0] !== T_NAME_FULLY_QUALIFIED) {
                continue;
            }

            $name = ltrim(strtolower($token[1]), '\\');
            if ($name !== 'app' && $name !== 'config') {
                continue;
            }

            $next = $significantTokens[$i + 1] ?? null;
            if ($next !== '(') {
                continue;
            }

            $prev = $significantTokens[$i - 1] ?? null;
            if ($token[0] === T_STRING && is_array($prev) && in_array($prev[0], $ignoredPrecedingTokens, true)) {
                continue;
            }

            $violations[] = sprintf('%s/%s calls %s() helper', $label, $relative, $name);
        }

        return $violations;
    }

    /**
     * Scan an Action source file for domain grouping and HTTP layer decoupling.
     *
     * @return list<string>
     */
    public static function scanActionSource(string $relative, string $content): array
    {
        $violations = [];

        if (! str_contains($relative, '/')) {
            $violations[] = sprintf('Actions/%s must reside inside a domain subdirectory', $relative);
        }

        $stripped = self::stripComments($content);
        if (str_contains($stripped, 'App\\Http\\') || str_contains($stripped, 'App\\\\Http\\\\')) {
            $violations[] = sprintf('Actions/%s references App\\Http\\', $relative);
        }

        return $violations;
    }

    /**
     * Inspect an Action class via reflection for finality and single public handle() method.
     *
     * @return list<string>
     */
    public static function inspectActionClass(string $relative, string $fqcn): array
    {
        if (enum_exists($fqcn) || interface_exists($fqcn) || trait_exists($fqcn) || ! class_exists($fqcn)) {
            return [sprintf('Actions/%s (%s) must declare a concrete class', $relative, $fqcn)];
        }

        return self::inspectActionReflection($relative, new ReflectionClass($fqcn));
    }

    /**
     * @param  ReflectionClass<object>  $reflection
     * @return list<string>
     */
    public static function inspectActionReflection(string $relative, ReflectionClass $reflection): array
    {
        $violations = [];

        if (! $reflection->isFinal()) {
            $violations[] = sprintf('Actions/%s (%s) must be final', $relative, $reflection->getName());
        }

        $publicMethods = array_values(array_filter(
            $reflection->getMethods(ReflectionMethod::IS_PUBLIC),
            static fn (ReflectionMethod $method): bool => $method->getName() !== '__construct',
        ));

        $names = array_map(static fn (ReflectionMethod $method): string => $method->getName(), $publicMethods);
        if ($names !== ['handle']) {
            $violations[] = sprintf(
                'Actions/%s (%s) must expose exactly one public method named handle (found: %s)',
                $relative,
                $reflection->getName(),
                $names === [] ? 'none' : implode(', ', $names),
            );
        }

        return $violations;
    }

    /**
     * Scan a Query source file for domain grouping and absence of writes/dispatch/audit.
     *
     * @return list<string>
     */
    public static function scanQuerySource(string $relative, string $content): array
    {
        $violations = [];

        if (! str_contains($relative, '/')) {
            $violations[] = sprintf('Queries/%s must reside inside a domain subdirectory', $relative);
        }

        $stripped = self::stripComments($content);

        if (preg_match('/->(?:save|create|update|delete|insert|upsert|forceDelete|forceFill)\s*\(/', $stripped) === 1) {
            $violations[] = sprintf('Queries/%s calls an Eloquent/Query write method', $relative);
        }

        if (preg_match('/::(?:create|insert|upsert|destroy)\s*\(/', $stripped) === 1) {
            $violations[] = sprintf('Queries/%s calls a static model write method', $relative);
        }

        if (preg_match('/DB::table\([^;]*->(?:insert|update|upsert|delete)\s*\(/s', $stripped) === 1) {
            $violations[] = sprintf('Queries/%s performs a DB::table() write', $relative);
        }

        if (preg_match('/DB::(?:insert|update|delete|statement|unprepared)\s*\(/', $stripped) === 1) {
            $violations[] = sprintf('Queries/%s performs a direct DB write', $relative);
        }

        if (preg_match('/(?:->|::|\b)dispatch\s*\(/', $stripped) === 1) {
            $violations[] = sprintf('Queries/%s dispatches a job or event', $relative);
        }

        if (str_contains($stripped, 'AuditLogger')) {
            $violations[] = sprintf('Queries/%s references AuditLogger', $relative);
        }

        return $violations;
    }

    /**
     * Validate collaborator file line counts against the maximum limit and shrinking allowlist.
     *
     * @param  list<array{relative: string, lineCount: int}>  $files
     * @param  list<string>  $allowlist
     * @return list<string>
     */
    public static function scanCollaboratorLineCounts(array $files, int $maxLines, array $allowlist): array
    {
        $violations = [];
        $lineCountByRelative = [];

        foreach ($files as $file) {
            $lineCountByRelative[$file['relative']] = $file['lineCount'];
            if ($file['lineCount'] > $maxLines && ! in_array($file['relative'], $allowlist, true)) {
                $violations[] = sprintf(
                    '%s is %d lines (exceeds %d-line collaborator limit and is not in the legacy allowlist)',
                    $file['relative'],
                    $file['lineCount'],
                    $maxLines,
                );
            }
        }

        foreach ($allowlist as $allowed) {
            if (! array_key_exists($allowed, $lineCountByRelative)) {
                $violations[] = sprintf('Oversized collaborator allowlist entry %s no longer exists; remove it from the allowlist', $allowed);

                continue;
            }

            if ($lineCountByRelative[$allowed] <= $maxLines) {
                $violations[] = sprintf(
                    'Oversized collaborator allowlist entry %s is now %d lines (<= %d); remove it from the allowlist',
                    $allowed,
                    $lineCountByRelative[$allowed],
                    $maxLines,
                );
            }
        }

        return $violations;
    }
}
