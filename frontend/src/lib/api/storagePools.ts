import { request } from "./client";

export type StoragePoolUsage = "instances" | "volumes" | "instances_and_volumes";
export type StoragePoolStatus = "created" | "pending" | "missing" | "error";
export type InstanceTypeScope = "both" | "virtual-machine" | "container";

export interface HostStoragePool {
  id: number;
  host_id: number;
  name: string;
  driver: string;
  status: StoragePoolStatus;
  usage: StoragePoolUsage;
  allowed_instance_types: InstanceTypeScope;
  is_default: boolean;
  is_active: boolean;
  needs_review: boolean;
  allow_snapshots: boolean;
  supports_root: boolean;
  allow_instances: boolean;
  allow_custom_volumes: boolean;
  supported_volume_types: string[];
  total_gb: number;
  used_gb: number;
  manual_total_gb: number | null;
  disk_reserve_gb: number | null;
  effective_reserve_gb: number;
  disk_overcommit: number;
  max_physical_usage_percent: number;
  max_volume_size_gb: number | null;
  committed_gb: number;
  free_gb: number;
  max_allocatable_gb: number;
  physical_limit_gb: number;
  cutoff_tripped: boolean;
  zfs_refquota_advisory: boolean;
  synced_at: string | null;
  created_at: string | null;
  updated_at: string | null;
}

export interface UpdateStoragePoolPolicyPayload {
  usage?: StoragePoolUsage;
  allowed_instance_types?: InstanceTypeScope;
  is_active?: boolean;
  allow_snapshots?: boolean;
  manual_total_gb?: number | null;
  disk_reserve_gb?: number | null;
  disk_overcommit?: number;
  max_physical_usage_percent?: number;
  max_volume_size_gb?: number | null;
}

export const storagePoolsApi = {
  async adminGetHostStoragePools(hostId: number): Promise<{ data: HostStoragePool[] }> {
    return request<{ data: HostStoragePool[] }>(`/admin/hosts/${hostId}/storage-pools`);
  },

  async adminUpdateStoragePoolPolicy(
    hostId: number,
    poolId: number,
    payload: UpdateStoragePoolPolicyPayload
  ): Promise<{ message: string; storage_pool: HostStoragePool }> {
    return request<{ message: string; storage_pool: HostStoragePool }>(
      `/admin/hosts/${hostId}/storage-pools/${poolId}`,
      {
        method: "PATCH",
        body: JSON.stringify(payload),
      }
    );
  },

  async adminSetDefaultStoragePool(
    hostId: number,
    poolId: number
  ): Promise<{ message: string; storage_pool: HostStoragePool }> {
    return request<{ message: string; storage_pool: HostStoragePool }>(
      `/admin/hosts/${hostId}/storage-pools/${poolId}/set-default`,
      { method: "POST" }
    );
  },
};
