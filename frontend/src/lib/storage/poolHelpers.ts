import type { HostStoragePool, StoragePoolUsage } from "../api/storagePools.ts";

export function shouldShowAllowedInstanceTypes(usage: StoragePoolUsage): boolean {
  return usage === "instances" || usage === "instances_and_volumes";
}

export function filterEligibleRootPoolsForCustomDeploy(
  pools: HostStoragePool[],
  instanceType: "virtual-machine" | "container"
): HostStoragePool[] {
  return pools.filter((pool) => {
    if (!pool.is_active || pool.status !== "created") {
      return false;
    }

    if (!pool.allow_instances || !pool.supports_root) {
      return false;
    }

    if (pool.cutoff_tripped) {
      return false;
    }

    return (
      pool.allowed_instance_types === "both" ||
      pool.allowed_instance_types === instanceType
    );
  });
}
