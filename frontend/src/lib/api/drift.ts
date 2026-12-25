import { request } from "./client.ts";

export type DriftKind =
  | "orphan_instance"
  | "cleanup_failed"
  | "missing_in_db"
  | "resource_mismatch"
  | "missing_on_host"
  | "state_mismatch"
  | "pool_mismatch"
  | "orphan_volume"
  | "volume_missing_on_host"
  | "volume_missing_in_db"
  | "volume_attachment_mismatch";

export type DriftSeverity = "critical" | "warning" | "info";

export interface DriftReportHost {
  id: number;
  name: string;
  endpoint_url: string;
  status: string;
}

export interface DriftReportVm {
  id: number;
  name: string;
  status: string;
  user_id: number;
  resources_held: boolean;
  cpu_cores: number;
  ram_mb: number;
  disk_gb: number;
  ipv4_address: string | null;
  ipv6_address: string | null;
}

export interface DriftReportVolume {
  id: number;
  label: string;
  incus_name: string;
  incus_project: string;
  content_type: string;
  size_gb: number;
  status: string;
  user_id: number;
  host_storage_pool_id: number;
  resources_held: boolean;
  error: string | null;
}

export interface DriftReportItem {
  id: number;
  host_id: number;
  host: DriftReportHost | null;
  virtual_machine_id: number | null;
  virtual_machine: DriftReportVm | null;
  storage_volume_id: number | null;
  storage_volume: DriftReportVolume | null;
  instance_name: string;
  incus_project: string;
  kind: DriftKind | string;
  severity: DriftSeverity;
  expected_state: string | null;
  actual_state: string | null;
  details: Record<string, unknown> | null;
  can_manual_resolve: boolean;
  active_plan_change_id: number | null;
  resolved_at: string | null;
  created_at: string | null;
  updated_at: string | null;
}

export interface DriftListMeta {
  unresolved_count: number;
  critical_count: number;
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
}

export interface DriftListResponse {
  data: DriftReportItem[];
  meta: DriftListMeta;
}

export interface DriftBadgeResponse {
  count: number;
  critical_count: number;
}

export interface DriftActionResponse {
  outcome?: string;
  message: string;
  drift: DriftReportItem;
}

export interface DriftFilterParams {
  host_id?: number | null;
  kind?: string | null;
  severity?: DriftSeverity | null;
  status?: "unresolved" | "resolved" | "all";
  vm_id?: number | null;
  page?: number;
  per_page?: number;
}

export const driftApi = {
  async getAdminDrifts(params: DriftFilterParams = {}): Promise<DriftListResponse> {
    const query = new URLSearchParams();
    if (params.host_id) query.set("host_id", String(params.host_id));
    if (params.kind) query.set("kind", params.kind);
    if (params.severity) query.set("severity", params.severity);
    if (params.status) query.set("status", params.status);
    if (params.vm_id) query.set("vm_id", String(params.vm_id));
    if (params.page) query.set("page", String(params.page));
    if (params.per_page) query.set("per_page", String(params.per_page));
    const qs = query.toString();

    return request<DriftListResponse>(`/admin/drift${qs ? `?${qs}` : ""}`);
  },

  async getAdminDriftBadge(): Promise<DriftBadgeResponse> {
    return request<DriftBadgeResponse>("/admin/drift/badge", { passive: true });
  },

  async recheckDrift(id: number): Promise<DriftActionResponse> {
    return request<DriftActionResponse>(`/admin/drift/${id}/recheck`, {
      method: "POST",
    });
  },

  async syncDriftState(id: number): Promise<DriftActionResponse> {
    return request<DriftActionResponse>(`/admin/drift/${id}/sync-state`, {
      method: "POST",
    });
  },

  async resolveDrift(id: number, reason: string): Promise<DriftActionResponse> {
    return request<DriftActionResponse>(`/admin/drift/${id}/resolve`, {
      method: "POST",
      body: JSON.stringify({ reason }),
    });
  },
};
