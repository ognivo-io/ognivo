import { request } from "./client";
import { type StorageVolume, type PaginatedResponse } from "./types";

export interface CreateVolumePayload {
  label: string;
  content_type: "block" | "filesystem";
  size_gb: number;
  host_id?: number;
  virtual_machine_id?: number;
  mount_path?: string;
  readonly?: boolean;
}

export interface AttachVolumePayload {
  virtual_machine_id: number;
  mount_path?: string;
  readonly?: boolean;
}

export interface ListVolumesParams {
  user_id?: number;
  host_id?: number;
  host_storage_pool_id?: number;
  virtual_machine_id?: number;
  status?: string;
  content_type?: string;
  attachment_state?: "attached" | "unattached";
  search?: string;
  page?: number;
  per_page?: number;
}

function buildQuery(params: ListVolumesParams = {}): string {
  const qs = new URLSearchParams();
  if (params.user_id) qs.set("user_id", String(params.user_id));
  if (params.host_id) qs.set("host_id", String(params.host_id));
  if (params.host_storage_pool_id) qs.set("host_storage_pool_id", String(params.host_storage_pool_id));
  if (params.virtual_machine_id) qs.set("virtual_machine_id", String(params.virtual_machine_id));
  if (params.status) qs.set("status", params.status);
  if (params.content_type) qs.set("content_type", params.content_type);
  if (params.attachment_state) qs.set("attachment_state", params.attachment_state);
  if (params.search) qs.set("search", params.search);
  if (params.page) qs.set("page", String(params.page));
  if (params.per_page) qs.set("per_page", String(params.per_page));
  const str = qs.toString();
  return str ? `?${str}` : "";
}

export const volumesApi = {
  listVolumes: (params: ListVolumesParams = {}) =>
    request<PaginatedResponse<StorageVolume>>(`/volumes${buildQuery(params)}`),

  listAdminVolumes: (params: ListVolumesParams = {}) =>
    request<PaginatedResponse<StorageVolume>>(`/admin/volumes${buildQuery(params)}`),

  getVolume: (id: number) =>
    request<{ data: StorageVolume }>(`/volumes/${id}`),

  createVolume: (payload: CreateVolumePayload, idempotencyKey?: string) =>
    request<{ data: StorageVolume }>("/volumes", {
      method: "POST",
      body: JSON.stringify(payload),
      headers: idempotencyKey ? { "Idempotency-Key": idempotencyKey } : undefined,
    }),

  attachVolume: (id: number, payload: AttachVolumePayload) =>
    request<{ data: StorageVolume }>(`/volumes/${id}/attach`, {
      method: "POST",
      body: JSON.stringify(payload),
    }),

  detachVolume: (id: number) =>
    request<{ data: StorageVolume }>(`/volumes/${id}/detach`, {
      method: "POST",
    }),

  resizeVolume: (id: number, sizeGb: number) =>
    request<{ data: StorageVolume }>(`/volumes/${id}/resize`, {
      method: "POST",
      body: JSON.stringify({ size_gb: sizeGb }),
    }),

  deleteVolume: (id: number) =>
    request<{ data: StorageVolume }>(`/volumes/${id}`, {
      method: "DELETE",
    }),

  confirmVolumeDeletion: (
    id: number,
    payload: { confirm_volume_absent: boolean; reason: string }
  ) =>
    request<{ message: string }>(`/admin/volumes/${id}/confirm-deletion`, {
      method: "POST",
      body: JSON.stringify(payload),
    }),
};
