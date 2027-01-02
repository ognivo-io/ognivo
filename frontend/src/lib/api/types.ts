/**
 * Shared Domain Types and DTO Interfaces for LXD / Incus Control Plane.
 */

export type HostState = "ok" | "unreachable" | "not_trusted" | "fingerprint_mismatch" | "error";

export interface TestConnectionResponse {
  state?: HostState;
  success: boolean;
  message: string;
  latency_ms?: number;
  server?: string;
  server_version?: string;
  auth?: string;
  is_trusted?: boolean;
  status_code?: number;
  details?: Record<string, unknown>;
}

export interface PanelCertificateMetadata {
  id: number;
  fingerprint: string;
  not_before: string;
  not_after: string;
  status: "active" | "retiring" | "revoked";
  is_expired?: boolean;
  is_expiring_soon?: boolean;
  days_until_expiration?: number;
}

export interface PanelCertificateInfo {
  certificate: PanelCertificateMetadata | null;
  retiring_certificate?: {
    id: number;
    fingerprint: string;
    status: string;
    not_after: string;
  } | null;
  pending_retrust_hosts_count: number;
}

export interface HostMaxInstanceLimits {
  cpu_cores: number;
  ram_mb: number;
  disk_gb: number;
}

export interface TenantHost {
  id: number;
  name: string;
  region?: string | null;
  driver: "incus" | "lxd" | "fake" | string;
  is_active: boolean;
  status?: HostState;
  volumes_supported?: boolean;
  max_volume_gb?: {
    block: number;
    filesystem: number;
  };
  max_instance?: HostMaxInstanceLimits;
  ip_families_available?: (4 | 6)[];
}

export interface HostDiscoveredNetwork {
  name: string;
  type: string;
  managed: boolean;
  addresses: string[];
  recommended_modes: string[];
}

export interface HostDiscoveredStoragePool {
  name: string;
  driver: string;
  status: string;
}

export interface HostResourcesResponse {
  reachable: boolean;
  networks: HostDiscoveredNetwork[];
  storage_pools: HostDiscoveredStoragePool[];
}

export interface HostResourceCapacityMetrics {
  total: number;
  reserved?: number;
  usable?: number;
  committed: number;
  free: number;
  overcommit?: number;
  max_allocatable?: number;
}

export interface HostCapacityDetails {
  source: "discovered" | "manual" | "unknown" | string;
  synced_at?: string | null;
  cpu: HostResourceCapacityMetrics;
  ram: HostResourceCapacityMetrics;
  disk: HostResourceCapacityMetrics;
}

export interface HostMetricsHealth {
  last_success_at: string | null;
  last_error_at: string | null;
  last_error: string | null;
  last_duration_ms: number | null;
  consecutive_failures: number;
  backoff_until: string | null;
}

export interface HostNode extends TenantHost {
  endpoint_url?: string;
  server_version?: string | null;
  server_fingerprint?: string | null;
  status?: HostState;
  needs_retrust?: boolean;
  last_checked_at?: string | null;
  metrics_health?: HostMetricsHealth | null;
  has_token?: boolean;
  token?: string | null;
  total_cpu_cores: number;
  total_ram_mb: number;
  cpu_overcommit?: number;
  ram_overcommit?: number;
  storage_pools_count?: number;
  pending_storage_pools_count?: number;
  capacity_source?: "discovered" | "manual" | "unknown" | string;
  capacity_synced_at?: string | null;
  capacity?: HostCapacityDetails;
  virtual_machines_count?: number;
  ip_pools_count?: number;
  unresolved_drifts_count?: number;
  auto_attach_images?: boolean;
  created_at?: string;
  updated_at?: string;
}

export interface QuotaGroup {
  id: number;
  name: string;
  description: string | null;
  is_default: boolean;
  max_vms: number;
  max_cpu_cores: number;
  max_ram_mb: number;
  max_storage_gb: number;
  max_volumes?: number;
  max_volume_storage_gb?: number;
  max_ips: number;
  max_snapshots: number;
  users_count?: number;
  created_at: string;
}

export type TwoFactorMethod = "totp" | "email";

export interface TwoFactorMethodOption {
  method: TwoFactorMethod;
  recommended: boolean;
  available: boolean;
}

export interface TwoFactorStatusResponse {
  enabled: boolean;
  method: TwoFactorMethod | null;
  confirmed_at: string | null;
  last_used_at: string | null;
  pending_method: TwoFactorMethod | null;
  recovery_codes_remaining: number;
  smtp_configured: boolean;
  available_methods: TwoFactorMethodOption[];
}

