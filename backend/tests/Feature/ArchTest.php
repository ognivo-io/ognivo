<?php

declare(strict_types=1);

use Tests\Support\ArchSourceScanner;

test('arch: legacy ip address model does not exist', function () {
    expect(class_exists('App\\Models\\Ip'.'Address'))->toBeFalse();
    expect(class_exists('App\\Http\\Resources\\Ip'.'AddressResource'))->toBeFalse();
    expect(class_exists('Database\\Factories\\Ip'.'AddressFactory'))->toBeFalse();
});

test('arch: forbidden legacy ipam identifiers do not appear in app codebase', function () {
    $violations = [];

    foreach (ArchSourceScanner::collectPhpFiles(app_path()) as $entry) {
        $content = file_get_contents($entry['path']);
        if ($content === false) {
            continue;
        }

        array_push($violations, ...ArchSourceScanner::scanForbiddenLegacyIpamIdentifiers($entry['filename'], $content));
    }

    expect($violations)->toBeEmpty();
});

test('arch: direct status writes are forbidden outside App\\States', function () {
    $violations = [];

    foreach (ArchSourceScanner::collectPhpFiles(app_path()) as $entry) {
        $content = file_get_contents($entry['path']);
        if ($content === false) {
            continue;
        }

        array_push($violations, ...ArchSourceScanner::scanDirectStatusWrites($entry['relative'], $content));
    }

    expect($violations)->toBeEmpty();
});

test('arch: direct writes or deletes on vps_plan_versions are forbidden outside VpsPlanVersionService', function () {
    $violations = [];

    foreach (ArchSourceScanner::collectPhpFiles(app_path()) as $entry) {
        $content = file_get_contents($entry['path']);
        if ($content === false) {
            continue;
        }

        array_push($violations, ...ArchSourceScanner::scanDirectVpsPlanVersionWrites($entry['relative'], $content));
    }

    expect($violations)->toBeEmpty();
});

test('arch: app/DTO contains only domain-grouped final readonly *DTO classes', function () {
    $violations = [];

    foreach (ArchSourceScanner::collectPhpFiles(app_path('DTO')) as $entry) {
        $relative = $entry['relative'];

        if (! str_contains($relative, '/')) {
            $violations[] = sprintf('DTO/%s must reside inside a domain subdirectory', $relative);
        }

        if (! str_ends_with($entry['filename'], 'DTO.php')) {
            $violations[] = sprintf('DTO/%s filename must end with DTO.php', $relative);
        }

        $fqcn = 'App\\DTO\\'.str_replace('/', '\\', substr($relative, 0, -4));
        array_push($violations, ...ArchSourceScanner::inspectFinalReadonlyClass('DTO/'.$relative, $fqcn));
    }

    expect($violations)->toBeEmpty();
});

test('arch: app/Enums contains only native PHP enums', function () {
    $violations = [];

    foreach (ArchSourceScanner::collectPhpFiles(app_path('Enums')) as $entry) {
        $relative = $entry['relative'];
        $fqcn = 'App\\Enums\\'.str_replace('/', '\\', substr($relative, 0, -4));

        if (! enum_exists($fqcn)) {
            $violations[] = sprintf('Enums/%s (%s) must declare a native PHP enum', $relative, $fqcn);
        }
    }

    expect($violations)->toBeEmpty();
});

test('arch: app/ValueObjects and app/Contracts/Data contain only final readonly classes, and app/Contracts root contains only interfaces', function () {
    $violations = array_merge(
        ArchSourceScanner::assertFinalReadonlyClasses(app_path('ValueObjects'), 'App\\ValueObjects'),
        ArchSourceScanner::assertFinalReadonlyClasses(app_path('Contracts/Data'), 'App\\Contracts\\Data'),
    );

    foreach (ArchSourceScanner::collectPhpFiles(app_path('Contracts')) as $entry) {
        $relative = $entry['relative'];

        if (str_starts_with($relative, 'Data/')) {
            continue;
        }

        if (str_contains($relative, '/')) {
            $violations[] = sprintf('Contracts/%s must reside directly in app/Contracts/ or app/Contracts/Data/', $relative);

            continue;
        }

        $fqcn = 'App\\Contracts\\'.substr($relative, 0, -4);
        if (! interface_exists($fqcn)) {
            $violations[] = sprintf('Contracts/%s (%s) must declare a PHP interface', $relative, $fqcn);
        }
    }

    expect($violations)->toBeEmpty();
});

