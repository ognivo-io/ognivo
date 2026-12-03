import { describe, it } from "node:test";
import assert from "node:assert/strict";
import {
  buildIpPoolPayload,
  MAX_EXCLUDED_IPS,
  validateIpPoolForm,
  type IpPoolFormValues,
} from "../../../src/components/networking/ipPoolSchema.ts";

const tKey = (key: string): string => key;

function makeV6Values(overrides: Partial<IpPoolFormValues> = {}): IpPoolFormValues {
  return {
    mode: "create",
    ipVersion: 6,
    name: "Node 1 IPv6 Pool",
    hostId: 1,
    cidr: "2001:db8:100::/64",
    firstUsable: "2001:db8:100::1",
    lastUsable: "2001:db8:100::ffff:ffff:ffff:ff7f",
    parentInterface: "eno1",
    networkMode: "routed",
    gateway: "",
    dnsServers: "2606:4700:4700::1111, 2001:4860:4860::8888",
    excludedIps: "",
    cooldownSeconds: 300,
    description: "",
    isPublic: true,
    ...overrides,
  };
}

function makeV4Values(overrides: Partial<IpPoolFormValues> = {}): IpPoolFormValues {
  return {
    mode: "create",
    ipVersion: 4,
    name: "Node 1 IPv4 Pool",
    hostId: 1,
    cidr: "203.0.113.0/24",
    firstUsable: "203.0.113.1",
    lastUsable: "203.0.113.254",
    parentInterface: "eno1",
    networkMode: "routed",
    gateway: "",
    dnsServers: "1.1.1.1, 8.8.8.8",
    excludedIps: "",
    cooldownSeconds: 300,
    description: "",
    isPublic: true,
    ...overrides,
  };
}

