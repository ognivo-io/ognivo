<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Network;

use App\Support\Network\Exceptions\InvalidIpAddressException;
use App\Support\Network\IpAddress;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class IpAddressTest extends TestCase
{
    public function test_parses_ipv4_and_canonicalizes_ipv6_addresses(): void
    {
        $v4 = IpAddress::fromString(' 192.0.2.10 ');
        $this->assertSame(4, $v4->family());
        $this->assertSame('192.0.2.10', $v4->toString());
        $this->assertSame(4, strlen($v4->packed()));

        $v6 = IpAddress::fromString(' 2001:0DB8:0000:0000:0000:0000:0000:0001 ');
        $this->assertSame(6, $v6->family());
        $this->assertSame('2001:db8::1', $v6->toString());
        $this->assertSame(16, strlen($v6->packed()));

        $v6ZeroRun = IpAddress::fromString('2001:DB8:0:0:1::0:0');
        $this->assertSame('2001:db8:0:0:1::', $v6ZeroRun->toString());
    }

    public function test_from_packed_round_trips_and_rejects_invalid_byte_lengths(): void
    {
        $v4Packed = inet_pton('10.20.30.40');
        $this->assertIsString($v4Packed);
        $v4 = IpAddress::fromPacked($v4Packed);
        $this->assertSame(4, $v4->family());
        $this->assertSame('10.20.30.40', $v4->toString());

        $v6Packed = inet_pton('fd12:3456:789a::42');
        $this->assertIsString($v6Packed);
        $v6 = IpAddress::fromPacked($v6Packed);
        $this->assertSame(6, $v6->family());
        $this->assertSame('fd12:3456:789a::42', $v6->toString());

        $this->expectException(InvalidIpAddressException::class);
        IpAddress::fromPacked("\x01\x02\x03");
    }

    public function test_compare_orders_packed_bytes_and_rejects_cross_family_comparison(): void
    {
        $a = IpAddress::fromString('2001:db8::2');
        $b = IpAddress::fromString('2001:db8::10');
        $c = IpAddress::fromString('2001:0db8:0000:0000:0000:0000:0000:0002');

        $this->assertSame(-1, $a->compare($b));
        $this->assertSame(1, $b->compare($a));
        $this->assertSame(0, $a->compare($c));
        $this->assertTrue($a->equals($c));
        $this->assertFalse($a->equals($b));

        $v4 = IpAddress::fromString('192.0.2.1');
        $this->assertFalse($a->equals($v4));

        $this->expectException(InvalidIpAddressException::class);
        $a->compare($v4);
    }

    public function test_next_and_previous_handle_byte_boundaries_and_overflow_underflow(): void
    {
        $ff = IpAddress::fromString('::ff');
        $this->assertSame('::100', $ff->next()?->toString());
        $this->assertSame('::ff', IpAddress::fromString('::100')->previous()?->toString());

        $v4Boundary = IpAddress::fromString('0.0.0.255');
        $this->assertSame('0.0.1.0', $v4Boundary->next()?->toString());
        $this->assertSame('0.0.0.255', IpAddress::fromString('0.0.1.0')->previous()?->toString());

        $this->assertNull(IpAddress::fromString('ffff:ffff:ffff:ffff:ffff:ffff:ffff:ffff')->next());
        $this->assertNull(IpAddress::fromString('255.255.255.255')->next());
        $this->assertNull(IpAddress::fromString('::')->previous());
        $this->assertNull(IpAddress::fromString('0.0.0.0')->previous());
    }

    public function test_add_and_subtract_offset_work_across_bytes_including_rfc2526_offset(): void
    {
        $last = IpAddress::fromString('2001:db8::ffff:ffff:ffff:ffff');
        $minus128 = $last->subtractOffset(128);
        $this->assertSame('2001:db8::ffff:ffff:ffff:ff7f', $minus128?->toString());
        $this->assertSame('2001:db8::ffff:ffff:ffff:ffff', $minus128?->addOffset(128)?->toString());

        $base = IpAddress::fromString('2001:db8::ff');
        $this->assertSame('2001:db8::1ff', $base->addOffset(256)?->toString());
        $this->assertSame('2001:db8::ff', $base->addOffset(0)?->toString());
        $this->assertSame('2001:db8::fe', $base->addOffset(-1)?->toString());
        $this->assertSame('2001:db8::100', $base->subtractOffset(-1)?->toString());
        $this->assertNull(IpAddress::fromString('::7f')->subtractOffset(128));
        $this->assertNull(IpAddress::fromString('ffff:ffff:ffff:ffff:ffff:ffff:ffff:ff80')->addOffset(128));
    }

    public function test_special_address_classification_for_ipv4_and_ipv6(): void
    {
        // Link-local
        $this->assertTrue(IpAddress::fromString('169.254.0.1')->isLinkLocal());
        $this->assertFalse(IpAddress::fromString('169.253.255.255')->isLinkLocal());
        $this->assertTrue(IpAddress::fromString('fe80::1')->isLinkLocal());
        $this->assertTrue(IpAddress::fromString('febf:ffff::1')->isLinkLocal());
        $this->assertFalse(IpAddress::fromString('fec0::1')->isLinkLocal());

        // Loopback
        $this->assertTrue(IpAddress::fromString('127.0.0.1')->isLoopback());
        $this->assertTrue(IpAddress::fromString('127.255.255.254')->isLoopback());
        $this->assertFalse(IpAddress::fromString('128.0.0.1')->isLoopback());
        $this->assertTrue(IpAddress::fromString('::1')->isLoopback());
        $this->assertFalse(IpAddress::fromString('::2')->isLoopback());

        // Multicast
        $this->assertTrue(IpAddress::fromString('224.0.0.1')->isMulticast());
        $this->assertTrue(IpAddress::fromString('239.255.255.255')->isMulticast());
        $this->assertFalse(IpAddress::fromString('223.255.255.255')->isMulticast());
        $this->assertTrue(IpAddress::fromString('ff02::1')->isMulticast());
        $this->assertFalse(IpAddress::fromString('fe80::1')->isMulticast());

        // Unspecified
        $this->assertTrue(IpAddress::fromString('0.0.0.0')->isUnspecified());
        $this->assertFalse(IpAddress::fromString('0.0.0.1')->isUnspecified());
        $this->assertTrue(IpAddress::fromString('::')->isUnspecified());
        $this->assertFalse(IpAddress::fromString('::1')->isUnspecified());

        // IPv4-mapped IPv6
        $this->assertTrue(IpAddress::fromString('::ffff:192.0.2.1')->isIpv4Mapped());
        $this->assertTrue(IpAddress::fromString('::ffff:0:0')->isIpv4Mapped());
        $this->assertFalse(IpAddress::fromString('2001:db8::1')->isIpv4Mapped());
        $this->assertFalse(IpAddress::fromString('192.0.2.1')->isIpv4Mapped());
    }

    #[DataProvider('invalidIpProvider')]
    public function test_invalid_strings_throw_invalid_ip_address_exception(string $invalid): void
    {
        $this->expectException(InvalidIpAddressException::class);
        IpAddress::fromString($invalid);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function invalidIpProvider(): array
    {
        return [
            'empty' => [''],
            'whitespace' => ['   '],
            'cidr notation' => ['192.0.2.1/24'],
            'ipv6 zone id' => ['fe80::1%eth0'],
            'brackets' => ['[::1]'],
            'garbage' => ['not-an-ip'],
            'out of range v4' => ['256.0.0.1'],
            'double :: in v6' => ['2001::db8::1'],
        ];
    }
}
