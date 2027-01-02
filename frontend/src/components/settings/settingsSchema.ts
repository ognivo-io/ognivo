/**
 * Pure validation helpers, SMTP port defaults, and payload builders
 * for the admin system settings modal.
 */

export type SmtpEncryption = "tls" | "ssl" | "none";

export const DEFAULT_SMTP_PORTS: Record<SmtpEncryption, number> = {
  tls: 587,
  ssl: 465,
  none: 25,
};

export interface AdminSettingsFormValues {
  registrationEnabled: boolean;
  registrationVerificationEnabled: boolean;
  allowVm: boolean;
  allowContainers: boolean;
  allowTenantCloudInit: boolean;
  allowTenantCustomResources: boolean;
  frontendUrl: string;
  metricsEnabled: boolean;
  metricsIntervalSeconds: number | string;
  smtpEnabled: boolean;
  smtpHost: string;
  smtpPort: number | string;
  smtpEncryption: SmtpEncryption;
  smtpUsername: string;
  smtpPassword: string;
  smtpFromAddress: string;
  smtpFromName: string;
}

/** Validates that the metrics collection interval is an integer between 30 and 300 seconds. */
export function isMetricsIntervalValid(value: number | string): boolean {
  const str = String(value).trim();
  if (str === "" || !/^\d+$/.test(str)) {
    return false;
  }
  const num = Number(str);
  return Number.isInteger(num) && num >= 30 && num <= 300;
}

/** Returns the default SMTP port for a given encryption mode. */
export function getDefaultPortForEncryption(enc: SmtpEncryption): number {
  return DEFAULT_SMTP_PORTS[enc];
}

/**
 * Determines whether a virtualization mode toggle can be flipped without leaving
 * both VMs and containers disabled.
 */
export function canToggleVirtualizationMode(
  currentModeEnabled: boolean,
  otherModeEnabled: boolean
): boolean {
  return !(currentModeEnabled && !otherModeEnabled);
}

/** Validates that at least one virtualization mode (VM or container) is enabled. */
export function isVirtualizationConfigValid(
  allowVm: boolean,
  allowContainers: boolean
): boolean {
  return Boolean(allowVm || allowContainers);
}

/** Builds the general platform settings payload without the `smtp` object. */
export function buildGeneralSettingsPayload(values: AdminSettingsFormValues) {
  return {
    registration_enabled: values.registrationEnabled,
    registration_verification_enabled: values.registrationVerificationEnabled,
    allow_virtual_machines: values.allowVm,
    allow_containers: values.allowContainers,
    allow_tenant_cloud_init: values.allowTenantCloudInit,
    allow_tenant_custom_resources: values.allowTenantCustomResources,
    frontend_url: values.frontendUrl.trim() || undefined,
    metrics_enabled: values.metricsEnabled,
    metrics_interval_seconds: isMetricsIntervalValid(values.metricsIntervalSeconds)
      ? Number(values.metricsIntervalSeconds)
      : 60,
  };
}

/** Builds the normalized SMTP sub-object expected by `api.updateAdminSettings`. */
export function buildSmtpSettingsPayload(values: AdminSettingsFormValues) {
  return {
    enabled: values.smtpEnabled,
    host: values.smtpHost.trim() || null,
    port: Number(values.smtpPort) || 587,
    encryption: values.smtpEncryption,
    username: values.smtpUsername.trim() || null,
    password: values.smtpPassword ? values.smtpPassword : null,
    from_address: values.smtpFromAddress.trim() || null,
    from_name: values.smtpFromName.trim() || null,
  };
}

/** Builds the normalized payload expected by `api.updateAdminSettings`. */
export function buildAdminSettingsPayload(values: AdminSettingsFormValues) {
  return {
    ...buildGeneralSettingsPayload(values),
    smtp: buildSmtpSettingsPayload(values),
  };
}