describe("ipPoolSchema - IPv4 & IPv6 validation", () => {
  it("accepts valid IPv6 pools across routed, bridged, macvlan, and manual modes", () => {
    assert.deepEqual(validateIpPoolForm(makeV6Values(), tKey), {});
    assert.deepEqual(
      validateIpPoolForm(
        makeV6Values({ networkMode: "bridged", gateway: "2001:db8:100::1" }),
        tKey
      ),
      {}
    );
    assert.deepEqual(
      validateIpPoolForm(
        makeV6Values({ networkMode: "macvlan", gateway: "fe80::1" }),
        tKey
      ),
      {}
    );
    assert.deepEqual(
      validateIpPoolForm(
        makeV6Values({ networkMode: "manual", parentInterface: "", gateway: "" }),
        tKey
      ),
      {}
    );
    assert.deepEqual(
      validateIpPoolForm(
        makeV6Values({ networkMode: "manual", parentInterface: "", gateway: "fe80::1" }),
        tKey
      ),
      {}
    );
  });

  it("allows ULA (fc00::/7) IPv6 subnets and rejects forbidden IPv6 subnets", () => {
    assert.deepEqual(
      validateIpPoolForm(
        makeV6Values({
          cidr: "fd00:10:20::/64",
          firstUsable: "fd00:10:20::1",
          lastUsable: "fd00:10:20::ffff:ffff:ffff:ff7f",
        }),
        tKey
      ),
      {}
    );

    for (const forbiddenCidr of ["fe80::/64", "ff00::/48", "::ffff:0:0/96", "::1/128"]) {
      const errs = validateIpPoolForm(
        makeV6Values({ cidr: forbiddenCidr, firstUsable: "", lastUsable: "" }),
        tKey
      );
      assert.deepEqual(errs.cidr, ["forbiddenIpv6Range"]);
    }
  });

  it("enforces IPv6 prefix bounds per network mode", () => {
    // /47 rejected
    assert.deepEqual(
      validateIpPoolForm(
        makeV6Values({ cidr: "2001:db8::/47", firstUsable: "", lastUsable: "" }),
        tKey
      ).cidr,
      ["validIpv6PrefixHint"]
    );

    // /127 and /128 allowed in routed and manual
    assert.deepEqual(
      validateIpPoolForm(
        makeV6Values({
          networkMode: "routed",
          cidr: "2001:db8:100::2/127",
          firstUsable: "2001:db8:100::2",
          lastUsable: "2001:db8:100::3",
        }),
        tKey
      ),
      {}
    );
    assert.deepEqual(
      validateIpPoolForm(
        makeV6Values({
          networkMode: "manual",
          parentInterface: "",
          cidr: "2001:db8:100::5/128",
          firstUsable: "2001:db8:100::5",
          lastUsable: "2001:db8:100::5",
        }),
        tKey
      ),
      {}
    );

    // /127 and /128 rejected in bridged and macvlan
    for (const mode of ["bridged", "macvlan"] as const) {
      for (const cidr of ["2001:db8:100::2/127", "2001:db8:100::5/128"]) {
        const errs = validateIpPoolForm(
          makeV6Values({
            networkMode: mode,
            cidr,
            firstUsable: "",
            lastUsable: "",
            gateway: "fe80::1",
          }),
          tKey
        );
        assert.deepEqual(errs.cidr, ["l2ModeIpv6PrefixUnsupported"]);
      }
    }
  });

  it("rejects mixed-family addresses across CIDR, usable range, gateway, and excluded IPs", () => {
    // IPv4 addresses inside IPv6 pool
    const v4InV6 = validateIpPoolForm(
      makeV6Values({
        cidr: "203.0.113.0/24",
        firstUsable: "203.0.113.1",
        lastUsable: "203.0.113.254",
        gateway: "203.0.113.1",
        excludedIps: "203.0.113.10",
      }),
      tKey
    );
    assert.deepEqual(v4InV6.cidr, ["validIpv6PrefixHint"]);
    assert.deepEqual(v4InV6.first_usable, ["firstUsableInvalidIpv6"]);
    assert.deepEqual(v4InV6.last_usable, ["lastUsableInvalidIpv6"]);
    assert.deepEqual(v4InV6.gateway, ["gatewayInvalidIpv6"]);
    assert.deepEqual(v4InV6.excluded_ips, ["excludedIpsInvalidIpv6"]);

    // IPv6 addresses inside IPv4 pool
    const v6InV4 = validateIpPoolForm(
      makeV4Values({
        cidr: "2001:db8::/64",
        firstUsable: "2001:db8::1",
        lastUsable: "2001:db8::10",
        gateway: "2001:db8::1",
        excludedIps: "2001:db8::2",
      }),
      tKey
    );
    assert.deepEqual(v6InV4.cidr, ["validIpv4PrefixHint"]);
    assert.deepEqual(v6InV4.first_usable, ["firstUsableInvalidIpv4"]);
    assert.deepEqual(v6InV4.last_usable, ["lastUsableInvalidIpv4"]);
    assert.deepEqual(v6InV4.gateway, ["gatewayInvalidIpv4"]);
    assert.deepEqual(v6InV4.excluded_ips, ["excludedIpsInvalidIpv4"]);
  });

  it("validates IPv6 usable range boundaries (including RFC 2526 reserve) and order", () => {
    // Top 128 addresses of /64 are reserved per RFC 2526
    const inReserved = validateIpPoolForm(
      makeV6Values({
        lastUsable: "2001:db8:100::ffff:ffff:ffff:ffff",
      }),
      tKey
    );
    assert.deepEqual(inReserved.last_usable, ["lastUsableOutsideCidr"]);

    const inverted = validateIpPoolForm(
      makeV6Values({
        firstUsable: "2001:db8:100::20",
        lastUsable: "2001:db8:100::10",
      }),
      tKey
    );
    assert.deepEqual(inverted.first_usable, ["firstUsableGreaterThanLast"]);
  });

  it("allows mixed-family DNS servers and rejects invalid DNS entries", () => {
    assert.deepEqual(
      validateIpPoolForm(
        makeV6Values({ dnsServers: "1.1.1.1, 2606:4700:4700::1111, 8.8.8.8" }),
        tKey
      ),
      {}
    );
    assert.deepEqual(
      validateIpPoolForm(
        makeV4Values({ dnsServers: "1.1.1.1, 2606:4700:4700::1111" }),
        tKey
      ),
      {}
    );
    assert.deepEqual(
      validateIpPoolForm(
        makeV6Values({ dnsServers: "2606:4700:4700::1111, not-an-ip" }),
        tKey
      ).dns_servers,
      ["dnsServersInvalidIp"]
    );
  });

  it("validates excluded IPs count limit (1024) and IPv6 CIDR containment", () => {
    const outOfRange = validateIpPoolForm(
      makeV6Values({ excludedIps: "2001:db8:999::1" }),
      tKey
    );
    assert.deepEqual(outOfRange.excluded_ips, ["excludedIpsOutsideCidr"]);

    const tooMany = Array.from({ length: MAX_EXCLUDED_IPS + 1 }, (_, i) => `2001:db8:100::${i + 1}`).join(", ");
    const maxErr = validateIpPoolForm(makeV6Values({ excludedIps: tooMany }), tKey);
    assert.deepEqual(maxErr.excluded_ips, ["excludedIpsMaxExceeded"]);
  });

  it("includes ip_version in create payload when provided and omits ip_version on edit payload", () => {
    const createPayload = buildIpPoolPayload({
      ...makeV6Values({ ipVersion: 6 }),
      mode: "create" as const,
    });
    assert.equal(createPayload.ip_version, 6);

    const editPayload = buildIpPoolPayload({
      ...makeV6Values({ ipVersion: 6 }),
      mode: "edit" as const,
    });
    assert.equal("ip_version" in editPayload, false);
  });
});
