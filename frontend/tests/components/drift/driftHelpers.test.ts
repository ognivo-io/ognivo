import { describe, it } from "node:test";
import assert from "node:assert/strict";
import {
  formatHeldResourcesSummary,
  formatHeldVolumeSummary,
  formatMissingInDbCliCommand,
  getDriftSeverity,
  isValidDriftReason,
  resolvePrimaryDriftAction,
} from "../../../src/components/drift/driftHelpers.ts";

describe("driftHelpers", () => {
  it("maps all 6 drift kinds to the expected severity", () => {
    assert.equal(getDriftSeverity("orphan_instance"), "critical");
    assert.equal(getDriftSeverity("cleanup_failed"), "critical");
    assert.equal(getDriftSeverity("missing_in_db"), "critical");
    assert.equal(getDriftSeverity("resource_mismatch"), "warning");
    assert.equal(getDriftSeverity("missing_on_host"), "warning");
    assert.equal(getDriftSeverity("state_mismatch"), "info");
    assert.equal(getDriftSeverity("pool_mismatch"), "warning");
    assert.equal(getDriftSeverity("orphan_volume"), "critical");
    assert.equal(getDriftSeverity("volume_missing_on_host"), "critical");
    assert.equal(getDriftSeverity("volume_missing_in_db"), "warning");
    assert.equal(getDriftSeverity("volume_attachment_mismatch"), "warning");
  });

  it("formats incus delete CLI command for missing_in_db", () => {
    assert.equal(
      formatMissingInDbCliCommand("tenant-1", "ghost-vm"),
      "incus delete --project tenant-1 ghost-vm --force"
    );
    assert.equal(
      formatMissingInDbCliCommand("", "ghost-vm"),
      "incus delete --project default ghost-vm --force"
    );
  });

  it("resolves primary actions per drift kind and state", () => {
    assert.equal(
      resolvePrimaryDriftAction({
        kind: "orphan_instance",
        resolved_at: "2026-01-01T00:00:00Z",
        host: { status: "ok" },
        virtual_machine: { id: 1, resources_held: true },
      }),
      null
    );

    assert.equal(
      resolvePrimaryDriftAction({
        kind: "orphan_instance",
        resolved_at: null,
        host: { status: "ok" },
        virtual_machine: { id: 1, resources_held: true },
      }),
      "retry_delete"
    );

    assert.equal(
      resolvePrimaryDriftAction({
        kind: "cleanup_failed",
        resolved_at: null,
        host: { status: "unreachable" },
        virtual_machine: { id: 2, resources_held: true },
      }),
      "confirm_absence"
    );

    assert.equal(
      resolvePrimaryDriftAction({
        kind: "missing_on_host",
        resolved_at: null,
        virtual_machine: { id: 3, resources_held: false },
      }),
      "delete_vm"
    );

    assert.equal(
      resolvePrimaryDriftAction({
        kind: "state_mismatch",
        resolved_at: null,
        virtual_machine: { id: 4, resources_held: false },
      }),
      "sync_state"
    );

    assert.equal(
      resolvePrimaryDriftAction({
        kind: "resource_mismatch",
        resolved_at: null,
        active_plan_change_id: 99,
      }),
      "open_plan_reconciliation"
    );

    assert.equal(
      resolvePrimaryDriftAction({
        kind: "missing_in_db",
        resolved_at: null,
      }),
      null
    );

    assert.equal(
      resolvePrimaryDriftAction({
        kind: "orphan_volume",
        resolved_at: null,
        storage_volume: { id: 10, resources_held: true },
      }),
      "confirm_volume_absence"
    );

    assert.equal(
      resolvePrimaryDriftAction({
        kind: "volume_missing_on_host",
        resolved_at: null,
        storage_volume: { id: 11, resources_held: false },
      }),
      null
    );
  });

  it("validates reason lengths and formats held resources summary", () => {
    assert.equal(isValidDriftReason("no"), false);
    assert.equal(isValidDriftReason("    "), false);
    assert.equal(isValidDriftReason("Verified via incus list"), true);

    assert.equal(
      formatHeldResourcesSummary({
        cpu_cores: 2,
        ram_mb: 2048,
        disk_gb: 20,
        ipv4_address: "192.0.2.10",
        ipv6_address: null,
      }),
      "2 vCPU · 2 GiB RAM · 20 GiB Disk · 192.0.2.10"
    );

    assert.equal(
      formatHeldVolumeSummary({
        label: "data-vol",
        content_type: "block",
        size_gb: 50,
      }),
      "data-vol · 50 GiB block"
    );
  });
});
