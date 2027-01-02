<?php

declare(strict_types=1);

use App\Support\Security\WebhookUrlGuard;
use Tests\TestCase;

uses(TestCase::class);

afterEach(function (): void {
    WebhookUrlGuard::resolveUsing(null);
    config([
        'webhooks.allow_private_endpoints' => false,
        'webhooks.allowed_private_hosts' => [],
    ]);
});

it('defaults webhooks.allow_private_endpoints to false when env is unset', function (): void {
    $prevGetenv = getenv('WEBHOOK_ALLOW_PRIVATE_ENDPOINTS');
    $hadEnv = array_key_exists('WEBHOOK_ALLOW_PRIVATE_ENDPOINTS', $_ENV);
    $prevEnv = $_ENV['WEBHOOK_ALLOW_PRIVATE_ENDPOINTS'] ?? null;
    $hadServer = array_key_exists('WEBHOOK_ALLOW_PRIVATE_ENDPOINTS', $_SERVER);
    $prevServer = $_SERVER['WEBHOOK_ALLOW_PRIVATE_ENDPOINTS'] ?? null;

    putenv('WEBHOOK_ALLOW_PRIVATE_ENDPOINTS');
    unset($_ENV['WEBHOOK_ALLOW_PRIVATE_ENDPOINTS'], $_SERVER['WEBHOOK_ALLOW_PRIVATE_ENDPOINTS']);

    try {
        $config = require base_path('config/webhooks.php');

        expect($config['allow_private_endpoints'])->toBeFalse()
            ->and($config['allowed_private_hosts'])->toBeArray();
    } finally {
        if ($prevGetenv !== false) {
            putenv("WEBHOOK_ALLOW_PRIVATE_ENDPOINTS={$prevGetenv}");
        }
        if ($hadEnv) {
            $_ENV['WEBHOOK_ALLOW_PRIVATE_ENDPOINTS'] = $prevEnv;
        }
        if ($hadServer) {
            $_SERVER['WEBHOOK_ALLOW_PRIVATE_ENDPOINTS'] = $prevServer;
        }
    }
});

it('blocks private, loopback, link-local, metadata, CGNAT, and reserved IPv4 addresses', function (string $ip): void {
    config(['webhooks.allow_private_endpoints' => false]);

    expect(WebhookUrlGuard::isDisallowedIp($ip))->toBeTrue()
        ->and(WebhookUrlGuard::isAllowed("https://{$ip}/hook"))->toBeFalse();
})->with([
    'this network' => '0.0.0.0',
    'RFC 1918 10/8' => '10.0.0.1',
    'CGNAT 100.64/10' => '100.64.0.1',
    'loopback' => '127.0.0.1',
    'loopback alt' => '127.12.34.56',
    'cloud metadata' => '169.254.169.254',
    'RFC 1918 172.16/12' => '172.16.0.1',
    'RFC 1918 192.168/16' => '192.168.1.10',
    'benchmark 198.18/15' => '198.18.0.1',
    'TEST-NET-2' => '198.51.100.5',
    'multicast' => '224.0.0.1',
    'reserved 240/4' => '240.0.0.1',
    'broadcast' => '255.255.255.255',
]);

it('blocks loopback, ULA, link-local, multicast, NAT64, 6to4, and IPv4-mapped IPv6 addresses', function (string $ip): void {
    config(['webhooks.allow_private_endpoints' => false]);

    expect(WebhookUrlGuard::isDisallowedIp($ip))->toBeTrue()
        ->and(WebhookUrlGuard::isAllowed("https://[{$ip}]/hook"))->toBeFalse();
})->with([
    'unspecified' => '::',
    'loopback' => '::1',
    'IPv4-mapped loopback' => '::ffff:127.0.0.1',
    'IPv4-mapped metadata' => '::ffff:169.254.169.254',
    'IPv4-mapped RFC 1918' => '::ffff:10.0.0.1',
    'IPv4-mapped hex loopback' => '::ffff:7f00:1',
    'NAT64 well-known' => '64:ff9b::10.0.0.1',
    '6to4 loopback' => '2002:7f00:1::1',
    'documentation' => '2001:db8::1',
    'ULA fc00::/7' => 'fd12:3456:789a::1',
    'link-local' => 'fe80::1',
    'multicast' => 'ff02::1',
]);

it('allows public IPv4 and IPv6 addresses', function (string $ip, string $url): void {
    config(['webhooks.allow_private_endpoints' => false]);

    expect(WebhookUrlGuard::isDisallowedIp($ip))->toBeFalse()
        ->and(WebhookUrlGuard::isAllowed($url))->toBeTrue();
})->with([
    'public IPv4' => ['93.184.216.34', 'https://93.184.216.34/hook'],
    'public IPv4 Cloudflare' => ['1.1.1.1', 'https://1.1.1.1/hook'],
    'public IPv6' => ['2606:2800:220:1:248:1893:25c8:1946', 'https://[2606:2800:220:1:248:1893:25c8:1946]/hook'],
]);

