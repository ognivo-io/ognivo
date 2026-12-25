export interface QuotaLimitsFormValue {
  unlimitedVms: boolean;
  maxVms: number;
  unlimitedCpu: boolean;
  maxCpu: number;
  unlimitedRam: boolean;
  maxRamGb: number;
  unlimitedStorage: boolean;
  maxStorageGb: number;
  unlimitedVolumes: boolean;
  maxVolumes: number;
  unlimitedVolumeStorage: boolean;
  maxVolumeStorageGb: number;
  unlimitedIps: boolean;
  maxIps: number;
  unlimitedSnapshots: boolean;
  maxSnapshots: number;
}

const DEFAULT_QUOTA_FORM_VALUE: QuotaLimitsFormValue = {
  unlimitedVms: false,
  maxVms: 2,
  unlimitedCpu: false,
  maxCpu: 4,
  unlimitedRam: false,
  maxRamGb: 4,
  unlimitedStorage: false,
  maxStorageGb: 80,
  unlimitedVolumes: false,
  maxVolumes: 0,
  unlimitedVolumeStorage: false,
  maxVolumeStorageGb: 0,
  unlimitedIps: false,
  maxIps: 1,
  unlimitedSnapshots: false,
  maxSnapshots: 3,
};

export function quotaRecordToFormValue(
  source?: Partial<{
    max_vms: number;
    max_cpu_cores: number;
    max_ram_mb: number;
    max_storage_gb: number;
    max_volumes: number;
    max_volume_storage_gb: number;
    max_ips: number;
    max_snapshots: number;
  }> | null,
  defaults?: Partial<QuotaLimitsFormValue>
): QuotaLimitsFormValue {
  const base: QuotaLimitsFormValue = {
    ...DEFAULT_QUOTA_FORM_VALUE,
    ...defaults,
  };

  if (!source) {
    return base;
  }

  return {
    unlimitedVms: source.max_vms === -1,
    maxVms: source.max_vms !== undefined && source.max_vms > 0 ? source.max_vms : base.maxVms,
    unlimitedCpu: source.max_cpu_cores === -1,
    maxCpu:
      source.max_cpu_cores !== undefined && source.max_cpu_cores > 0
        ? source.max_cpu_cores
        : base.maxCpu,
    unlimitedRam: source.max_ram_mb === -1,
    maxRamGb:
      source.max_ram_mb !== undefined && source.max_ram_mb > 0
        ? Math.round(source.max_ram_mb / 1024)
        : base.maxRamGb,
    unlimitedStorage: source.max_storage_gb === -1,
    maxStorageGb:
      source.max_storage_gb !== undefined && source.max_storage_gb > 0
        ? source.max_storage_gb
        : base.maxStorageGb,
    unlimitedVolumes: source.max_volumes === -1,
    maxVolumes:
      source.max_volumes !== undefined && source.max_volumes >= 0
        ? source.max_volumes
        : base.maxVolumes,
    unlimitedVolumeStorage: source.max_volume_storage_gb === -1,
    maxVolumeStorageGb:
      source.max_volume_storage_gb !== undefined && source.max_volume_storage_gb >= 0
        ? source.max_volume_storage_gb
        : base.maxVolumeStorageGb,
    unlimitedIps: source.max_ips === -1,
    maxIps: source.max_ips !== undefined && source.max_ips > 0 ? source.max_ips : base.maxIps,
    unlimitedSnapshots: source.max_snapshots === -1,
    maxSnapshots:
      source.max_snapshots !== undefined && source.max_snapshots > 0
        ? source.max_snapshots
        : base.maxSnapshots,
  };
}

export function quotaFormValueToPayload(val: QuotaLimitsFormValue): {
  max_vms: number;
  max_cpu_cores: number;
  max_ram_mb: number;
  max_storage_gb: number;
  max_volumes: number;
  max_volume_storage_gb: number;
  max_ips: number;
  max_snapshots: number;
} {
  return {
    max_vms: val.unlimitedVms ? -1 : val.maxVms,
    max_cpu_cores: val.unlimitedCpu ? -1 : val.maxCpu,
    max_ram_mb: val.unlimitedRam ? -1 : val.maxRamGb * 1024,
    max_storage_gb: val.unlimitedStorage ? -1 : val.maxStorageGb,
    max_volumes: val.unlimitedVolumes ? -1 : val.maxVolumes,
    max_volume_storage_gb: val.unlimitedVolumeStorage ? -1 : val.maxVolumeStorageGb,
    max_ips: val.unlimitedIps ? -1 : val.maxIps,
    max_snapshots: val.unlimitedSnapshots ? -1 : val.maxSnapshots,
  };
}

export function hasPartialVolumeQuota(val: QuotaLimitsFormValue): boolean {
  const countEnabled = val.unlimitedVolumes || val.maxVolumes > 0;
  const storageEnabled = val.unlimitedVolumeStorage || val.maxVolumeStorageGb > 0;
  return countEnabled !== storageEnabled;
}

export function isVolumeQuotaEnabled(
  quota?: { max_volumes?: number; max_volume_storage_gb?: number } | null
): boolean {
  const maxVols = quota?.max_volumes ?? 0;
  const maxVolGb = quota?.max_volume_storage_gb ?? 0;
  return maxVols !== 0 && maxVolGb !== 0;
}

export function shouldShowStorageMenu(
  isAdmin: boolean,
  quotaData?: {
    quota?: { max_volumes?: number; max_volume_storage_gb?: number } | null;
    usage?: { volumes?: number } | null;
  } | null
): boolean {
  if (isAdmin) return true;
  return isVolumeQuotaEnabled(quotaData?.quota) || (quotaData?.usage?.volumes ?? 0) > 0;
}
