import { describe, it } from "node:test";
import assert from "node:assert/strict";
import fs from "node:fs";
import vm from "node:vm";
import { fileURLToPath } from "node:url";
import React from "react";
import { renderToStaticMarkup } from "react-dom/server";
import ts from "typescript";
import * as lucideReact from "lucide-react";

import en from "../../../locale/en/index.ts";
import { interpolate } from "../../../src/lib/i18n/interpolate.ts";
import type { VirtualMachine } from "../../../src/lib/api/types.ts";
import {
  computeVmSummaryStatus,
  mergeVmListUpdate,
  mergeVmUpdateRecord,
} from "../../../src/components/vms/vmRealtimeMerge.ts";
import {
  formatMismatchTooltip,
  resolveObservedAddress,
} from "../../../src/components/vms/networkMismatchHelpers.ts";

function makeBaseVm(overrides: Partial<VirtualMachine> = {}): VirtualMachine {
  return {
    id: 101,
    user_id: 7,
    host_id: 2,
    name: "web-01",
    incus_project: "tenant-7",
    instance_type: "virtual-machine",
    status: "running",
    cpu_cores: 2,
    ram_mb: 2048,
    disk_gb: 25,
    os_image: "ubuntu/24.04",
    ipv4_address: "192.0.2.10",
    ipv6_address: null,
    mac_address: "02:54:00:00:00:10",
    network_status: "observed",
    ipv6_network_status: null,
    network: {
      primary: {
        address: "192.0.2.10",
        family: 4,
        status: "observed",
        mac_address: "02:54:00:00:00:10",
      },
      addresses: [
        {
          family: 4,
          address: "192.0.2.10",
          status: "observed",
          prefix: 24,
          gateway: "192.0.2.1",
        },
      ],
      settings: {
        prefix: 24,
        gateway: "192.0.2.1",
        dns: ["1.1.1.1"],
        mode: "routed",
      },
      settings_by_family: {
        "4": {
          prefix: 24,
          gateway: "192.0.2.1",
          dns: ["1.1.1.1"],
          mode: "routed",
        },
      },
      summary_status: "observed",
      observed_at: "2026-12-03T10:00:00Z",
    },
    created_at: "2026-12-03T09:00:00Z",
    updated_at: "2026-12-03T10:00:00Z",
    ...overrides,
  };
}

function loadVmOverviewTab(): React.ComponentType<{
  vm: VirtualMachine;
  user: null;
  isAdmin: boolean;
}> {
  const filePath = fileURLToPath(
    new URL("../../../src/components/vms/VmOverviewTab.tsx", import.meta.url)
  );
  const sourceText = fs.readFileSync(filePath, "utf8");
  const transpiled = ts.transpileModule(sourceText, {
    compilerOptions: {
      module: ts.ModuleKind.CommonJS,
      target: ts.ScriptTarget.ES2020,
      jsx: ts.JsxEmit.React,
      esModuleInterop: true,
    },
  });

  const exportsObj: Record<string, unknown> = {};
  const moduleObj: { exports: unknown } = { exports: exportsObj };

  const customRequire = (specifier: string) => {
    if (specifier === "react") return React;
    if (specifier === "lucide-react") return lucideReact;
    if (specifier === "@/lib/i18n/I18nContext") {
      return {
        useI18n: () => ({
          locale: "en",
          preference: "en",
          setPreference: () => {},
          t: (key: string, params?: Record<string, string | number>) =>
            interpolate((en as Record<string, string>)[key] || key, params),
        }),
      };
    }
    if (specifier === "@/components/plans/VpsPlanCard") {
      return {
        formatPlanRam: (ramMb: number) => `${Math.round(ramMb / 1024)} GB`,
      };
    }
    if (specifier === "./vmRealtimeMerge") {
      return { computeVmSummaryStatus };
    }
    if (specifier === "./networkMismatchHelpers") {
      return { formatMismatchTooltip, resolveObservedAddress };
    }
    if (specifier === "@/lib/hooks/useCopyFeedback") {
      return {
        useCopyFeedback: () => ({
          copied: false,
          copiedKey: null,
          markCopied: () => {},
          copy: async () => false,
          reset: () => {},
        }),
      };
    }
    throw new Error(`Unexpected import in VmOverviewTab.tsx: ${specifier}`);
  };

  const wrapper = vm.runInThisContext(
    `(function(exports, require, module) {\n${transpiled.outputText}\n})`
  ) as (
    exportsArg: Record<string, unknown>,
    requireArg: (specifier: string) => unknown,
    moduleArg: { exports: unknown }
  ) => void;

  wrapper(exportsObj, customRequire, moduleObj);
  return (moduleObj.exports as { VmOverviewTab: React.ComponentType<{ vm: VirtualMachine; user: null; isAdmin: boolean }> }).VmOverviewTab;
}