test('arch: DTOs and ValueObjects remain decoupled from state machines and service container helpers', function () {
    $directories = [
        'DTO' => app_path('DTO'),
        'ValueObjects' => app_path('ValueObjects'),
    ];

    $violations = [];

    foreach ($directories as $label => $directory) {
        foreach (ArchSourceScanner::collectPhpFiles($directory) as $entry) {
            $content = file_get_contents($entry['path']);
            if ($content === false) {
                continue;
            }

            array_push($violations, ...ArchSourceScanner::scanDecoupledStatesAndHelpers($label, $entry['relative'], $content));
        }
    }

    expect($violations)->toBeEmpty();
});

test('arch: app/Actions contains only domain-grouped final Actions with handle() and no App\\Http dependency', function () {
    $violations = [];

    foreach (ArchSourceScanner::collectPhpFiles(app_path('Actions')) as $entry) {
        $relative = $entry['relative'];
        $content = file_get_contents($entry['path']);
        if ($content !== false) {
            array_push($violations, ...ArchSourceScanner::scanActionSource($relative, $content));
        }

        $fqcn = 'App\\Actions\\'.str_replace('/', '\\', substr($relative, 0, -4));
        array_push($violations, ...ArchSourceScanner::inspectActionClass($relative, $fqcn));
    }

    expect($violations)->toBeEmpty();
});

test('arch: app/Queries contains only domain-grouped read-only queries', function () {
    $violations = [];

    foreach (ArchSourceScanner::collectPhpFiles(app_path('Queries')) as $entry) {
        $content = file_get_contents($entry['path']);
        if ($content === false) {
            continue;
        }

        array_push($violations, ...ArchSourceScanner::scanQuerySource($entry['relative'], $content));
    }

    expect($violations)->toBeEmpty();
});

test('arch: Services and Support collaborators stay at or below 400 lines with a shrinking legacy allowlist', function () {
    /** @var list<string> $legacyOversizedAllowlist */
    $legacyOversizedAllowlist = [
        'Services/AuthService.php',
        'Services/ConsoleTicketService.php',
        'Services/GuestAccessService.php',
        'Services/HostNodeService.php',
        'Services/HostSelector.php',
        'Services/Hypervisor/CloudConfigComposer.php',
        'Services/Hypervisor/Drivers/AbstractIncusLxdDriver.php',
        'Services/Hypervisor/Drivers/FakeHypervisorDriver.php',
        'Services/Hypervisor/InstanceSpecBuilder.php',
        'Services/Hypervisor/RemoteImageValidatorService.php',
        'Services/Hypervisor/TenantProjectProvisioner.php',
        'Services/IncusTrustService.php',
        'Services/SystemOverviewService.php',
        'Services/UserService.php',
        'Services/VmLifecycleService.php',
        'Services/VmReconciliationService.php',
        'Services/VmSnapshotService.php',
        'Services/Vps/VpsPlanChangeService.php',
        'Services/Vps/VpsPlanService.php',
        'Services/Vps/VpsPlanVersionService.php',
    ];

    $files = [];
    foreach (['Services', 'Support'] as $subdir) {
        foreach (ArchSourceScanner::collectPhpFiles(app_path($subdir)) as $entry) {
            $lines = file($entry['path']);
            $files[] = [
                'relative' => $subdir.'/'.$entry['relative'],
                'lineCount' => $lines === false ? 0 : count($lines),
            ];
        }
    }

    $violations = ArchSourceScanner::scanCollaboratorLineCounts($files, 400, $legacyOversizedAllowlist);

    expect($violations)->toBeEmpty();
});

test('arch: legacy MySQL metrics tables and rollup/partition classes do not exist in app codebase', function () {
    $forbidden = [
        'vm_metric_samples',
        'vm_metric_rollups_5m',
        'vm_metric_rollups_1h',
        'vm_metric_totals',
        'MetricsPartitionManager',
        'VmMetricsRollupService',
    ];

    $violations = [];
    foreach (ArchSourceScanner::collectPhpFiles(app_path()) as $entry) {
        $content = file_get_contents($entry['path']);
        if ($content === false) {
            continue;
        }

        foreach ($forbidden as $identifier) {
            if (str_contains($content, $identifier)) {
                $violations[] = sprintf('%s references forbidden legacy metrics identifier "%s"', $entry['relative'], $identifier);
            }
        }
    }

    expect($violations)->toBeEmpty();
});
