import test from "node:test";
import assert from "node:assert/strict";
import type { HostStoragePool } from "../../../src/lib/api/storagePools.ts";
import {
  filterEligibleRootPoolsForCustomDeploy,
  shouldShowAllowedInstanceTypes,
} from "../../../src/lib/storage/poolHelpers.ts";

function makePool(overrides: Partial<HostStoragePool> = {}): HostStoragePool {
  return {
    id: 1,
    host_id: 1,
    name: "default",
    driver: "zfs",
    status: "created",
    usage: "instances_and_volumes",
    allowed_instance_types: "both",
    is_default: true,
    is_active: true,
    needs_review: false,
    allow_snapshots: true,
    supports_root: true,
    allow_instances: true,
    allow_custom_volumes: true,
    supported_volume_types: ["filesystem", "block"],
    total_gb: 1000,
    used_gb: 200,
    manual_total_gb: null,
    disk_reserve_gb: null,
    effective_reserve_gb: 0,
    disk_overcommit: 1,
    max_physical_usage_percent: 85,
    max_volume_size_gb: null,
    committed_gb: 100,
    free_gb: 900,
    max_allocatable_gb: 1000,
    physical_limit_gb: 1000,
    cutoff_tripped: false,
    zfs_refquota_advisory: false,
    synced_at: null,
    created_at: null,
    updated_at: null,
    ...overrides,
  };
}

test("shouldShowAllowedInstanceTypes hides selector for volumes-only pools", () => {
  assert.equal(shouldShowAllowedInstanceTypes("instances"), true);
  assert.equal(shouldShowAllowedInstanceTypes("instances_and_volumes"), true);
  assert.equal(shouldShowAllowedInstanceTypes("volumes"), false);
});

test("filterEligibleRootPoolsForCustomDeploy enforces active, healthy, usage, cutoff, and type scope", () => {
  const pools = [
    makePool({ id: 1, name: "ok-vm", allowed_instance_types: "virtual-machine" }),
    makePool({ id: 2, name: "ok-ct", allowed_instance_types: "container" }),
    makePool({ id: 3, name: "volumes-only", usage: "volumes", allow_instances: false }),
    makePool({ id: 4, name: "cutoff", cutoff_tripped: true }),
    makePool({ id: 5, name: "inactive", is_active: false }),
  ];

  assert.deepEqual(
    filterEligibleRootPoolsForCustomDeploy(pools, "virtual-machine").map((p) => p.name),
    ["ok-vm"]
  );
  assert.deepEqual(
    filterEligibleRootPoolsForCustomDeploy(pools, "container").map((p) => p.name),
    ["ok-ct"]
  );
});