describe("Dual-stack realtime merge & summary status", () => {
  it("computes summary_status with exact backend precedence", () => {
    assert.equal(computeVmSummaryStatus([]), "unassigned");
    assert.equal(
      computeVmSummaryStatus([
        { address: "192.0.2.10", status: "observed" },
        { address: "2001:db8::10", status: "observed" },
      ]),
      "observed"
    );
    assert.equal(
      computeVmSummaryStatus([
        { address: "192.0.2.10", status: "observed" },
        { address: "2001:db8::10", status: "unverified" },
      ]),
      "unverified"
    );
    assert.equal(
      computeVmSummaryStatus([
        { address: "192.0.2.10", status: "unverified" },
        { address: "2001:db8::10", status: "assigned" },
      ]),
      "assigned"
    );
    assert.equal(
      computeVmSummaryStatus([
        { address: "192.0.2.10", status: "observed" },
        { address: "2001:db8::10", status: "waiting" },
      ]),
      "waiting"
    );
    assert.equal(
      computeVmSummaryStatus([
        { address: "192.0.2.10", status: "waiting" },
        { address: "2001:db8::10", status: "mismatch" },
      ]),
      "mismatch"
    );
  });

  it("leaves ipv6_address and ipv6_network_status untouched on IPv4-only deltas", () => {
    const baseVm = makeBaseVm({
      ipv4_address: "192.0.2.10",
      network_status: "waiting",
      network: {
        primary: {
          address: "192.0.2.10",
          family: 4,
          status: "waiting",
          mac_address: "02:54:00:00:00:10",
        },
        addresses: [
          {
            family: 4,
            address: "192.0.2.10",
            status: "waiting",
            prefix: 24,
            gateway: "192.0.2.1",
          },
        ],
        settings: { prefix: 24, gateway: "192.0.2.1", dns: ["1.1.1.1"], mode: "routed" },
        summary_status: "waiting",
        observed_at: null,
      },
    });

    const merged = mergeVmUpdateRecord(baseVm, {
      id: 101,
      is_delta: true,
      status: "running",
      ipv4: "192.0.2.10",
      ipv4_address: "192.0.2.10",
      network_status: "observed",
    });

    assert.equal(merged.ipv4_address, "192.0.2.10");
    assert.equal(merged.network_status, "observed");
    assert.equal(merged.ipv6_address, null);
    assert.equal(merged.ipv6_network_status, null);
    assert.equal(merged.network?.primary.address, "192.0.2.10");
    assert.equal(merged.network?.primary.status, "observed");
    assert.equal(merged.network?.addresses?.length, 1);
    assert.equal(merged.network?.addresses?.[0].family, 4);
    assert.equal(merged.network?.addresses?.[0].status, "observed");
    assert.equal(merged.network?.summary_status, "observed");
  });

  it("merges dual-stack delta updates for both families and recomputes summary_status", () => {
    const dualStackVm = makeBaseVm({
      ipv4_address: "192.0.2.10",
      ipv6_address: "2001:db8:100::10",
      network_status: "observed",
      ipv6_network_status: "waiting",
      network: {
        primary: {
          address: "192.0.2.10",
          family: 4,
          status: "observed",
          mac_address: "02:54:00:00:00:10",
        },
        addresses: [
          {
            family: 4,
            address: "192.0.2.10",
            status: "observed",
            prefix: 24,
            gateway: "192.0.2.1",
          },
          {
            family: 6,
            address: "2001:db8:100::10",
            status: "waiting",
            prefix: 64,
            gateway: "fe80::1",
          },
        ],
        settings: { prefix: 24, gateway: "192.0.2.1", dns: ["1.1.1.1"], mode: "routed" },
        settings_by_family: {
          "4": { prefix: 24, gateway: "192.0.2.1", dns: ["1.1.1.1"], mode: "routed" },
          "6": { prefix: 64, gateway: "fe80::1", dns: ["2606:4700:4700::1111"], mode: "routed" },
        },
        summary_status: "waiting",
        observed_at: null,
      },
    });

    // Transition 1: waiting -> observed (both families observed)
    const afterObserved = mergeVmUpdateRecord(dualStackVm, {
      id: 101,
      is_delta: true,
      ipv4: "192.0.2.10",
      ipv4_address: "192.0.2.10",
      network_status: "observed",
      ipv6: "2001:db8:100::10",
      ipv6_address: "2001:db8:100::10",
      ipv6_network_status: "observed",
    });

    assert.equal(afterObserved.ipv6_address, "2001:db8:100::10");
    assert.equal(afterObserved.ipv6_network_status, "observed");
    assert.equal(afterObserved.network?.summary_status, "observed");
    assert.deepStrictEqual(
      afterObserved.network?.addresses?.map((a) => ({
        family: a.family,
        address: a.address,
        status: a.status,
        prefix: a.prefix,
        gateway: a.gateway,
      })),
      [
        { family: 4, address: "192.0.2.10", status: "observed", prefix: 24, gateway: "192.0.2.1" },
        { family: 6, address: "2001:db8:100::10", status: "observed", prefix: 64, gateway: "fe80::1" },
      ]
    );

    // Transition 2: observed + mismatch -> mismatch
    const afterMismatch = mergeVmUpdateRecord(afterObserved, {
      id: 101,
      is_delta: true,
      ipv4: "192.0.2.10",
      ipv4_address: "192.0.2.10",
      network_status: "observed",
      ipv6: "2001:db8:100::10",
      ipv6_address: "2001:db8:100::10",
      ipv6_network_status: "mismatch",
    });

    assert.equal(afterMismatch.ipv6_network_status, "mismatch");
    assert.equal(afterMismatch.network?.addresses?.find((a) => a.family === 6)?.status, "mismatch");
    assert.equal(afterMismatch.network?.summary_status, "mismatch");

    // Transition 3: release both addresses -> unassigned
    const afterReleaseAll = mergeVmUpdateRecord(afterMismatch, {
      id: 101,
      is_delta: true,
      ipv4: null,
      ipv4_address: null,
      network_status: "unassigned",
      ipv6: null,
      ipv6_address: null,
      ipv6_network_status: "unassigned",
    });

    assert.equal(afterReleaseAll.ipv4_address, null);
    assert.equal(afterReleaseAll.ipv6_address, null);
    assert.equal(afterReleaseAll.network_status, "unassigned");
    assert.equal(afterReleaseAll.ipv6_network_status, "unassigned");
    assert.deepStrictEqual(afterReleaseAll.network?.addresses, []);
    assert.equal(afterReleaseAll.network?.summary_status, "unassigned");
  });

  it("updates paginated VM list via mergeVmListUpdate and removes deleted VMs", () => {
    const vm1 = makeBaseVm({ id: 101, ipv6_address: "2001:db8::1", ipv6_network_status: "waiting" });
    const vm2 = makeBaseVm({ id: 102, name: "db-01" });

    const updated = mergeVmListUpdate(
      [vm1, vm2],
      {
        id: 101,
        is_delta: true,
        ipv6: "2001:db8::1",
        ipv6_address: "2001:db8::1",
        ipv6_network_status: "observed",
      },
      { page: 1, perPage: 10 }
    );

    assert.equal(updated.length, 2);
    assert.equal(updated[0].ipv6_network_status, "observed");
    assert.equal(updated[0].network?.summary_status, "observed");

    const afterDelete = mergeVmListUpdate(
      updated,
      { id: 102, is_delta: true, status: "deleted" },
      { page: 1, perPage: 10 }
    );
    assert.equal(afterDelete.length, 1);
    assert.equal(afterDelete[0].id, 101);
  });
});