export interface TwoFactorLoginResponse {
  two_factor_required?: boolean;
  method?: TwoFactorMethod;
  recovery_code_allowed?: boolean;
  masked_email?: string | null;
  expires_at?: string | null;
  resend_available_at?: string | null;
  user?: User;
  recovery_codes_remaining?: number;
}

export type SuspensionSource = "admin" | "external" | "system";

export type VmLockScope = "admin" | "external" | "account";

export interface VmLock {
  scope: VmLockScope;
  reason: VmSuspensionReason;
  created_at: string | null;
  note?: string | null;
  created_by_id?: number | null;
  created_by_source?: SuspensionSource | null;
}

export type VmSuspensionReason =
  | "unpaid"
  | "abuse"
  | "security"
  | "manual"
  | "account_suspended";

export type UserStatusReason = "unpaid" | "abuse" | "security" | "manual";

export interface User {
  id: number;
  name: string;
  email: string;
  status?: "active" | "suspended" | "inactive" | "pending" | "deleting" | "deletion_failed";
  status_reason?: UserStatusReason | null;
  email_verified_at?: string | null;
  project_name?: string | null;
  quota_group_id?: number | null;
  quota_group?: QuotaGroup | null;
  roles?: { id?: number; name: string }[];
  two_factor_enabled?: boolean | null;
  two_factor_method?: TwoFactorMethod | null;
  created_at: string;
}

export interface UserQuota {
  id?: number;
  user_id?: number;
  max_vms: number;
  max_cpu_cores: number;
  max_ram_mb: number;
  max_storage_gb: number;
  max_volumes?: number;
  max_volume_storage_gb?: number;
  max_ips: number;
  max_snapshots: number;
}

export interface StorageVolumeAttachment {
  virtual_machine_id: number;
  virtual_machine_name?: string | null;
  device_name: string;
  mount_path: string | null;
  readonly: boolean;
  status: "attaching" | "attached" | "detaching" | "failed";
  error?: string | null;
}

export interface StorageVolume {
  id: number;
  user_id: number;
  user_email?: string;
  host_id: number;
  host_name?: string;
  host_driver?: string;
  host_storage_pool_id?: number;
  storage_pool?: {
    id: number;
    name: string;
    driver: string;
  } | null;
  label: string;
  incus_name?: string;
  incus_project?: string;
  content_type: "block" | "filesystem";
  size_gb: number;
  status: "creating" | "available" | "resizing" | "deleting" | "failed";
  resources_held?: boolean;
  error?: string | null;
  attachment: StorageVolumeAttachment | null;
  created_at?: string | null;
  updated_at?: string | null;
}

export interface QuotaResponse {
  user?: {
    id: number;
    name: string;
    email: string;
  };
  quota: UserQuota;
  usage: {
    vms: number;
    cpu_cores: number;
    ram_mb: number;
    disk_gb: number;
    volumes?: number;
    volume_storage_gb?: number;
    snapshots?: number;
    ips?: number;
  };
  available: {
    vms: number;
    cpu_cores: number;
    ram_mb: number;
    disk_gb: number;
    volumes?: number;
    volume_storage_gb?: number;
    snapshots?: number;
    ips?: number;
  };
  filters?: {
    host_id?: number | null;
    status?: string | null;
    search?: string | null;
  };
}

export type VmStatus =
  | "provisioning"
  | "running"
  | "stopped"
  | "suspended"
  | "deleting"
  | "deleted"
  | "failed";

export type VmNetworkStatus =
  | "assigned"
  | "waiting"
  | "observed"
  | "unverified"
  | "mismatch"
  | "unassigned";

export interface VmNetworkPrimary {
  address: string | null;
  observed_address?: string | null;
  family: number;
  status: VmNetworkStatus | null;
  mac_address?: string | null;
}

export interface VmNetworkSettings {
  prefix?: number | null;
  gateway?: string | null;
  dns?: string[] | null;
  mode?: string | null;
}

export interface VmNetworkAddress {
  family: 4 | 6;
  address: string;
  observed_address?: string | null;
  observed_addresses?: string[];
  status: string | null;
  prefix: number | null;
  gateway: string | null;
}

export interface VmNetworkFamilySettings {
  prefix: number | null;
  gateway: string | null;
  dns: string[];
  mode: string | null;
}

export interface VmNetwork {
  primary: VmNetworkPrimary;
  addresses?: VmNetworkAddress[];
  settings: VmNetworkSettings;
  settings_by_family?: Record<string, VmNetworkFamilySettings>;
  summary_status?: string | null;
  observed_at: string | null;
}

export type VmAccessMethod = "exec" | "cloud_init" | "none";

