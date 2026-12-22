<?php

declare(strict_types=1);

use App\Models\SystemSetting;
use App\Services\TwoFactor\SmtpAvailabilityChecker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

test('smtp availability checker rejects log mailer when db smtp host is empty', function () {
    config([
        'mail.default' => 'log',
        'mail.mailers.smtp.host' => '',
    ]);

    expect(app(SmtpAvailabilityChecker::class)->isConfigured())->toBeFalse();
});

test('smtp availability checker accepts env smtp mailer when host is set and db override is empty', function () {
    config([
        'mail.default' => 'smtp',
        'mail.mailers.smtp.host' => 'smtp.example.test',
    ]);

    expect(app(SmtpAvailabilityChecker::class)->isConfigured())->toBeTrue();
});

test('smtp availability checker respects db smtp_settings enabled flag', function () {
    config(['mail.default' => 'smtp', 'mail.mailers.smtp.host' => 'env.example.test']);

    SystemSetting::updateOrCreate(
        ['key' => 'smtp_settings'],
        ['value' => ['enabled' => false, 'host' => 'db.example.test', 'port' => 587]],
    );
    expect(app(SmtpAvailabilityChecker::class)->isConfigured())->toBeFalse();

    SystemSetting::updateOrCreate(
        ['key' => 'smtp_settings'],
        ['value' => ['enabled' => true, 'host' => 'db.example.test', 'port' => 587]],
    );
    expect(app(SmtpAvailabilityChecker::class)->isConfigured())->toBeTrue();
});
