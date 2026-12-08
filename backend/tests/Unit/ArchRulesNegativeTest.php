<?php

declare(strict_types=1);

use Tests\Support\ArchSourceScanner;

test('negative: legacy ipam identifier scanner flags forbidden identifiers', function (): void {
    $bad = "<?php\n\$x = ['is_'.'floating' => true];";
    // Direct literal in scanned code:
    $snippet = str_replace('__ID__', 'is_'.'floating', "<?php\n\$row['__ID__'] = 1;");

    $violations = ArchSourceScanner::scanForbiddenLegacyIpamIdentifiers('Foo.php', $snippet);

    expect($violations)->not->toBeEmpty();
});

test('negative: direct status write scanner flags ->update([status => ...]) outside States', function (): void {
    $snippet = "<?php\nVirtualMachine::where('id', 1)->update(['status' => 'running']);";

    $violations = ArchSourceScanner::scanDirectStatusWrites('Services/BadService.php', $snippet);

    expect($violations)->not->toBeEmpty();
    expect(ArchSourceScanner::scanDirectStatusWrites('States/Vm/Running.php', $snippet))->toBeEmpty();
});

test('negative: direct vps_plan_versions write scanner flags writes outside VpsPlanVersionService', function (): void {
    $snippet = "<?php\nVpsPlanVersion::where('id', 1)->delete();";

    $violations = ArchSourceScanner::scanDirectVpsPlanVersionWrites('Services/OtherService.php', $snippet);

    expect($violations)->not->toBeEmpty();
    expect(ArchSourceScanner::scanDirectVpsPlanVersionWrites('Services/Vps/VpsPlanVersionService.php', $snippet))->toBeEmpty();
});

test('negative: DTO/ValueObject decoupling scanner flags App\\States\\ and app()/config() calls', function (): void {
    $snippet = "<?php\n\$state = App\\States\\Vm\\Running::class;\n\$x = app('foo');\n\$y = config('app.name');";

    $violations = ArchSourceScanner::scanDecoupledStatesAndHelpers('DTO', 'Vm/BadDTO.php', $snippet);

    expect($violations)->toHaveCount(3);
});

test('negative: Action source and reflection scanners flag non-final, multi-method, and App\\Http dependencies', function (): void {
    $badSource = "<?php\nuse App\\Http\\Requests\\FooRequest;";
    $sourceViolations = ArchSourceScanner::scanActionSource('RootAction.php', $badSource);

    expect($sourceViolations)->toHaveCount(2);

    $nonFinal = new class
    {
        public function handle(): void {}

        public function extra(): void {}
    };

    $reflectionViolations = ArchSourceScanner::inspectActionReflection('Vm/BadAction.php', new ReflectionClass($nonFinal));

    expect($reflectionViolations)->toHaveCount(2);
});

test('negative: Query scanner flags Eloquent writes, DB writes, dispatches, and AuditLogger', function (): void {
    $snippet = <<<'PHP'
<?php
$vm->save();
User::create([]);
DB::table('hosts')->update(['is_active' => false]);
SomeJob::dispatch(1);
app(AuditLogger::class);
PHP;

    $violations = ArchSourceScanner::scanQuerySource('RootQuery.php', $snippet);

    expect($violations)->toHaveCount(6);
});

test('negative: Collaborator line count scanner flags files over 400 lines and stale allowlist entries', function (): void {
    $files = [
        ['relative' => 'Services/TooBigService.php', 'lineCount' => 401],
        ['relative' => 'Services/NowSmallService.php', 'lineCount' => 250],
    ];

    $violations = ArchSourceScanner::scanCollaboratorLineCounts(
        $files,
        400,
        ['Services/NowSmallService.php', 'Services/DeletedService.php'],
    );

    expect($violations)->toHaveCount(3);
});
