<?php

declare(strict_types=1);

/**
 * Guard against growth in PHPStan and Psalm baseline suppressions compared to the base branch/commit.
 */
$backendDir = dirname(__DIR__);
$repoDir = dirname($backendDir);

$countPhpstan = static function (string $content): int {
    if (preg_match_all('/^\s*count:\s*(\d+)\s*$/m', $content, $matches) === false) {
        return 0;
    }

    $total = 0;
    foreach ($matches[1] as $count) {
        $total += (int) $count;
    }

    return $total;
};

$countPsalm = static function (string $content): int {
    $count = preg_match_all('/<code>/', $content);

    return $count === false ? 0 : $count;
};

$runGit = static function (string $args) use ($repoDir): ?string {
    $cmd = sprintf('git -C %s -c safe.directory=%s %s 2>/dev/null', escapeshellarg($repoDir), escapeshellarg($repoDir), $args);
    $output = [];
    $code = 0;
    exec($cmd, $output, $code);

    if ($code !== 0) {
        return null;
    }

    return implode("\n", $output);
};

$resolveBaseRef = static function () use ($runGit): ?string {
    $prBase = getenv('GITHUB_BASE_REF');
    if (is_string($prBase) && $prBase !== '') {
        $candidate = 'origin/'.$prBase;
        if ($runGit('rev-parse --verify '.escapeshellarg($candidate)) !== null) {
            return $candidate;
        }
        if ($runGit('rev-parse --verify '.escapeshellarg($prBase)) !== null) {
            return $prBase;
        }
    }

    $beforeSha = getenv('GITHUB_EVENT_BEFORE');
    if (is_string($beforeSha) && $beforeSha !== '' && preg_match('/^0+$/', $beforeSha) !== 1) {
        if ($runGit('rev-parse --verify '.escapeshellarg($beforeSha)) !== null) {
            return $beforeSha;
        }
    }

    if ($runGit('rev-parse --verify HEAD~1') !== null) {
        return 'HEAD~1';
    }

    if ($runGit('rev-parse --verify HEAD') !== null) {
        return 'HEAD';
    }

    return null;
};

$currentPhpstanPath = $backendDir.'/phpstan-baseline.neon';
$currentPsalmPath = $backendDir.'/psalm-baseline.xml';

$currentPhpstanContent = is_file($currentPhpstanPath) ? (string) file_get_contents($currentPhpstanPath) : '';
$currentPsalmContent = is_file($currentPsalmPath) ? (string) file_get_contents($currentPsalmPath) : '';

$currentPhpstan = $countPhpstan($currentPhpstanContent);
$currentPsalm = $countPsalm($currentPsalmContent);

$baseRef = $resolveBaseRef();
if ($baseRef === null) {
    echo sprintf("Baseline check (no git base ref): PHPStan=%d, Psalm=%d\n", $currentPhpstan, $currentPsalm);
    exit(0);
}

$basePhpstanContent = $runGit('show '.escapeshellarg($baseRef.':backend/phpstan-baseline.neon')) ?? '';
$basePsalmContent = $runGit('show '.escapeshellarg($baseRef.':backend/psalm-baseline.xml')) ?? '';

$basePhpstan = $countPhpstan($basePhpstanContent);
$basePsalm = $countPsalm($basePsalmContent);

echo sprintf(
    "Baseline check against %s: PHPStan %d -> %d, Psalm %d -> %d\n",
    $baseRef,
    $basePhpstan,
    $currentPhpstan,
    $basePsalm,
    $currentPsalm,
);

$failed = false;

if ($currentPhpstan > $basePhpstan) {
    fwrite(STDERR, sprintf("ERROR: phpstan-baseline.neon grew from %d to %d suppressed occurrences.\n", $basePhpstan, $currentPhpstan));
    $failed = true;
}

if ($currentPsalm > $basePsalm) {
    fwrite(STDERR, sprintf("ERROR: psalm-baseline.xml grew from %d to %d suppressed occurrences.\n", $basePsalm, $currentPsalm));
    $failed = true;
}

exit($failed ? 1 : 0);