export type VmAccessStatus = "pending" | "applied" | "applied_unverified" | "failed";

export type VmAccessUnavailableReason =
  | "not_running"
  | "no_agent"
  | "access_pending"
  | "administratively_suspended";

export type VmPasswordMode = "generate" | "custom" | "none";

export interface VmAccessCapabilities {
  can_reset_password: boolean;
  can_manage_keys: boolean;
  can_retry: boolean;
  unavailable_reason: VmAccessUnavailableReason | string | null;
  ssh_server: SshServerMode | string | null;
}

export interface VmAttachedSshKey {
  id: number;
  name: string;
  fingerprint: string;
}

export interface VmActionResponse {
  message: string;
  virtual_machine: VirtualMachine;
  generated_password?: string;
  password_already_revealed?: boolean;
}

export interface VirtualMachine {
  id: number;
  user_id: number;
  host_id: number | null;
  host?: HostNode | null;
  name: string;
  incus_project: string;
  instance_type: "virtual-machine" | "container";
  status: VmStatus;
  resources_held?: boolean;
  is_suspended?: boolean;
  suspended_at?: string | null;
  suspension_reason?: VmSuspensionReason | null;
  suspension_note?: string | null;
  suspended_by_id?: number | null;
  suspended_by_source?: SuspensionSource | null;
  locks?: VmLock[];
  unresolved_drifts_count?: number;
  failure_reason?: string | null;
  cpu_cores: number;
  ram_mb: number;
  disk_gb: number;
  vps_plan?: {
    id: number;
    name: string;
    slug: string;
    version_id: number;
    version: number;
    is_current_version: boolean;
    auto_snapshot_frequency?: AutoSnapshotFrequency | string | null;
    auto_snapshot_retention?: number | null;
  } | null;
  network_limits?: {
    download_mbps: number | null;
    upload_mbps: number | null;
    applicable: boolean;
  } | null;
  os_image: string;
  os_image_alias?: string;
  access_method?: VmAccessMethod | string | null;
  access_status?: VmAccessStatus | string | null;
  access_error?: string | null;
  access_warnings?: string[] | null;
  access_applied_at?: string | null;
  default_user?: string | null;
  credential_revision?: number;
  ssh_password_auth?: boolean;
  ssh_keys?: VmAttachedSshKey[];
  capabilities?: VmAccessCapabilities;
  ipv4_address: string | null;
  ipv6_address: string | null;
  observed_ipv4_address?: string | null;
  observed_ipv6_address?: string | null;
  observed_ipv4_addresses?: string[];
  observed_ipv6_addresses?: string[];
  mac_address?: string | null;
  network_status?: VmNetworkStatus | null;
  ipv6_network_status?: string | null;
  network?: VmNetwork;
  created_at: string;
  updated_at: string;
  user?: {
    id: number;
    name: string;
    email: string;
  };
}

export type VmSnapshotStatus = "creating" | "ready" | "restoring" | "deleting" | "failed";

export interface VmSnapshot {
  id: number;
  virtual_machine_id?: number;
  virtual_machine?: {
    id: number;
    name: string;
    incus_project?: string;
    status?: string;
  };
  user_id?: number;
  user?: {
    id: number;
    name: string;
    email: string;
  };
  name: string;
  source: "manual" | "scheduled" | string;
  status: VmSnapshotStatus | string;
  size_bytes: number | null;
  will_discard_newer_snapshots?: boolean;
  newer_snapshots_to_discard?: string[];
  has_attached_volumes?: boolean;
  error?: string | null;
  created_at?: string;
  updated_at?: string;
}

export interface VmSnapshotMeta {
  used: number;
  max_snapshots: number;
  remaining: number;
  auto_snapshots?: {
    enabled: boolean;
    frequency: AutoSnapshotFrequency | string | null;
    retention: number | null;
    scheduled_count: number;
    next_run_at: string | null;
  };
  current_page?: number;
  last_page?: number;
  per_page?: number;
  total?: number;
}

export interface VmSnapshotsResponse {
  data: VmSnapshot[];
  meta: VmSnapshotMeta;
  current_page?: number;
  last_page?: number;
  per_page?: number;
  total?: number;
}

export interface SnapshotListResponse {
  data: VmSnapshot[];
  meta?: VmSnapshotMeta;
  current_page?: number;
  last_page?: number;
  per_page?: number;
  total?: number;
}

export interface CreateSnapshotPayload {
  name: string;
}

export interface SnapshotActionResponse {
  message: string;
  snapshot: VmSnapshot;
  data: VmSnapshot;
}