it('blocks reserved hostnames including trailing dots and embedded credentials', function (string $url): void {
    config(['webhooks.allow_private_endpoints' => false]);

    expect(WebhookUrlGuard::isAllowed($url))->toBeFalse();
})->with([
    'localhost' => 'https://localhost/hook',
    'localhost trailing dot' => 'https://localhost./hook',
    'subdomain localhost' => 'https://api.localhost/hook',
    'dot local' => 'https://billing.local/hook',
    'dot internal trailing dot' => 'https://reverb.internal./hook',
    'dot home.arpa' => 'https://router.home.arpa/hook',
    'embedded userinfo' => 'https://public.example.com@127.0.0.1/hook',
    'embedded user pass' => 'https://user:pass@93.184.216.34/hook',
]);

it('blocks mixed DNS answers when any resolved IP is private or mapped IPv6', function (array $ips): void {
    config(['webhooks.allow_private_endpoints' => false]);
    WebhookUrlGuard::resolveUsing(static fn (string $host): array => $ips);

    expect(WebhookUrlGuard::isAllowed('https://mixed.example.com/hook'))->toBeFalse();

    $delivery = WebhookUrlGuard::resolveForDelivery('https://mixed.example.com/hook');
    expect($delivery['ok'])->toBeFalse();
})->with([
    'public IPv4 + loopback IPv4' => [['93.184.216.34', '127.0.0.1']],
    'public IPv4 + metadata IPv4' => [['93.184.216.34', '169.254.169.254']],
    'public IPv4 + mapped IPv6 loopback' => [['93.184.216.34', '::ffff:127.0.0.1']],
    'public IPv6 + ULA IPv6' => [['2606:2800:220:1:248:1893:25c8:1946', 'fd00::1']],
]);

it('fails closed at delivery time when DNS returns no addresses', function (): void {
    config(['webhooks.allow_private_endpoints' => false]);
    WebhookUrlGuard::resolveUsing(static fn (string $host): array => []);

    $delivery = WebhookUrlGuard::resolveForDelivery('https://unresolvable.example.com/hook');

    expect($delivery['ok'])->toBeFalse()
        ->and($delivery['error'])->toContain('could not be resolved');
});

it('permits targeted private receivers via allowed_private_hosts without opening other private ranges', function (): void {
    config([
        'webhooks.allow_private_endpoints' => false,
        'webhooks.allowed_private_hosts' => ['billing.lan', '10.20.0.5', '172.18.0.0/16'],
    ]);

    WebhookUrlGuard::resolveUsing(static fn (string $host): array => match ($host) {
        'billing.lan' => ['10.20.0.10'],
        'docker-billing' => ['172.18.0.42'],
        'other-internal' => ['10.99.0.1'],
        default => [],
    });

    expect(WebhookUrlGuard::isAllowed('http://billing.lan/webhook'))->toBeTrue()
        ->and(WebhookUrlGuard::classifyPrivateAccess('http://billing.lan/webhook'))->toBe('private_allowlist')
        ->and(WebhookUrlGuard::isAllowed('http://10.20.0.5:8080/webhook'))->toBeTrue()
        ->and(WebhookUrlGuard::isAllowed('http://docker-billing/webhook'))->toBeTrue()
        ->and(WebhookUrlGuard::isAllowed('http://other-internal/webhook'))->toBeFalse()
        ->and(WebhookUrlGuard::isAllowed('http://169.254.169.254/latest/meta-data'))->toBeFalse()
        ->and(WebhookUrlGuard::isAllowed('http://127.0.0.1/hook'))->toBeFalse();
});

it('validates allowed_private_hosts syntax and rejects wildcards', function (): void {
    expect(WebhookUrlGuard::isValidAllowlistEntry('billing.lan'))->toBeTrue()
        ->and(WebhookUrlGuard::isValidAllowlistEntry('10.20.0.5'))->toBeTrue()
        ->and(WebhookUrlGuard::isValidAllowlistEntry('172.18.0.0/16'))->toBeTrue()
        ->and(WebhookUrlGuard::isValidAllowlistEntry('fd00::/8'))->toBeTrue()
        ->and(WebhookUrlGuard::isValidAllowlistEntry('*'))->toBeFalse()
        ->and(WebhookUrlGuard::isValidAllowlistEntry('*.lan'))->toBeFalse()
        ->and(WebhookUrlGuard::isValidAllowlistEntry('10.0.0.0/33'))->toBeFalse()
        ->and(WebhookUrlGuard::isValidAllowlistEntry(''))->toBeFalse();
});
