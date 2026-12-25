import { describe, it } from "node:test";
import assert from "node:assert/strict";
import {
  HOST_DEFAULTS,
  CPU_OVERCOMMIT_MAX,
  RAM_OVERCOMMIT_MAX,
  isHostNameValid,
  isValidHttpUrl,
  isCapacityValid,
  isTokenValid,
  isFingerprintValid,
  hostRamMbToGb,
  validateHostForm,
  buildCreateHostWithTokenPayload,
  buildCreateHostWithCertPayload,
  buildUpdateHostPayload,
  type HostFormCapacityValues,
} from "../src/components/hosts/hostFormSchema.ts";

const validCapacity = {
  cpuCores: HOST_DEFAULTS.cpuCores,
  ramGb: HOST_DEFAULTS.ramGb,
  cpuOvercommit: HOST_DEFAULTS.overcommit,
  ramOvercommit: HOST_DEFAULTS.overcommit,
};

describe("hostFormSchema constants", () => {
  it("exposes expected defaults and upper/lower bounds", () => {
    assert.deepEqual(HOST_DEFAULTS, {
      cpuCores: 64,
      ramGb: 256,
      ramMbFallback: 262144,
      overcommit: 1.0,
    });
    assert.equal(CPU_OVERCOMMIT_MAX, 16);
    assert.equal(RAM_OVERCOMMIT_MAX, 4);
  });
});

describe("isHostNameValid", () => {
  it("rejects empty, whitespace-only, and 1-character names", () => {
    assert.equal(isHostNameValid(""), false);
    assert.equal(isHostNameValid("   "), false);
    assert.equal(isHostNameValid("a"), false);
    assert.equal(isHostNameValid(" a "), false);
  });

  it("accepts 2-character and hyphenated lowercase alphanumeric names after trimming", () => {
    assert.equal(isHostNameValid("ab"), true);
    assert.equal(isHostNameValid("  node-01  "), true);
    assert.equal(isHostNameValid("eu-west-1a"), true);
  });

  it("rejects uppercase letters and disallowed characters", () => {
    assert.equal(isHostNameValid("Host-01"), false);
    assert.equal(isHostNameValid("AB"), false);
    assert.equal(isHostNameValid("node_01"), false);
    assert.equal(isHostNameValid("node 01"), false);
    assert.equal(isHostNameValid("node.01"), false);
  });
});

describe("isValidHttpUrl", () => {
  it("accepts http and https URLs with a hostname", () => {
    assert.equal(isValidHttpUrl("https://127.0.0.1:8443"), true);
    assert.equal(isValidHttpUrl("http://incus.internal:8443"), true);
    assert.equal(isValidHttpUrl("  https://host.example.com/  "), true);
  });

  it("rejects non-http(s) URL schemes and malformed URLs", () => {
    assert.equal(isValidHttpUrl("ftp://example.com"), false);
    assert.equal(isValidHttpUrl("unix:///var/lib/incus/unix.socket"), false);
    assert.equal(isValidHttpUrl("ws://localhost:8443"), false);
    assert.equal(isValidHttpUrl("javascript:alert(1)"), false);
    assert.equal(isValidHttpUrl("https://"), false);
    assert.equal(isValidHttpUrl("not-a-url"), false);
    assert.equal(isValidHttpUrl(""), false);
  });
});

