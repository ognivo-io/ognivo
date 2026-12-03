<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Network;

use App\Support\Network\Cidr;
use App\Support\Network\Exceptions\InvalidCidrException;
use App\Support\Network\IpAddress;
use App\Support\Network\NetworkConstants;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CidrTest extends TestCase
{
    public function test_parses_ipv4_and_ipv6_cidrs_and_normalizes_host_bits(): void
    {
        $v4 = Cidr::fromString(' 192.168.1.42/24 ');
        $this->assertSame(4, $v4->family());
        $this->assertSame(24, $v4->prefix());
        $this->assertSame(8, $v4->hostBits());
        $this->assertSame('192.168.1.0', $v4->network()->toString());
        $this->assertSame('192.168.1.0', $v4->first()->toString());
        $this->assertSame('192.168.1.255', $v4->last()->toString());
        $this->assertSame('192.168.1.0/24', $v4->toString());

        $v6 = Cidr::fromString('2001:0DB8:0000:0000:0000:0000:0000:0042/64');
        $this->assertSame(6, $v6->family());
        $this->assertSame(64, $v6->prefix());
        $this->assertSame(64, $v6->hostBits());
        $this->assertSame('2001:db8::', $v6->network()->toString());
        $this->assertSame('2001:db8::ffff:ffff:ffff:ffff', $v6->last()->toString());
        $this->assertSame('2001:db8::/64', $v6->toString());

        $nonByteAligned = Cidr::fromString('fe80:1234::1/10');
        $this->assertSame('fe80::', $nonByteAligned->network()->toString());
        $this->assertSame('febf:ffff:ffff:ffff:ffff:ffff:ffff:ffff', $nonByteAligned->last()->toString());
    }

    public function test_contains_checks_boundaries_and_is_false_across_families(): void
    {
        $v6 = Cidr::fromString('2001:db8:1::/64');
        $this->assertTrue($v6->contains(IpAddress::fromString('2001:db8:1::')));
        $this->assertTrue($v6->contains(IpAddress::fromString('2001:db8:1::1234')));
        $this->assertTrue($v6->contains(IpAddress::fromString('2001:db8:1::ffff:ffff:ffff:ffff')));
        $this->assertFalse($v6->contains(IpAddress::fromString('2001:db8:2::1')));
        $this->assertFalse($v6->contains(IpAddress::fromString('192.0.2.1')));

        $v4 = Cidr::fromString('192.0.2.0/24');
        $this->assertTrue($v4->contains(IpAddress::fromString('192.0.2.10')));
        $this->assertFalse($v4->contains(IpAddress::fromString('2001:db8::1')));
    }

    public function test_overlaps_works_within_family_and_returns_false_across_families(): void
    {
        $a = Cidr::fromString('2001:db8::/48');
        $b = Cidr::fromString('2001:db8:0:abcd::/64');
        $c = Cidr::fromString('2001:db8:1::/48');
        $v4 = Cidr::fromString('192.0.2.0/24');

        $this->assertTrue($a->overlaps($b));
        $this->assertTrue($b->overlaps($a));
        $this->assertFalse($a->overlaps($c));
        $this->assertFalse($a->overlaps($v4));
        $this->assertFalse($v4->overlaps($a));
    }

    public function test_capacity_capped_handles_small_and_large_prefixes_without_overflow(): void
    {
        $this->assertSame(
            ['value' => NetworkConstants::JS_SAFE_MAX_INT, 'capped' => true],
            Cidr::fromString('2001:db8::/48')->capacityCapped(),
        );
        $this->assertSame(
            ['value' => NetworkConstants::JS_SAFE_MAX_INT, 'capped' => true],
            Cidr::fromString('2001:db8::/64')->capacityCapped(),
        );
        // 2^53 > JS_SAFE_MAX_INT
        $this->assertSame(
            ['value' => NetworkConstants::JS_SAFE_MAX_INT, 'capped' => true],
            Cidr::fromString('2001:db8::/75')->capacityCapped(),
        );
        // 2^52 <= JS_SAFE_MAX_INT
        $this->assertSame(
            ['value' => 4503599627370496, 'capped' => false],
            Cidr::fromString('2001:db8::/76')->capacityCapped(),
        );
        $this->assertSame(
            ['value' => 2, 'capped' => false],
            Cidr::fromString('2001:db8::/127')->capacityCapped(),
        );
        $this->assertSame(
            ['value' => 1, 'capped' => false],
            Cidr::fromString('2001:db8::1/128')->capacityCapped(),
        );
        $this->assertSame(
            ['value' => 256, 'capped' => false],
            Cidr::fromString('192.0.2.0/24')->capacityCapped(),
        );
        $this->assertSame(
            ['value' => 100, 'capped' => true],
            Cidr::fromString('192.0.2.0/24')->capacityCapped(100),
        );
    }

    public function test_range_count_capped_computes_exact_and_capped_counts(): void
    {
        $countSmall = Cidr::rangeCountCapped(
            IpAddress::fromString('2001:db8::ff'),
            IpAddress::fromString('2001:db8::105'),
        );
        $this->assertSame(['value' => 7, 'capped' => false], $countSmall);

        $usable64 = Cidr::fromString('2001:db8::/64')->defaultUsableRange();
        $count64 = Cidr::rangeCountCapped($usable64['first'], $usable64['last']);
        $this->assertSame(['value' => NetworkConstants::JS_SAFE_MAX_INT, 'capped' => true], $count64);

        $this->expectException(InvalidCidrException::class);
        Cidr::rangeCountCapped(
            IpAddress::fromString('2001:db8::10'),
            IpAddress::fromString('2001:db8::1'),
        );
    }

    public function test_default_usable_range_policy_for_ipv4_and_ipv6(): void
    {
        // IPv4
        $v4_24 = Cidr::fromString('192.0.2.0/24')->defaultUsableRange();
        $this->assertSame('192.0.2.1', $v4_24['first']->toString());
        $this->assertSame('192.0.2.254', $v4_24['last']->toString());

        $v4_31 = Cidr::fromString('192.0.2.0/31')->defaultUsableRange();
        $this->assertSame('192.0.2.0', $v4_31['first']->toString());
        $this->assertSame('192.0.2.1', $v4_31['last']->toString());

        $v4_32 = Cidr::fromString('192.0.2.5/32')->defaultUsableRange();
        $this->assertSame('192.0.2.5', $v4_32['first']->toString());
        $this->assertSame('192.0.2.5', $v4_32['last']->toString());

        // IPv6 /48 & /64 -> [network + 1, last - 128] (RFC 2526)
        $v6_48 = Cidr::fromString('2001:db8::/48')->defaultUsableRange();
        $this->assertSame('2001:db8::1', $v6_48['first']->toString());
        $this->assertSame('2001:db8:0:ffff:ffff:ffff:ffff:ff7f', $v6_48['last']->toString());

        $v6_64 = Cidr::fromString('2001:db8::/64')->defaultUsableRange();
        $this->assertSame('2001:db8::1', $v6_64['first']->toString());
        $this->assertSame('2001:db8::ffff:ffff:ffff:ff7f', $v6_64['last']->toString());

        // IPv6 /65 - /126 -> [network + 1, last]
        $v6_65 = Cidr::fromString('2001:db8::/65')->defaultUsableRange();
        $this->assertSame('2001:db8::1', $v6_65['first']->toString());
        $this->assertSame('2001:db8::7fff:ffff:ffff:ffff', $v6_65['last']->toString());

        $v6_126 = Cidr::fromString('2001:db8::/126')->defaultUsableRange();
        $this->assertSame('2001:db8::1', $v6_126['first']->toString());
        $this->assertSame('2001:db8::3', $v6_126['last']->toString());

        // IPv6 /127 (RFC 6164) -> [network, last]
        $v6_127 = Cidr::fromString('2001:db8::/127')->defaultUsableRange();
        $this->assertSame('2001:db8::', $v6_127['first']->toString());
        $this->assertSame('2001:db8::1', $v6_127['last']->toString());

        // IPv6 /128 -> [network, network]
        $v6_128 = Cidr::fromString('2001:db8::5/128')->defaultUsableRange();
        $this->assertSame('2001:db8::5', $v6_128['first']->toString());
        $this->assertSame('2001:db8::5', $v6_128['last']->toString());
    }

    #[DataProvider('invalidCidrProvider')]
    public function test_invalid_cidrs_throw_invalid_cidr_exception(string $invalid): void
    {
        $this->expectException(InvalidCidrException::class);
        Cidr::fromString($invalid);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function invalidCidrProvider(): array
    {
        return [
            'empty' => [''],
            'no prefix' => ['2001:db8::1'],
            'empty prefix' => ['2001:db8::/'],
            'negative prefix' => ['192.0.2.0/-1'],
            'non-numeric prefix' => ['2001:db8::/abc'],
            'v4 prefix > 32' => ['192.0.2.0/33'],
            'v6 prefix > 128' => ['2001:db8::/129'],
            'invalid ip' => ['invalid/24'],
            'extra slash' => ['192.0.2.0/24/1'],
        ];
    }
}