export interface PaginationMeta {
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
  from?: number | null;
  to?: number | null;
}

export interface PaginatedResponse<T> {
  data: T[];
  meta?: PaginationMeta;
  current_page: number;
  last_page: number;
  per_page?: number;
  total: number;
}

export interface MetaPaginatedResponse<T> {
  data: T[];
  meta: PaginationMeta;
}

export interface IpPoolUtilization {
  total: number;
  allocated: number;
  cooling: number;
  free: number;
  percent: number;
  has_free: boolean;
  capped: boolean;
}

export interface TenantIpPool {
  id: number;
  name: string;
  host_id: number | null;
  ip_version: 4 | 6;
  free: boolean;
}

export interface IpPool {
  id: number;
  name: string;
  cidr?: string;
  subnet?: string;
  first_usable?: string;
  last_usable?: string;
  parent_interface?: string;
  network_mode?: string;
  gateway?: string | null;
  dns_servers?: string[] | null;
  excluded_ips?: string[] | null;
  ip_version?: 4 | 6;
  is_public?: boolean;
  active?: boolean;
  cooldown_seconds?: number;
  host_id?: number | null;
  host?: HostNode | null;
  vlan_id?: number | null;
  description?: string | null;
  free?: boolean;
  utilization?: IpPoolUtilization;
  total_ips?: number;
  total_usable?: number;
  free_ips?: number;
  allocated_ips?: number;
  cooling_ips?: number;
}

export type IpPoolAddressState = "free" | "allocated" | "cooling" | "excluded";
export type IpPoolAddressEntryState = IpPoolAddressState | "out_of_range";

export interface IpPoolAddressAllocation {
  id: number;
  mac_address: string | null;
  status: string;
  allocated_at: string | null;
  released_at: string | null;
  virtual_machine: { id: number; name: string; status: string } | null;
  user: { id: number; name: string; email: string } | null;
}

export interface IpPoolAddressEntry {
  ip: string;
  state: IpPoolAddressEntryState;
  is_gateway: boolean;
  cooldown_remaining_seconds: number;
  allocation: IpPoolAddressAllocation | null;
}

export interface IpPoolAddressesResponse {
  pool: IpPool;
  data: IpPoolAddressEntry[];
  meta: PaginationMeta;
}

export interface PreflightCheck {
  name: string;
  ok: boolean;
  hint: string;
  advisory?: boolean;
}

export interface IpAllocation {
  id: number;
  pool_id: number;
  virtual_machine_id: number | null;
  user_id: number | null;
  address: string;
  ip_string?: string;
  ip_version?: 4 | 6;
  mac_address: string;
  status: "allocated" | "cooling";
  cooldown_remaining_seconds?: number;
  allocated_at?: string | null;
  released_at?: string | null;
  pool?: IpPool;
  virtual_machine?: VirtualMachine | null;
  user?: {
    id: number;
    name: string;
    email: string;
  } | null;
  created_at?: string;
  updated_at?: string;
}

export interface AdminUserItem {
  id: number;
  name: string;
  email: string;
  status: "active" | "suspended" | "inactive" | "pending" | "deleting" | "deletion_failed";
  status_reason?: UserStatusReason | null;
  status_note?: string | null;
  status_changed_at?: string | null;
  status_changed_by_id?: number | null;
  status_changed_by_source?: SuspensionSource | null;
  email_verified_at?: string | null;
  project_name?: string | null;
  created_at: string;
  roles: { id: number; name: string }[];
  quota_group_id?: number | null;
  quota_group?: QuotaGroup | null;
  quota?: UserQuota;
  virtual_machines_count?: number;
  ip_allocations_count?: number;
  two_factor_enabled?: boolean;
  two_factor_method?: TwoFactorMethod | null;
}

export interface AdminStats {
  total_users: number;
  active_hosts: number;
  total_vms: number;
  running_vms: number;
  allocated_cpu_cores: number;
  allocated_ram_mb: number;
  allocated_disk_gb: number;
  total_ips: number;
  allocated_ips: number;
  total_snapshots?: number;
  total_pools?: number;
}

export interface SmtpSettings {
  enabled: boolean;
  host: string | null;
  port: number;
  encryption: "tls" | "ssl" | "none";
  username: string | null;
  password?: string | null;
  has_password?: boolean;
  from_address: string | null;
  from_name: string | null;
}