describe("isCapacityValid", () => {
  it("accepts valid defaults and exact boundary values", () => {
    assert.equal(isCapacityValid(validCapacity), true);
    assert.equal(
      isCapacityValid({
        cpuCores: 1,
        ramGb: 1,
        cpuOvercommit: 1,
        ramOvercommit: 1,
      }),
      true
    );
    assert.equal(
      isCapacityValid({
        cpuCores: 1,
        ramGb: 1,
        cpuOvercommit: 16,
        ramOvercommit: 4,
      }),
      true
    );
  });

  it("enforces CPU and RAM minimums when skipTotals is false/omitted", () => {
    assert.equal(isCapacityValid({ ...validCapacity, cpuCores: 0 }), false);
    assert.equal(isCapacityValid({ ...validCapacity, ramGb: 0 }), false);
  });

  it("skips total minimums when skipTotals is true while still enforcing overcommit bounds", () => {
    assert.equal(
      isCapacityValid(
        {
          cpuCores: 0,
          ramGb: 0,
          cpuOvercommit: 1,
          ramOvercommit: 1,
        },
        { skipTotals: true }
      ),
      true
    );
    assert.equal(
      isCapacityValid(
        { ...validCapacity, cpuCores: 0, cpuOvercommit: 0.99 },
        { skipTotals: true }
      ),
      false
    );
    assert.equal(
      isCapacityValid(
        { ...validCapacity, cpuCores: 0, cpuOvercommit: 16.01 },
        { skipTotals: true }
      ),
      false
    );
  });

  it("enforces overcommit boundaries for CPU (1..16) and RAM (1..4)", () => {
    assert.equal(isCapacityValid({ ...validCapacity, cpuOvercommit: 0.99 }), false);
    assert.equal(isCapacityValid({ ...validCapacity, cpuOvercommit: 1 }), true);
    assert.equal(isCapacityValid({ ...validCapacity, cpuOvercommit: 16 }), true);
    assert.equal(isCapacityValid({ ...validCapacity, cpuOvercommit: 16.01 }), false);

    assert.equal(isCapacityValid({ ...validCapacity, ramOvercommit: 0.99 }), false);
    assert.equal(isCapacityValid({ ...validCapacity, ramOvercommit: 1 }), true);
    assert.equal(isCapacityValid({ ...validCapacity, ramOvercommit: 4 }), true);
    assert.equal(isCapacityValid({ ...validCapacity, ramOvercommit: 4.01 }), false);
  });
});

describe("isTokenValid and isFingerprintValid", () => {
  it("requires trimmed token length strictly greater than 10", () => {
    assert.equal(isTokenValid("1234567890"), false);
    assert.equal(isTokenValid("  1234567890  "), false);
    assert.equal(isTokenValid("12345678901"), true);
    assert.equal(isTokenValid("  12345678901  "), true);
  });

  it("requires trimmed fingerprint length >= 32", () => {
    assert.equal(isFingerprintValid("a".repeat(31)), false);
    assert.equal(isFingerprintValid(`  ${"a".repeat(31)}  `), false);
    assert.equal(isFingerprintValid("a".repeat(32)), true);
    assert.equal(isFingerprintValid(`  ${"a".repeat(32)}  `), true);
  });
});

describe("hostRamMbToGb", () => {
  it("falls back to 256 GB when mb is undefined or 0 and rounds MB/1024", () => {
    assert.equal(hostRamMbToGb(), 256);
    assert.equal(hostRamMbToGb(undefined), 256);
    assert.equal(hostRamMbToGb(0), 256);
    assert.equal(hostRamMbToGb(262144), 256);
    assert.equal(hostRamMbToGb(16384), 16);
    assert.equal(hostRamMbToGb(1536), 2);
    assert.equal(hostRamMbToGb(1280), 1);
  });
});

const validFormCapacity: HostFormCapacityValues = {
  totalCpuCores: HOST_DEFAULTS.cpuCores,
  totalRamGb: HOST_DEFAULTS.ramGb,
  cpuOvercommit: HOST_DEFAULTS.overcommit,
  ramOvercommit: HOST_DEFAULTS.overcommit,
};

const zeroTotalsFormCapacity: HostFormCapacityValues = {
  totalCpuCores: 0,
  totalRamGb: 0,
  cpuOvercommit: 2,
  ramOvercommit: 1.5,
};

const VALID_TOKEN = "token-secret-12345";
const VALID_FINGERPRINT = "A".repeat(64);
const VALID_ENDPOINT = "https://127.0.0.1:8443";

