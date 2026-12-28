import { describe, it } from "node:test";
import assert from "node:assert/strict";
import { mergeVmUpdateRecord } from "../../../src/components/vms/vmRealtimeMerge.ts";
import type { VirtualMachine } from "../../../src/lib/api/types.ts";

function makeBaseVm(overrides: Partial<VirtualMachine> = {}): VirtualMachine {
  return {
    id: 1,
    user_id: 10,
    host_id: 2,
    name: "web-01",
    incus_project: "proj-test",
    instance_type: "virtual-machine",
    status: "running",
    is_suspended: false,
    suspended_at: null,
    suspension_reason: null,
    cpu_cores: 2,
    ram_mb: 2048,
    disk_gb: 20,
    os_image: "ubuntu:24.04",
    ipv4_address: "10.0.0.10",
    ipv6_address: null,
    network_status: "observed",
    access_method: "exec",
    access_status: "applied",
    capabilities: {
      can_reset_password: true,
      can_manage_keys: true,
      can_retry: false,
      unavailable_reason: null,
      ssh_server: "present",
    },
    created_at: "2026-01-01T00:00:00Z",
    updated_at: "2026-01-01T00:00:00Z",
    ...overrides,
  };
}

describe("mergeVmUpdateRecord suspension lock handling", () => {
  it("merges tenant lock delta fields and forces all access capabilities to false", () => {
    const base = makeBaseVm();
    const merged = mergeVmUpdateRecord(base, {
      id: 1,
      is_delta: true,
      is_suspended: true,
      suspended_at: "2026-12-27T12:00:00Z",
      suspension_reason: "abuse",
    });

    assert.equal(merged.is_suspended, true);
    assert.equal(merged.suspended_at, "2026-12-27T12:00:00Z");
    assert.equal(merged.suspension_reason, "abuse");
    assert.equal(merged.suspension_note, undefined);
    assert.equal(merged.capabilities?.can_reset_password, false);
    assert.equal(merged.capabilities?.can_manage_keys, false);
    assert.equal(merged.capabilities?.can_retry, false);
    assert.equal(merged.capabilities?.unavailable_reason, "administratively_suspended");
  });

  it("merges admin-only lock fields when present", () => {
    const base = makeBaseVm();
    const merged = mergeVmUpdateRecord(base, {
      id: 1,
      is_delta: true,
      is_suspended: true,
      suspended_at: "2026-12-27T12:00:00Z",
      suspension_reason: "security",
      suspension_note: "Compromised SSH key",
      suspended_by_id: 99,
      suspended_by_source: "admin",
    });

    assert.equal(merged.suspension_note, "Compromised SSH key");
    assert.equal(merged.suspended_by_id, 99);
    assert.equal(merged.suspended_by_source, "admin");
  });

  it("restores access capabilities when lock is lifted on a running VM", () => {
    const locked = makeBaseVm({
      is_suspended: true,
      suspended_at: "2026-12-27T12:00:00Z",
      suspension_reason: "unpaid",
      capabilities: {
        can_reset_password: false,
        can_manage_keys: false,
        can_retry: false,
        unavailable_reason: "administratively_suspended",
        ssh_server: "present",
      },
    });

    const unlocked = mergeVmUpdateRecord(locked, {
      id: 1,
      is_delta: true,
      is_suspended: false,
      suspended_at: null,
      suspension_reason: null,
    });

    assert.equal(unlocked.is_suspended, false);
    assert.equal(unlocked.suspended_at, null);
    assert.equal(unlocked.suspension_reason, null);
    assert.equal(unlocked.capabilities?.can_reset_password, true);
    assert.equal(unlocked.capabilities?.can_manage_keys, true);
    assert.equal(unlocked.capabilities?.unavailable_reason, null);
  });

  it("forces capabilities to false even when incoming update carries explicit capabilities while suspended", () => {
    const base = makeBaseVm();
    const merged = mergeVmUpdateRecord(base, {
      id: 1,
      is_delta: false,
      is_suspended: true,
      capabilities: {
        can_reset_password: true,
        can_manage_keys: true,
        can_retry: true,
        unavailable_reason: null,
        ssh_server: "present",
      },
    });

    assert.equal(merged.capabilities?.can_reset_password, false);
    assert.equal(merged.capabilities?.can_manage_keys, false);
    assert.equal(merged.capabilities?.can_retry, false);
    assert.equal(merged.capabilities?.unavailable_reason, "administratively_suspended");
  });

  it("merges multi-source locks and stays suspended when one scope is removed", () => {
    const base = makeBaseVm({
      is_suspended: true,
      locks: [
        { scope: "admin", reason: "abuse", created_at: "2026-12-27T12:00:00Z" },
        { scope: "external", reason: "unpaid", created_at: "2026-12-27T11:00:00Z" },
      ],
    });

    const partialUnlock = mergeVmUpdateRecord(base, {
      id: 1,
      is_delta: true,
      locks: [{ scope: "external", reason: "unpaid", created_at: "2026-12-27T11:00:00Z" }],
    });

    assert.equal(partialUnlock.is_suspended, true);
    assert.equal(partialUnlock.locks?.length, 1);
    assert.equal(partialUnlock.locks?.[0]?.scope, "external");
    assert.equal(partialUnlock.capabilities?.can_reset_password, false);
  });

  it("merges and clears observed IP addresses on mismatch delta updates", () => {
    const base = makeBaseVm({
      ipv4_address: "10.241.79.50",
      network_status: "waiting",
      network: {
        primary: {
          address: "10.241.79.50",
          family: 4,
          status: "waiting",
        },
        addresses: [
          {
            family: 4,
            address: "10.241.79.50",
            status: "waiting",
            prefix: 24,
            gateway: "10.241.79.1",
          },
        ],
        settings: { prefix: 24, gateway: "10.241.79.1", dns: ["1.1.1.1"], mode: "bridged" },
        summary_status: "waiting",
        observed_at: null,
      },
    });

    const mismatched = mergeVmUpdateRecord(base, {
      id: 1,
      is_delta: true,
      network_status: "mismatch",
      observed_ipv4_address: "10.241.79.40",
      observed_ipv4_addresses: ["10.241.79.40"],
    });

    assert.equal(mismatched.observed_ipv4_address, "10.241.79.40");
    assert.equal(mismatched.network?.primary.observed_address, "10.241.79.40");
    assert.equal(mismatched.network?.addresses?.[0]?.observed_address, "10.241.79.40");
    assert.deepEqual(mismatched.network?.addresses?.[0]?.observed_addresses, ["10.241.79.40"]);

    const cleared = mergeVmUpdateRecord(mismatched, {
      id: 1,
      is_delta: true,
      network_status: "unassigned",
      ipv4_address: null,
      observed_ipv4_address: null,
      observed_ipv4_addresses: [],
    });

    assert.equal(cleared.observed_ipv4_address, null);
    assert.equal(cleared.network?.primary.observed_address, null);
  });
});