export interface SystemSettings {
  registration_enabled: boolean;
  registration_verification_enabled?: boolean;
  allow_virtual_machines: boolean;
  allow_containers: boolean;
  allow_tenant_cloud_init?: boolean;
  allow_tenant_custom_resources?: boolean;
  frontend_url?: string;
  smtp?: SmtpSettings;
  metrics_enabled?: boolean;
  metrics_interval_seconds?: number;
  metrics_retention_days?: number;
  metrics_available_ranges?: Array<"1h" | "6h" | "24h" | "7d" | "30d">;
  email_two_factor_users_count?: number;
  confirm_disable_smtp_with_email_2fa?: boolean;
}

export interface SetupWizardStepStatus {
  completed: boolean;
  skippable: boolean;
}

export interface SetupWizardStatusResponse {
  completed_at: string | null;
  dismissed_at: string | null;
  is_finished: boolean;
  steps: {
    platform_settings: boolean;
    smtp: boolean;
    images: boolean;
    compute_node: boolean;
    default_quota_group: boolean;
  };
  counts: {
    images_count: number;
    usable_images_count: number;
    hosts_count: number;
    ip_pools_count: number;
    storage_pools_count: number;
  };
  registration_enabled: boolean;
  registration_verification_enabled: boolean;
  smtp_configured: boolean;
  default_quota_group_id: number | null;
}

export type SshServerMode = "present" | "install" | "absent";

export type CapabilitiesSource = "declared" | "discovered" | "probed" | "unknown";

export type ImageInstanceType = "container" | "virtual-machine";

export interface ImageTypeProfileItem {
  id: number;
  image_id: number;
  instance_type: ImageInstanceType;
  has_cloud_init: boolean;
  cloud_init_alias_override: string | null;
  has_agent: boolean;
  agent_requires_cdrom: boolean;
  ssh_server: SshServerMode;
  default_user: string | null;
  capabilities_source: CapabilitiesSource;
  is_usable: boolean;
  can_exec: boolean;
  initial_access_method: string | null;
  supports_post_create_access: boolean;
  created_at?: string | null;
  updated_at?: string | null;
}

export interface RemoteDiscoveredTypeInfo {
  available: boolean;
  default_variant_exists: boolean;
  cloud_variant_exists: boolean;
  requirements: Record<string, string>;
  agent_requires_cdrom: boolean;
  suggested_has_cloud_init: boolean;
  suggested_cloud_init_alias_override: string | null;
  suggested_has_agent: boolean | null;
  suggested_default_user: string | null;
  suggested_ssh_server: SshServerMode | null;
  discovered_metadata: Record<string, unknown>;
}

export interface ImageItem {
  id: number;
  name: string;
  alias: string;
  source: string;
  protocol: string;
  os_type: "linux" | "windows" | "bsd" | "other";
  enabled: boolean;
  active_vms_count?: number;
  hosts?: HostNode[];
  host_ids?: number[];
  profiles?: ImageTypeProfileItem[];
  usable_types?: string[];
  attached?: boolean;
  created_at?: string;
  updated_at?: string;
}

export interface RemoteImageValidationResult {
  valid: boolean;
  error?: string | null;
  architectures?: string[];
  matched_alias?: string | null;
  metadata?: Record<string, unknown>;
  types?: Record<string, RemoteDiscoveredTypeInfo>;
}

export interface CursorPage<T> {
  data: T[];
  next_cursor: string | null;
  per_page?: number;
  total?: number;
}

export interface ImageCatalogFilter {
  search?: string;
  os_type?: string;
  protocol?: string;
  enabled?: boolean;
}

export interface ImageFilterOp {
  action: "attach" | "detach";
  filter: ImageCatalogFilter;
}

export type ImageSelectionPayload =
  | { mode: "all" }
  | { mode: "selected"; ids: number[] }
  | { mode: "filter"; filter: ImageCatalogFilter; exclude_ids?: number[] }
  | {
      mode: "delta";
      filter_ops?: ImageFilterOp[];
      attach_ids?: number[];
      detach_ids?: number[];
    };

export interface ImageCatalogCounts {
  filtered: {
    catalog: number;
    attached: number | null;
  };
  overall: {
    catalog: number;
    attached: number | null;
  };
}

export interface AdminImagesResponse extends CursorPage<ImageItem> {
  per_page: number;
  counts: ImageCatalogCounts;
}

export interface PreviewImageDetachItem {
  id: number;
  name: string;
  instance_count: number;
}

export interface PreviewImageDetachResponse {
  attached: number;
  detached: number;
  total_instances: number;
  images: PreviewImageDetachItem[];
}

export interface AuditActor {
  kind: "you" | "platform_admin" | "system";
  impersonator?: string;
  impersonator_label?: string;
}