describe("VmOverviewTab IPv4-only invariance (I11) and dual-stack rendering", () => {
  const VmOverviewTab = loadVmOverviewTab();

  it("keeps IPv4-only presentation unchanged without dual-stack section", () => {
    const ipv4OnlyVm = makeBaseVm();
    const html = renderToStaticMarkup(
      React.createElement(VmOverviewTab, { vm: ipv4OnlyVm, user: null, isAdmin: false })
    );

    assert.equal(html.includes('data-testid="vm-overview-dual-stack"'), false);
    assert.ok(html.includes("192.0.2.10"));
  });

  it("renders separate IPv4 and IPv6 rows with prefix, gateway, and copy buttons for dual-stack VMs", () => {
    const dualStackVm = makeBaseVm({
      ipv6_address: "2001:db8:100::10",
      ipv6_network_status: "waiting",
      network: {
        primary: {
          address: "192.0.2.10",
          family: 4,
          status: "observed",
          mac_address: "02:54:00:00:00:10",
        },
        addresses: [
          {
            family: 4,
            address: "192.0.2.10",
            status: "observed",
            prefix: 24,
            gateway: "192.0.2.1",
          },
          {
            family: 6,
            address: "2001:db8:100::10",
            status: "waiting",
            prefix: 64,
            gateway: "fe80::1",
          },
        ],
        settings: { prefix: 24, gateway: "192.0.2.1", dns: ["1.1.1.1"], mode: "routed" },
        settings_by_family: {
          "4": { prefix: 24, gateway: "192.0.2.1", dns: ["1.1.1.1"], mode: "routed" },
          "6": { prefix: 64, gateway: "fe80::1", dns: ["2606:4700:4700::1111"], mode: "routed" },
        },
        summary_status: "waiting",
        observed_at: null,
      },
    });

    const html = renderToStaticMarkup(
      React.createElement(VmOverviewTab, { vm: dualStackVm, user: null, isAdmin: false })
    );

    assert.ok(html.includes('data-testid="vm-overview-dual-stack"'));
    assert.ok(html.includes('data-testid="vm-overview-address-family-4"'));
    assert.ok(html.includes('data-testid="vm-overview-address-family-6"'));
    assert.ok(html.includes("192.0.2.10"));
    assert.ok(html.includes("2001:db8:100::10"));
    assert.ok(html.includes("/64"));
    assert.ok(html.includes("fe80::1"));
    assert.ok(html.includes(en.networkStatusWaiting));
    assert.ok(html.includes(en.networkStatusObserved));
  });

  it("renders expected and observed addresses when IPv4 or dual-stack status is mismatch", () => {
    const singleStackMismatch = makeBaseVm({
      ipv4_address: "10.241.79.50",
      observed_ipv4_address: "10.241.79.40",
      network_status: "mismatch",
      network: {
        primary: {
          address: "10.241.79.50",
          observed_address: "10.241.79.40",
          family: 4,
          status: "mismatch",
          mac_address: "02:54:00:00:00:10",
        },
        addresses: [
          {
            family: 4,
            address: "10.241.79.50",
            observed_address: "10.241.79.40",
            observed_addresses: ["10.241.79.40"],
            status: "mismatch",
            prefix: 24,
            gateway: "10.241.79.1",
          },
        ],
        settings: { prefix: 24, gateway: "10.241.79.1", dns: ["1.1.1.1"], mode: "bridged" },
        summary_status: "mismatch",
        observed_at: null,
      },
    });

    const singleHtml = renderToStaticMarkup(
      React.createElement(VmOverviewTab, { vm: singleStackMismatch, user: null, isAdmin: false })
    );
    assert.ok(singleHtml.includes("10.241.79.50"));
    assert.ok(singleHtml.includes("10.241.79.40"));
    assert.ok(singleHtml.includes(en.networkStatusMismatch));
  });
});