describe("validateHostForm", () => {
  it("validates token mode and enforces totals only when autoDiscoverCapacity is false", () => {
    assert.equal(
      validateHostForm({
        mode: "token",
        name: "node-01",
        token: VALID_TOKEN,
        autoDiscoverCapacity: true,
        capacity: zeroTotalsFormCapacity,
      }),
      true
    );

    assert.equal(
      validateHostForm({
        mode: "token",
        name: "node-01",
        token: VALID_TOKEN,
        autoDiscoverCapacity: false,
        capacity: zeroTotalsFormCapacity,
      }),
      false
    );
  });

  it("validates cert mode across name, endpointUrl, fingerprint, and capacity", () => {
    assert.equal(
      validateHostForm({
        mode: "cert",
        name: "node-02",
        endpointUrl: VALID_ENDPOINT,
        expectedFingerprint: VALID_FINGERPRINT,
        autoDiscoverCapacity: true,
        capacity: zeroTotalsFormCapacity,
      }),
      true
    );

    assert.equal(
      validateHostForm({
        mode: "cert",
        name: "node-02",
        endpointUrl: VALID_ENDPOINT,
        expectedFingerprint: "too-short",
        autoDiscoverCapacity: false,
        capacity: validFormCapacity,
      }),
      false
    );
  });

  it("validates edit mode and always enforces capacity total minimums", () => {
    assert.equal(
      validateHostForm({
        mode: "edit",
        name: "node-03",
        endpointUrl: VALID_ENDPOINT,
        capacity: validFormCapacity,
      }),
      true
    );

    assert.equal(
      validateHostForm({
        mode: "edit",
        name: "node-03",
        endpointUrl: VALID_ENDPOINT,
        capacity: zeroTotalsFormCapacity,
      }),
      false
    );
  });
});

describe("host payload builders", () => {
  it("omits disk fields and converts totalRamGb * 1024 when manual", () => {
    const images = { base: "all" as const };

    const autoToken = buildCreateHostWithTokenPayload({
      name: "node-auto",
      region: "",
      driver: "incus",
      isActive: true,
      autoDiscoverCapacity: true,
      capacity: {
        totalCpuCores: 32,
        totalRamGb: 128,
        cpuOvercommit: 2,
        ramOvercommit: 1.5,
      },
      token: VALID_TOKEN,
      autoAttachImages: true,
      images,
    });

    assert.equal("total_cpu_cores" in autoToken, false);
    assert.equal("total_ram_mb" in autoToken, false);
    assert.equal("total_storage_gb" in autoToken, false);
    assert.equal("disk_overcommit" in autoToken, false);
    assert.equal(autoToken.cpu_overcommit, 2);
    assert.equal(autoToken.ram_overcommit, 1.5);

    const manualCert = buildCreateHostWithCertPayload({
      name: "node-manual",
      region: "us-east",
      driver: "incus",
      isActive: true,
      autoDiscoverCapacity: false,
      capacity: {
        totalCpuCores: 48,
        totalRamGb: 96,
        cpuOvercommit: 4,
        ramOvercommit: 2,
      },
      endpointUrl: VALID_ENDPOINT,
      expectedFingerprint: VALID_FINGERPRINT,
      autoAttachImages: false,
      images,
    });

    assert.equal(manualCert.total_cpu_cores, 48);
    assert.equal(manualCert.total_ram_mb, 96 * 1024);

    const changedPayload = buildUpdateHostPayload(
      {
        name: "node-edit",
        region: "eu",
        driver: "incus",
        isActive: true,
        endpointUrl: VALID_ENDPOINT,
        capacity: {
          totalCpuCores: 32,
          totalRamGb: 64,
          cpuOvercommit: 2,
          ramOvercommit: 1.5,
        },
        autoAttachImages: true,
        token: "  new-token-value  ",
        tokenModified: true,
        images: { includeIds: [1, 2] },
      },
      {
        total_cpu_cores: 16,
        total_ram_mb: 32 * 1024,
      }
    );

    assert.equal(changedPayload.total_cpu_cores, 32);
    assert.equal(changedPayload.total_ram_mb, 64 * 1024);
    assert.equal(changedPayload.token, "new-token-value");
    assert.deepEqual(changedPayload.images, { includeIds: [1, 2] });
  });
});