export interface AuditEntry {
  id: number;
  occurred_at: string;
  action: string;
  outcome: "success" | "denied" | "failed";
  subject_type: string | null;
  subject_id: string | null;
  subject_label: string | null;
  actor: AuditActor;
  ip: string | null;
  user_agent: string | null;
  context: Record<string, unknown> | null;
}

export interface AdminAuditEntry {
  id: number;
  occurred_at: string;
  request_id: string | null;
  operation_id: number | null;
  actor_type: "user" | "system" | "job" | string;
  actor_id: number | null;
  actor_label: string | null;
  impersonator_id: number | null;
  tenant_user_id: number | null;
  action: string;
  outcome: "success" | "denied" | "failed";
  subject_type: string | null;
  subject_id: string | null;
  subject_label: string | null;
  ip: string | null;
  user_agent: string | null;
  visibility: "tenant" | "admin" | string;
  context: Record<string, unknown> | null;
}

export interface AuditFilters {
  category?: string;
  action?: string;
  outcome?: "success" | "denied" | "failed" | "";
  from?: string;
  to?: string;
  actor_type?: string;
  actor_id?: number | null;
  tenant_user_id?: number | null;
  ip?: string;
  request_id?: string;
  per_page?: number;
  cursor?: string | null;
}

export interface AuditVerifyResponse {
  ok: boolean;
  checked: number;
  first_failed_id: number | null;
}

export type VmMetricsRangeKey = "1h" | "6h" | "24h" | "7d" | "30d";

export interface VmMetricPointDTO {
  ts: number;
  avg: number | null;
  min: number | null;
  max: number | null;
  reason: "gap" | "unavailable" | null;
}

export interface VmMetricSingleSeriesDTO {
  unit: string;
  available: boolean;
  unavailable_reason: string | null;
  points: VmMetricPointDTO[];
}

export interface VmMetricDiskIoSeriesDTO {
  unit: string;
  available: boolean;
  unavailable_reason: string | null;
  read: VmMetricPointDTO[];
  write: VmMetricPointDTO[];
}

export interface VmMetricNetworkSeriesDTO {
  unit: string;
  available: boolean;
  unavailable_reason: string | null;
  rx: VmMetricPointDTO[];
  tx: VmMetricPointDTO[];
}

export interface VmMetricsTotalsDTO {
  cpu_cores: number;
  memory_total_bytes: number;
  disk_total_bytes: number;
}

export interface VmMetricsResponse {
  virtual_machine_id: number;
  instance_type: string;
  status: string;
  range: VmMetricsRangeKey;
  tier: "raw" | "rollup_5m" | "rollup_1h";
  bucket_width_seconds: number;
  refresh_interval_seconds: number;
  available_ranges: VmMetricsRangeKey[];
  last_sample_at: string | null;
  totals: VmMetricsTotalsDTO;
  series: {
    cpu?: VmMetricSingleSeriesDTO;
    memory?: VmMetricSingleSeriesDTO;
    disk_space?: VmMetricSingleSeriesDTO;
    disk_io?: VmMetricDiskIoSeriesDTO;
    network?: VmMetricNetworkSeriesDTO;
  };
}

export type VpsPlanStatus = "draft" | "published" | "archived";

export type VpsPlanVersionStatus = "draft" | "published" | "superseded" | "archived";

export type VpsPlanInstanceType = "virtual-machine" | "container";

export type AutoSnapshotFrequency = "daily" | "weekly";

export interface VpsPlanCatalogVersion {
  id: number;
  version: number;
  cpu_cores: number;
  ram_mb: number;
  disk_gb: number;
  instance_type: VpsPlanInstanceType;
  net_download_mbps: number | null;
  net_upload_mbps: number | null;
  auto_snapshot_frequency?: AutoSnapshotFrequency | string | null;
  auto_snapshot_retention?: number | null;
}

export interface VpsPlanCatalogItem {
  id: number;
  name: string;
  slug: string;
  description: string | null;
  sort_order: number;
  current_version: VpsPlanCatalogVersion | null;
}

export interface VpsPlanVersion {
  id: number;
  vps_plan_id: number;
  version: number | null;
  status: VpsPlanVersionStatus | string;
  cpu_cores: number;
  ram_mb: number;
  disk_gb: number;
  instance_type: VpsPlanInstanceType;
  net_download_mbps: number | null;
  net_upload_mbps: number | null;
  auto_snapshot_frequency?: AutoSnapshotFrequency | string | null;
  auto_snapshot_retention?: number | null;
  change_summary: string | null;
  active_vms_count?: number;
  created_by: number | null;
  published_by: number | null;
  created_at: string | null;
  published_at: string | null;
}

