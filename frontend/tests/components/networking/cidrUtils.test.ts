import { describe, it } from "node:test";
import assert from "node:assert/strict";
import {
  calculateIpv6UsableRange,
  calculateUsableRange,
  canonicalizeIpv6,
  formatIpv6FromBigInt,
  isForbiddenIpv6,
  isForbiddenIpv6Cidr,
  isIpv6LinkLocal,
  isValidIpAddress,
  parseCidrPrefix,
  parseCidrRange,
  parseIpv4ToNum,
  parseIpv6CidrRange,
  parseIpv6ToBigInt,
  validateGatewayField,
} from "../../../src/components/networking/cidrUtils.ts";

const tKey = (key: string): string => key;

describe("cidrUtils - IPv6 BigInt & CIDR helpers", () => {
  it("parses compressed, expanded, and IPv4-embedded IPv6 addresses into 128-bit BigInt", () => {
    assert.equal(parseIpv6ToBigInt("::"), BigInt(0));
    assert.equal(parseIpv6ToBigInt("::1"), BigInt(1));
    assert.equal(
      parseIpv6ToBigInt("2001:0db8:0000:0000:0000:0000:0000:0001"),
      parseIpv6ToBigInt("2001:db8::1")
    );
    assert.equal(
      parseIpv6ToBigInt("ffff:ffff:ffff:ffff:ffff:ffff:ffff:ffff"),
      (BigInt(1) << BigInt(128)) - BigInt(1)
    );
    // Preserves precision far beyond Number.MAX_SAFE_INTEGER (2^53 - 1)
    const high = parseIpv6ToBigInt("2001:db8:1234:5678::1");
    const next = parseIpv6ToBigInt("2001:db8:1234:5678::2");
    assert.ok(high !== null && next !== null);
    assert.equal(next - high, BigInt(1));

    // Embedded IPv4
    assert.equal(
      parseIpv6ToBigInt("::ffff:192.0.2.1"),
      parseIpv6ToBigInt("::ffff:c000:0201")
    );
    assert.equal(
      parseIpv6ToBigInt("64:ff9b::192.0.2.33"),
      parseIpv6ToBigInt("64:ff9b::c000:221")
    );
  });

  it("rejects malformed IPv6 inputs", () => {
    const invalidInputs = [
      "",
      "   ",
      "2001:db8::1::2",
      "2001:db8:::1",
      "2001:db8:1:2:3:4:5:6:7",
      "2001:db8:1:2:3:4:5::6", // 8 present groups with ::
      "2001:db8::gggg",
      "fe80::1%eth0",
      "2001:db8::/64",
      "[2001:db8::1]",
      "192.168.1.1",
      "::ffff:999.0.0.1",
      "1:2::3:",
      ":1::2",
    ];
    for (const input of invalidInputs) {
      assert.equal(parseIpv6ToBigInt(input), null, `Expected null for invalid IPv6: ${input}`);
    }
  });

  it("canonicalizes IPv6 addresses per RFC 5952", () => {
    assert.equal(canonicalizeIpv6("0000:0000:0000:0000:0000:0000:0000:0000"), "::");
    assert.equal(canonicalizeIpv6("0:0:0:0:0:0:0:1"), "::1");
    assert.equal(canonicalizeIpv6("2001:0DB8:0000:0000:0000:0000:0000:0001"), "2001:db8::1");
    // Single zero group must NOT be compressed to ::
    assert.equal(canonicalizeIpv6("2001:db8:0:1:1:1:1:1"), "2001:db8:0:1:1:1:1:1");
    // Tie-break on longest run of zeros chooses the leftmost run
    assert.equal(canonicalizeIpv6("2001:0:0:1:0:0:0:1"), "2001:0:0:1::1");
    assert.equal(canonicalizeIpv6("2001:db8:0:0:1:0:0:1"), "2001:db8::1:0:0:1");
    assert.equal(formatIpv6FromBigInt(BigInt(1)), "::1");
  });

  it("parses IPv6 CIDRs (/48 to /128) and normalizes host bits", () => {
    assert.equal(parseIpv6CidrRange("2001:db8::/47"), null);
    assert.equal(parseIpv6CidrRange("2001:db8::/129"), null);
    assert.equal(parseIpv6CidrRange("192.168.1.0/24"), null);

    const range64 = parseIpv6CidrRange("2001:0db8:0001:0000:1234::5/64");
    assert.ok(range64 !== null);
    assert.equal(range64.prefix, 64);
    assert.equal(range64.canonicalCidr, "2001:db8:1::/64");
    assert.equal(formatIpv6FromBigInt(range64.network), "2001:db8:1::");
    assert.equal(formatIpv6FromBigInt(range64.last), "2001:db8:1:0:ffff:ffff:ffff:ffff");

    assert.equal(parseCidrPrefix("2001:db8::/64"), 64);
    assert.equal(parseCidrPrefix("2001:db8::/64", 6), 64);
    assert.equal(parseCidrPrefix("2001:db8::/64", 4), null);
  });

  it("computes IPv6 usable ranges for /48, /64 (RFC 2526), /96, /127 (RFC 6164), and /128", () => {
    // /48 routed & bridged (top 128 reserved per RFC 2526)
    assert.deepEqual(calculateIpv6UsableRange("2001:db8::/48", "routed"), {
      gateway: "",
      first: "2001:db8::1",
      last: "2001:db8:0:ffff:ffff:ffff:ffff:ff7f",
    });
    assert.deepEqual(calculateIpv6UsableRange("2001:db8::/48", "bridged"), {
      gateway: "2001:db8::1",
      first: "2001:db8::1",
      last: "2001:db8:0:ffff:ffff:ffff:ffff:ff7f",
    });

    // /64 routed & bridged (top 128 reserved per RFC 2526)
    assert.deepEqual(calculateUsableRange("2001:db8:100::/64", "routed", 6), {
      gateway: "",
      first: "2001:db8:100::1",
      last: "2001:db8:100:0:ffff:ffff:ffff:ff7f",
    });
    assert.deepEqual(calculateUsableRange("2001:db8:100::/64", "macvlan", 6), {
      gateway: "2001:db8:100::1",
      first: "2001:db8:100::1",
      last: "2001:db8:100:0:ffff:ffff:ffff:ff7f",
    });

    // /65-/126: network+1 .. last (no broadcast, no RFC 2526 reservation)
    assert.deepEqual(calculateUsableRange("2001:db8:100::/120", "routed", 6), {
      gateway: "",
      first: "2001:db8:100::1",
      last: "2001:db8:100::ff",
    });

    // /127 (RFC 6164): both addresses usable, gateway empty
    assert.deepEqual(calculateUsableRange("2001:db8:100::2/127", "routed", 6), {
      gateway: "",
      first: "2001:db8:100::2",
      last: "2001:db8:100::3",
    });

    // /128: single address, gateway empty
    assert.deepEqual(calculateUsableRange("2001:db8:100::5/128", "routed", 6), {
      gateway: "",
      first: "2001:db8:100::5",
      last: "2001:db8:100::5",
    });
  });

  it("detects link-local fe80::/10 and forbidden IPv6 ranges while allowing ULA fc00::/7", () => {
    const linkLocal = parseIpv6ToBigInt("fe80::1");
    const linkLocalEnd = parseIpv6ToBigInt("febf:ffff:ffff:ffff:ffff:ffff:ffff:ffff");
    const nonLinkLocalBefore = parseIpv6ToBigInt("fe7f:ffff:ffff:ffff:ffff:ffff:ffff:ffff");
    const nonLinkLocalAfter = parseIpv6ToBigInt("fec0::");
    assert.ok(linkLocal !== null && linkLocalEnd !== null && nonLinkLocalBefore !== null && nonLinkLocalAfter !== null);

    assert.equal(isIpv6LinkLocal(linkLocal), true);
    assert.equal(isIpv6LinkLocal(linkLocalEnd), true);
    assert.equal(isIpv6LinkLocal(nonLinkLocalBefore), false);
    assert.equal(isIpv6LinkLocal(nonLinkLocalAfter), false);

    for (const bad of ["::", "::1", "ff02::1", "fe80::1", "::ffff:192.0.2.1"]) {
      const val = parseIpv6ToBigInt(bad);
      assert.ok(val !== null);
      assert.equal(isForbiddenIpv6(val), true, `Expected ${bad} to be forbidden`);
    }

    for (const ok of ["2001:db8::1", "fc00::1", "fd12:3456:789a::1"]) {
      const val = parseIpv6ToBigInt(ok);
      assert.ok(val !== null);
      assert.equal(isForbiddenIpv6(val), false, `Expected ${ok} to be allowed`);
    }

    for (const badCidr of ["fe80::/64", "ff00::/48", "::ffff:0:0/96", "::/64"]) {
      const parsed = parseIpv6CidrRange(badCidr);
      assert.ok(parsed !== null);
      assert.equal(isForbiddenIpv6Cidr(parsed.network, parsed.last), true);
    }

    const ulaCidr = parseIpv6CidrRange("fd00:abcd::/64");
    assert.ok(ulaCidr !== null);
    assert.equal(isForbiddenIpv6Cidr(ulaCidr.network, ulaCidr.last), false);
  });

  it("validates IPv6 gateways per mode (link-local allowed for bridged/macvlan/manual)", () => {
    assert.equal(validateGatewayField("", "2001:db8::/64", "routed", tKey, 6), null);
    assert.equal(validateGatewayField("", "2001:db8::/64", "manual", tKey, 6), null);
    assert.equal(
      validateGatewayField("", "2001:db8::/64", "bridged", tKey, 6),
      "gatewayRequiredForL2Modes"
    );
    assert.equal(
      validateGatewayField("fe80::1", "2001:db8::/64", "bridged", tKey, 6),
      null
    );
    assert.equal(
      validateGatewayField("fe80::1", "2001:db8::/64", "macvlan", tKey, 6),
      null
    );
    assert.equal(
      validateGatewayField("fe80::1", "2001:db8::/64", "manual", tKey, 6),
      null
    );
    assert.equal(
      validateGatewayField("fe80::1", "2001:db8::/64", "routed", tKey, 6),
      "forbiddenIpv6Range"
    );
    assert.equal(
      validateGatewayField("2001:db8::", "2001:db8::/64", "bridged", tKey, 6),
      "gatewayNetworkAddress"
    );
    assert.equal(
      validateGatewayField("2001:db9::1", "2001:db8::/64", "bridged", tKey, 6),
      "gatewayOutsideCidr"
    );
    assert.equal(
      validateGatewayField("203.0.113.1", "2001:db8::/64", "bridged", tKey, 6),
      "gatewayInvalidIpv6"
    );
  });

  it("preserves IPv4 regression behaviour", () => {
    assert.equal(parseIpv4ToNum("203.0.113.10"), 0xcb00710a);
    assert.equal(parseIpv4ToNum("01.02.03.04"), null);
    assert.equal(isValidIpAddress("203.0.113.1", 4), true);
    assert.equal(isValidIpAddress("2001:db8::1", 4), false);
    assert.equal(isValidIpAddress("2001:db8::1", 6), true);

    const v4Range = parseCidrRange("203.0.113.0/24");
    assert.ok(v4Range !== null);
    assert.equal(v4Range.numToIp(v4Range.network), "203.0.113.0");
    assert.equal(v4Range.numToIp(v4Range.broadcast), "203.0.113.255");

    assert.deepEqual(calculateUsableRange("203.0.113.0/24", "routed"), {
      gateway: "",
      first: "203.0.113.1",
      last: "203.0.113.254",
    });
    assert.deepEqual(calculateUsableRange("203.0.113.0/24", "bridged"), {
      gateway: "203.0.113.1",
      first: "203.0.113.1",
      last: "203.0.113.254",
    });
  });
});