export interface AdminVpsPlan {
  id: number;
  name: string;
  slug: string;
  description: string | null;
  status: VpsPlanStatus | string;
  sort_order: number;
  current_version_id: number | null;
  current_version?: VpsPlanVersion | null;
  draft_version?: VpsPlanVersion | null;
  created_by: number | null;
  updated_by: number | null;
  created_at: string | null;
  updated_at: string | null;
}

export interface VpsPlanUsageItem {
  vps_plan_version_id: number;
  version: number | null;
  status: VpsPlanVersionStatus | string;
  active_vms_count: number;
}

export interface VpsPlanUsageResponse {
  vps_plan_id: number;
  total_active_vms: number;
  versions: VpsPlanUsageItem[];
}

export interface VpsPlanProfilePayload {
  cpu_cores: number;
  ram_mb: number;
  disk_gb: number;
  instance_type: VpsPlanInstanceType;
  net_download_mbps?: number | null;
  net_upload_mbps?: number | null;
  auto_snapshot_frequency?: AutoSnapshotFrequency | null;
  auto_snapshot_retention?: number | null;
  change_summary?: string | null;
}

export interface CreateVpsPlanPayload extends VpsPlanProfilePayload {
  name: string;
  slug?: string | null;
  description?: string | null;
  sort_order?: number;
}

export interface UpdateVpsPlanPayload {
  name?: string;
  slug?: string;
  description?: string | null;
  sort_order?: number;
}

export interface AdminVpsPlanFilters {
  status?: "all" | VpsPlanStatus | string | null;
  search?: string | null;
  page?: number | null;
  per_page?: number | null;
}

export type VpsPlanChangeDirection =
  | "unchanged"
  | "increase"
  | "decrease"
  | "set"
  | "remove";

export type VpsPlanChangeStatus =
  | "pending"
  | "awaiting_authorization"
  | "applying"
  | "completed"
  | "failed"
  | "cancelled"
  | "reconciliation_required";

export type VpsPlanChangeStage =
  | "authorization"
  | "validating"
  | "applying"
  | "verifying"
  | "committing";

export interface VpsPlanChangeBlockingReason {
  code: string;
  message: string;
  kind?: string;
}

export interface VpsPlanChangeChanges {
  cpu: VpsPlanChangeDirection | string;
  ram: VpsPlanChangeDirection | string;
  disk: VpsPlanChangeDirection | string;
  net_download: VpsPlanChangeDirection | string;
  net_upload: VpsPlanChangeDirection | string;
  auto_snapshots?: VpsPlanChangeDirection | string;
}

export interface VpsPlanChangeTarget {
  id: number;
  name: string;
  slug: string;
  description: string | null;
  sort_order: number;
  current_version: VpsPlanCatalogVersion | null;
  selectable: boolean;
  requires_shutdown: boolean;
  changes: VpsPlanChangeChanges | Record<string, string>;
  warnings: string[];
  blocking_reasons: VpsPlanChangeBlockingReason[];
}

export interface VpsPlanChangePreviewEndpoint {
  vps_plan_id: number | null;
  vps_plan_version_id: number | null;
  plan_name: string | null;
  plan_slug: string | null;
  version: number | null;
  cpu_cores: number;
  ram_mb: number;
  disk_gb: number;
  instance_type: VpsPlanInstanceType | string;
  net_download_mbps: number | null;
  net_upload_mbps: number | null;
  auto_snapshot_frequency?: AutoSnapshotFrequency | string | null;
  auto_snapshot_retention?: number | null;
}

export interface VpsPlanChangePreview {
  can_submit: boolean;
  requires_shutdown: boolean;
  from: VpsPlanChangePreviewEndpoint;
  to: VpsPlanChangePreviewEndpoint | null;
  changes: VpsPlanChangeChanges | Record<string, string>;
  warnings: string[];
  blocking_reasons: VpsPlanChangeBlockingReason[];
}

export interface PlanChangePayload {
  vps_plan_id?: number | null;
  vps_plan_version_id?: number | null;
  custom_resources?: {
    cpu_cores: number;
    ram_mb: number;
    disk_gb: number;
  } | null;
}

export interface VpsPlanChangeVersionSummary {
  vps_plan_id: number;
  vps_plan_version_id: number;
  plan_name: string | null;
  plan_slug: string | null;
  version: number | null;
}

export interface VpsPlanChangeResourcesSnapshot {
  cpu_cores: number;
  ram_mb: number;
  disk_gb: number;
  instance_type?: VpsPlanInstanceType | string;
  net_download_mbps: number | null;
  net_upload_mbps: number | null;
}

export interface VpsPlanChange {
  public_id: string;
  virtual_machine_id: number;
  status: VpsPlanChangeStatus | string;
  stage: VpsPlanChangeStage | string | null;
  from_version_id: number | null;
  from: VpsPlanChangeVersionSummary | null;
  to_version_id: number;
  to: VpsPlanChangeVersionSummary | null;
  old_resources: VpsPlanChangeResourcesSnapshot;
  new_resources: VpsPlanChangeResourcesSnapshot;
  error_code: string | null;
  error_message: string | null;
  requested_at: string | null;
  started_at: string | null;
  completed_at: string | null;
  failed_at: string | null;
  created_at: string | null;
}

export interface AdminVpsPlanChangeVersionSummary {
  id: number;
  vps_plan_id: number;
  version: number | null;
  plan_name: string | null;
  plan_slug: string | null;
}

export interface AdminVpsPlanChange {
  id: number;
  public_id: string;
  virtual_machine_id: number;
  user_id: number;
  initiated_by: number | null;
  from_version_id: number | null;
  to_version_id: number;
  old_resources: VpsPlanChangeResourcesSnapshot;
  new_resources: VpsPlanChangeResourcesSnapshot;
  status: VpsPlanChangeStatus | string;
  stage: VpsPlanChangeStage | string | null;
  authorization_ref: string | null;
  driver_name: string | null;
  driver_operation_id: string | null;
  error_code: string | null;
  error_message: string | null;
  requested_at: string | null;
  started_at: string | null;
  completed_at: string | null;
  failed_at: string | null;
  apply_deadline: string | null;
  created_at: string | null;
  updated_at: string | null;
  virtual_machine: {
    id: number;
    name: string;
    incus_project: string;
    status: string;
    user_id: number;
  } | null;
  user: {
    id: number;
    name: string;
    email: string;
  } | null;
  initiator: {
    id: number;
    name: string;
    email: string;
  } | null;
  from_version: AdminVpsPlanChangeVersionSummary | null;
  to_version: AdminVpsPlanChangeVersionSummary | null;
}

export interface AdminVpsPlanChangeFilters {
  status?: "all" | VpsPlanChangeStatus | string | null;
  direction?: "all" | "incoming" | "outgoing" | "internal" | string | null;
  search?: string | null;
  plan_id?: number | null;
  user_id?: number | null;
  vm_id?: number | null;
  page?: number | null;
  per_page?: number | null;
}

export type ResolveAdminPlanChangeAction = "complete" | "fail" | "retry";

export interface ResolveAdminPlanChangePayload {
  action: ResolveAdminPlanChangeAction;
  note?: string | null;
}

export interface SshKeyItem {
  id: number;
  name: string;
  fingerprint: string;
  public_key: string;
  created_at: string;
  updated_at?: string;
}

export type ServiceTokenStatus = "active" | "revoked" | "expired";

export interface ServiceTokenItem {
  id: number;
  name: string;
  token_prefix: string | null;
  description: string | null;
  abilities: string[];
  rate_limit_per_minute: number;
  status: ServiceTokenStatus;
  last_used_at: string | null;
  expires_at: string | null;
  revoked_at: string | null;
  created_at: string | null;
  created_by_user_id: number | null;
  revoked_by_user_id: number | null;
}

export interface CreateServiceTokenPayload {
  name: string;
  description?: string | null;
  abilities: string[];
  rate_limit_per_minute?: number;
  expires_at?: string | null;
}

export interface UpdateServiceTokenPayload {
  name?: string;
  description?: string | null;
  abilities?: string[];
  rate_limit_per_minute?: number;
  expires_at?: string | null;
}

export interface CreateServiceTokenResponse {
  token: ServiceTokenItem;
  plain_text_token: string;
}

export interface WebhookEndpointItem {
  id: number;
  name: string | null;
  description: string | null;
  url: string;
  subscribed_events: string[];
  is_active: boolean;
  failure_count: number;
  created_at: string | null;
  updated_at: string | null;
}

export interface WebhookDeliveryItem {
  id: number;
  event_name: string;
  response_status: number | null;
  attempt: number;
  duration_ms: number | null;
  status: string;
  created_at: string | null;
}

export interface CreateWebhookEndpointPayload {
  name?: string | null;
  description?: string | null;
  url: string;
  subscribed_events: string[];
}

export interface UpdateWebhookEndpointPayload {
  name?: string | null;
  description?: string | null;
  url?: string;
  subscribed_events?: string[];
  is_active?: boolean;
}

export interface CreateWebhookEndpointResponse {
  data: WebhookEndpointItem;
  secret: string;
}
