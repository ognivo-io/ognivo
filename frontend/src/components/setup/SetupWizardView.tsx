"use client";

import React, { useCallback, useEffect, useState } from "react";
import { useRouter } from "next/navigation";
import {
  AlertTriangle,
  ArrowLeft,
  ArrowRight,
  CheckCircle2,
  Loader2,
  Server,
  ShieldCheck,
  Sparkles,
  Layers,
  HardDrive,
} from "lucide-react";
import {
  api,
  type HostNode,
  type ImageItem,
  type QuotaGroup,
  type SetupWizardStatusResponse,
  type SystemSettings,
} from "@/lib/api";
import { useAuth } from "@/lib/auth/AuthContext";
import { useI18n } from "@/lib/i18n/I18nContext";
import { useToast } from "@/lib/toast/ToastContext";
import { Stepper } from "@/components/ui/Stepper";
import { ConfirmModal } from "@/components/ui/ConfirmModal";
import { GeneralSettingsTab } from "@/components/settings/GeneralSettingsTab";
import { SmtpSettingsTab } from "@/components/settings/SmtpSettingsTab";
import { useSmtpTest } from "@/components/settings/useSmtpTest";
import {
  type AdminSettingsFormValues,
  type SmtpEncryption,
  buildGeneralSettingsPayload,
  buildSmtpSettingsPayload,
  canToggleVirtualizationMode,
  getDefaultPortForEncryption,
  isMetricsIntervalValid,
  isVirtualizationConfigValid,
} from "@/components/settings/settingsSchema";
import { ImageCatalogForm } from "@/components/images/ImageCatalogForm";
import { HostOnboardingFlow } from "@/components/hosts/HostOnboardingFlow";
import {
  QuotaLimitsFormSection,
  type QuotaLimitsFormValue,
  quotaFormValueToPayload,
  quotaRecordToFormValue,
} from "@/components/quotas/QuotaLimitsFormSection";
import {
  SETUP_WIZARD_STEP_ORDER,
  type SetupWizardStepId,
  getWizardStepStatus,
  resolveInitialWizardStepIndex,
  shouldWarnMissingSmtp,
} from "./setupWizardHelpers";

function settingsToFormValues(settings: SystemSettings): AdminSettingsFormValues {
  return {
    registrationEnabled: settings.registration_enabled,
    registrationVerificationEnabled: settings.registration_verification_enabled ?? true,
    allowVm: settings.allow_virtual_machines,
    allowContainers: settings.allow_containers,
    allowTenantCloudInit: settings.allow_tenant_cloud_init ?? false,
    allowTenantCustomResources: settings.allow_tenant_custom_resources ?? false,
    frontendUrl: settings.frontend_url ?? "",
    metricsEnabled: settings.metrics_enabled ?? true,
    metricsIntervalSeconds: settings.metrics_interval_seconds ?? 60,
    smtpEnabled: settings.smtp?.enabled ?? true,
    smtpHost: settings.smtp?.host ?? "",
    smtpPort: settings.smtp?.port ?? 587,
    smtpEncryption: settings.smtp?.encryption ?? "tls",
    smtpUsername: settings.smtp?.username ?? "",
    smtpPassword: "",
    smtpFromAddress: settings.smtp?.from_address ?? "",
    smtpFromName: settings.smtp?.from_name ?? "",
  };
}

const DEFAULT_QUOTA_FORM: QuotaLimitsFormValue = {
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

/**
 * 6-step resumable, skippable first-run setup wizard for platform administrators.
 */
export function SetupWizardView() {
  const { t } = useI18n();
  const router = useRouter();
  const { toast } = useToast();
  const { setSystemSettings, setSetupRequired, setShowSetupWizardNav } = useAuth();

  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [currentStepIndex, setCurrentStepIndex] = useState(0);
  const [skippedSteps, setSkippedSteps] = useState<Set<SetupWizardStepId>>(new Set());
  const [dismissModalOpen, setDismissModalOpen] = useState(false);

  const [status, setStatus] = useState<SetupWizardStatusResponse | null>(null);
  const [settings, setSettings] = useState<SystemSettings | null>(null);
  const [form, setForm] = useState<AdminSettingsFormValues | null>(null);
  const [smtpDirty, setSmtpDirty] = useState(false);

  const [images, setImages] = useState<ImageItem[]>([]);
  const [showImageForm, setShowImageForm] = useState(true);

  const [hosts, setHosts] = useState<HostNode[]>([]);
  const [showHostForm, setShowHostForm] = useState(true);

  const [defaultQuotaGroup, setDefaultQuotaGroup] = useState<QuotaGroup | null>(null);
  const [quotaName, setQuotaName] = useState(t("setupWizardQuotaDefaultName"));
  const [quotaDesc, setQuotaDesc] = useState(t("setupWizardQuotaDefaultDesc"));
  const [quotaForm, setQuotaForm] = useState<QuotaLimitsFormValue>(DEFAULT_QUOTA_FORM);

  const {
    testRecipient,
    setTestRecipient,
    testingEmail,
    testResult,
    sendTestEmail,
  } = useSmtpTest(t("testEmailSuccess"));

  const refreshStatus = useCallback(async () => {
    const [nextStatus, imagesRes, hostsRes, groupsRes] = await Promise.all([
      api.getAdminSetupStatus(),
      api.adminGetImages({ per_page: 50 }),
      api.adminGetHosts(),
      api.getQuotaGroups({ per_page: 50 }),
    ]);

    setStatus(nextStatus);
    setImages(imagesRes.data ?? []);
    setShowImageForm((imagesRes.data ?? []).length === 0);

    const hostList = hostsRes.data ?? [];
    setHosts(hostList);
    setShowHostForm(hostList.length === 0);

    const defaultGroup =
      (groupsRes.data ?? []).find((g) => g.is_default) ??
      (nextStatus.default_quota_group_id
        ? (groupsRes.data ?? []).find((g) => g.id === nextStatus.default_quota_group_id) ?? null
        : null);

    setDefaultQuotaGroup(defaultGroup);
    if (defaultGroup) {
      setQuotaName(defaultGroup.name);
      setQuotaDesc(defaultGroup.description ?? "");
      setQuotaForm(quotaRecordToFormValue(defaultGroup));
    }

    return nextStatus;
  }, []);

  useEffect(() => {
    let active = true;
    async function init() {
      try {
        setLoading(true);
        setError(null);
        const [settingsRes, initialStatus] = await Promise.all([
          api.getAdminSettings(),
          refreshStatus(),
        ]);
        if (!active) return;
        setSettings(settingsRes.settings);
        setForm(settingsToFormValues(settingsRes.settings));
        setSmtpDirty(false);
        setCurrentStepIndex(
          resolveInitialWizardStepIndex(initialStatus.steps, initialStatus.is_finished)
        );
      } catch (err: unknown) {
        if (!active) return;
        setError(err instanceof Error ? err.message : t("setupWizardLoadFailed"));
      } finally {
        if (active) {
          setLoading(false);
        }
      }
    }
    void init();
    return () => {
      active = false;
    };
  }, [refreshStatus, t]);

  const setField = <K extends keyof AdminSettingsFormValues>(
    key: K,
    value: AdminSettingsFormValues[K]
  ) => {
    setForm((prev) => (prev ? { ...prev, [key]: value } : prev));
  };

  const setSmtpField = <K extends keyof AdminSettingsFormValues>(
    key: K,
    value: AdminSettingsFormValues[K]
  ) => {
    setSmtpDirty(true);
    setField(key, value);
  };

  const handleToggleMode = (mode: "allowVm" | "allowContainers") => {
    if (!form) return;
    const other = mode === "allowVm" ? form.allowContainers : form.allowVm;
    if (!canToggleVirtualizationMode(form[mode], other)) {
      setError(t("atLeastOneModeRequired"));
      return;
    }
    setError(null);
    setField(mode, !form[mode]);
  };

  const handleEncryptionChange = (enc: SmtpEncryption) => {
    setSmtpDirty(true);
    setForm((prev) =>
      prev ? { ...prev, smtpEncryption: enc, smtpPort: getDefaultPortForEncryption(enc) } : prev
    );
  };

  const handleSkipStep = () => {
    const stepId = SETUP_WIZARD_STEP_ORDER[currentStepIndex];
    setSkippedSteps((prev) => new Set(prev).add(stepId));
    setError(null);
    setCurrentStepIndex((prev) => Math.min(SETUP_WIZARD_STEP_ORDER.length - 1, prev + 1));
  };

  const handleSaveStep1 = async () => {
    if (!form) return;
    if (!isVirtualizationConfigValid(form.allowVm, form.allowContainers)) {
      setError(t("atLeastOneModeRequired"));
      return;
    }
    if (!isMetricsIntervalValid(form.metricsIntervalSeconds)) {
      setError(t("metricsIntervalInvalid"));
      return;
    }

    try {
      setSaving(true);
      setError(null);
      const res = await api.updateAdminSettings(buildGeneralSettingsPayload(form));
      setSettings(res.settings);
      setSystemSettings(res.settings);
      await refreshStatus();
      setCurrentStepIndex(1);
    } catch (err: unknown) {
      setError(err instanceof Error ? err.message : t("setupWizardSaveFailed"));
    } finally {
      setSaving(false);
    }
  };

  const handleSaveStep2 = async () => {
    if (!form) return;
    try {
      setSaving(true);
      setError(null);
      const res = await api.updateAdminSettings({ smtp: buildSmtpSettingsPayload(form) });
      setSettings(res.settings);
      setSystemSettings(res.settings);
      setSmtpDirty(false);
      await refreshStatus();
      setCurrentStepIndex(2);
    } catch (err: unknown) {
      setError(err instanceof Error ? err.message : t("setupWizardSaveFailed"));
    } finally {
      setSaving(false);
    }
  };

  const handleWizardTestSmtp = async () => {
    if (!form) return;
    try {
      setError(null);
      if (smtpDirty && form.smtpHost.trim() !== "") {
        const res = await api.updateAdminSettings({ smtp: buildSmtpSettingsPayload(form) });
        setSettings(res.settings);
        setSystemSettings(res.settings);
        setSmtpDirty(false);
        await refreshStatus();
      }
      await sendTestEmail();
    } catch (err: unknown) {
      setError(err instanceof Error ? err.message : t("setupWizardSaveFailed"));
    }
  };

  const handleSaveStep5 = async () => {
    try {
      setSaving(true);
      setError(null);
      const payload = {
        name: quotaName.trim() || t("setupWizardQuotaDefaultName"),
        description: quotaDesc.trim() || undefined,
        is_default: true,
        ...quotaFormValueToPayload(quotaForm),
      };
      if (defaultQuotaGroup) {
        const res = await api.updateQuotaGroup(defaultQuotaGroup.id, payload);
        setDefaultQuotaGroup(res.quota_group);
      } else {
        const res = await api.createQuotaGroup(payload);
        setDefaultQuotaGroup(res.quota_group);
      }
      await refreshStatus();
      setCurrentStepIndex(5);
    } catch (err: unknown) {
      setError(err instanceof Error ? err.message : t("setupWizardSaveFailed"));
    } finally {
      setSaving(false);
    }
  };

  const handleComplete = async () => {
    try {
      setSaving(true);
      setError(null);
      await api.completeAdminSetup();
      setSetupRequired(false);
      setShowSetupWizardNav(false);
      toast.success(t("setupWizardCompleteBtn"));
      router.replace("/instances");
    } catch (err: unknown) {
      setError(err instanceof Error ? err.message : t("setupWizardSaveFailed"));
    } finally {
      setSaving(false);
    }
  };

  const handleDismiss = async () => {
    try {
      setSaving(true);
      setError(null);
      await api.dismissAdminSetup();
      setSetupRequired(false);
      setDismissModalOpen(false);
      router.replace("/instances");
    } catch (err: unknown) {
      setError(err instanceof Error ? err.message : t("setupWizardSaveFailed"));
    } finally {
      setSaving(false);
    }
  };

  if (loading || !status || !form) {
    return (
      <div className="flex items-center justify-center py-20">
        <div className="flex flex-col items-center space-y-3 text-gray-500 dark:text-gray-400">
          <Loader2 className="w-7 h-7 animate-spin text-blue-500" />
          <span className="text-xs font-medium">{t("setupWizardLoading")}</span>
        </div>
      </div>
    );
  }

  const currentStepId = SETUP_WIZARD_STEP_ORDER[currentStepIndex];
  const stepLabels: Record<SetupWizardStepId, string> = {
    platform: t("setupWizardStepPlatform"),
    smtp: t("setupWizardStepSmtp"),
    images: t("setupWizardStepImages"),
    node: t("setupWizardStepNode"),
    quota: t("setupWizardStepQuota"),
    summary: t("setupWizardStepSummary"),
  };

  const stepperItems = SETUP_WIZARD_STEP_ORDER.map((id, idx) => ({
    id,
    label: stepLabels[id],
    status: getWizardStepStatus(id, idx, currentStepIndex, status.steps, skippedSteps),
  }));

  const missingSmtpWarning = shouldWarnMissingSmtp(
    form.registrationVerificationEnabled,
    form.smtpHost
  );

  const summaryRows: Array<{
    stepId: SetupWizardStepId;
    index: number;
    label: string;
    configured: boolean;
  }> = [
    { stepId: "platform", index: 0, label: stepLabels.platform, configured: status.steps.platform_settings },
    { stepId: "smtp", index: 1, label: stepLabels.smtp, configured: status.steps.smtp },
    { stepId: "images", index: 2, label: stepLabels.images, configured: status.steps.images },
    { stepId: "node", index: 3, label: stepLabels.node, configured: status.steps.compute_node },
    { stepId: "quota", index: 4, label: stepLabels.quota, configured: status.steps.default_quota_group },
  ];

  return (
    <div className="max-w-5xl mx-auto space-y-5">
      {/* Header */}
      <div className="bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-800 rounded-3xl p-6 shadow-sm space-y-5">
        <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
          <div className="flex items-start space-x-3">
            <div className="p-2.5 rounded-2xl bg-blue-500/10 text-blue-600 dark:text-blue-400 border border-blue-500/20">
              <Sparkles className="w-5 h-5" />
            </div>
            <div>
              <h1 className="text-lg font-bold text-gray-900 dark:text-white tracking-tight">
                {t("setupWizardTitle")}
              </h1>
              <p className="text-xs text-gray-500 dark:text-gray-400 mt-0.5">
                {t("setupWizardSubtitle")}
              </p>
            </div>
          </div>
          <button
            type="button"
            onClick={() => setDismissModalOpen(true)}
            disabled={saving}
            className="self-start sm:self-auto px-3.5 py-2 rounded-xl border border-gray-200 dark:border-gray-700 text-xs font-semibold text-gray-600 dark:text-gray-300 hover:bg-gray-100 dark:hover:bg-gray-800 transition"
          >
            {t("setupWizardDismissBtn")}
          </button>
        </div>

        <Stepper
          steps={stepperItems}
          currentStepIndex={currentStepIndex}
          variant="bar"
          onStepClick={(idx) => {
            setError(null);
            setCurrentStepIndex(idx);
          }}
        />
      </div>

      {/* Step Body */}
      <div className="bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-800 rounded-3xl p-6 shadow-sm space-y-5">
        {error && (
          <div className="p-3.5 rounded-2xl bg-red-500/10 border border-red-500/20 text-xs text-red-600 dark:text-red-400 flex items-center space-x-2">
            <AlertTriangle className="w-4 h-4 flex-shrink-0" />
            <span>{error}</span>
          </div>
        )}

        {currentStepId === "platform" && (
          <div className="space-y-4">
            <p className="text-xs text-gray-500 dark:text-gray-400">{t("setupWizardStep1Desc")}</p>
            <GeneralSettingsTab
              allowVm={form.allowVm}
              allowContainers={form.allowContainers}
              allowTenantCloudInit={form.allowTenantCloudInit}
              allowTenantCustomResources={form.allowTenantCustomResources}
              registrationEnabled={form.registrationEnabled}
              registrationVerificationEnabled={form.registrationVerificationEnabled}
              frontendUrl={form.frontendUrl}
              metricsEnabled={form.metricsEnabled}
              metricsIntervalSeconds={form.metricsIntervalSeconds}
              metricsRetentionDays={settings?.metrics_retention_days}
              onToggleVm={() => handleToggleMode("allowVm")}
              onToggleContainers={() => handleToggleMode("allowContainers")}
              onToggleTenantCloudInit={() => setField("allowTenantCloudInit", !form.allowTenantCloudInit)}
              onToggleTenantCustomResources={() => setField("allowTenantCustomResources", !form.allowTenantCustomResources)}
              onToggleRegistration={() => setField("registrationEnabled", !form.registrationEnabled)}
              onToggleRegistrationVerification={() => setField("registrationVerificationEnabled", !form.registrationVerificationEnabled)}
              onFrontendUrlChange={(val) => setField("frontendUrl", val)}
              onToggleMetricsEnabled={() => setField("metricsEnabled", !form.metricsEnabled)}
              onMetricsIntervalChange={(val) => setField("metricsIntervalSeconds", val)}
            />
          </div>
        )}

        {currentStepId === "smtp" && (
          <div className="space-y-4">
            <p className="text-xs text-gray-500 dark:text-gray-400">{t("setupWizardStep2Desc")}</p>
            {missingSmtpWarning && (
              <div className="p-3.5 rounded-2xl bg-amber-500/10 border border-amber-500/20 text-xs text-amber-800 dark:text-amber-300 flex items-start space-x-2.5">
                <AlertTriangle className="w-4 h-4 mt-0.5 flex-shrink-0 text-amber-500" />
                <div>
                  <div className="font-bold">{t("setupWizardStep2SmtpWarningTitle")}</div>
                  <p className="mt-0.5 opacity-90">{t("setupWizardStep2SmtpWarningDesc")}</p>
                </div>
              </div>
            )}
            <SmtpSettingsTab
              smtpEnabled={form.smtpEnabled}
              onToggleSmtpEnabled={() => setSmtpField("smtpEnabled", !form.smtpEnabled)}
              smtpHost={form.smtpHost}
              onSmtpHostChange={(val) => setSmtpField("smtpHost", val)}
              smtpPort={form.smtpPort}
              onSmtpPortChange={(val) => setSmtpField("smtpPort", val)}
              smtpEncryption={form.smtpEncryption}
              onEncryptionChange={handleEncryptionChange}
              smtpUsername={form.smtpUsername}
              onSmtpUsernameChange={(val) => setSmtpField("smtpUsername", val)}
              smtpPassword={form.smtpPassword}
              onSmtpPasswordChange={(val) => setSmtpField("smtpPassword", val)}
              hasPassword={settings?.smtp?.has_password ?? false}
              smtpFromAddress={form.smtpFromAddress}
              onSmtpFromAddressChange={(val) => setSmtpField("smtpFromAddress", val)}
              smtpFromName={form.smtpFromName}
              onSmtpFromNameChange={(val) => setSmtpField("smtpFromName", val)}
              testRecipient={testRecipient}
              onTestRecipientChange={setTestRecipient}
              testingEmail={testingEmail}
              testResult={testResult}
              onSendTestEmail={() => void handleWizardTestSmtp()}
            />
          </div>
        )}

        {currentStepId === "images" && (
          <div className="space-y-4">
            <p className="text-xs text-gray-500 dark:text-gray-400">{t("setupWizardStep3Desc")}</p>

            {images.length > 0 && (
              <div className="space-y-2">
                <div className="flex items-center justify-between">
                  <div className="text-xs font-bold text-gray-900 dark:text-white flex items-center space-x-2">
                    <Layers className="w-4 h-4 text-blue-500" />
                    <span>{t("setupWizardStep3ExistingTitle")} ({images.length})</span>
                  </div>
                  {!showImageForm && (
                    <button
                      type="button"
                      onClick={() => setShowImageForm(true)}
                      className="text-xs font-semibold text-blue-600 dark:text-blue-400 hover:underline"
                    >
                      {t("setupWizardStep3AddAnother")}
                    </button>
                  )}
                </div>
                <div className="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                  {images.map((img) => (
                    <div
                      key={img.id}
                      className="p-3 rounded-2xl border border-gray-200 dark:border-gray-800 bg-gray-50/50 dark:bg-gray-800/30 flex items-center justify-between gap-2"
                    >
                      <div className="min-w-0">
                        <div className="text-xs font-bold text-gray-900 dark:text-white truncate">
                          {img.alias}
                        </div>
                        <div className="text-[11px] font-mono text-gray-500 dark:text-gray-400 truncate">
                          {img.name}
                        </div>
                      </div>
                      <span className="px-2 py-0.5 rounded-full text-[10px] font-semibold bg-emerald-500/10 text-emerald-700 dark:text-emerald-300 whitespace-nowrap">
                        {img.profiles?.length ?? 0} {t("setupWizardStep3ProfilesBadge")}
                      </span>
                    </div>
                  ))}
                </div>
              </div>
            )}

            {showImageForm && (
              <div className="border-t border-gray-100 dark:border-gray-800 pt-4">
                <ImageCatalogForm
                  hosts={hosts}
                  embedded
                  onSaved={(_saved, hasProfileError) => {
                    void refreshStatus();
                    if (!hasProfileError) {
                      setShowImageForm(false);
                    }
                  }}
                />
              </div>
            )}
          </div>
        )}

        {currentStepId === "node" && (
          <div className="space-y-4">
            <p className="text-xs text-gray-500 dark:text-gray-400">{t("setupWizardStep4Desc")}</p>

            {hosts.length > 0 && (
              <div className="space-y-2">
                <div className="flex items-center justify-between">
                  <div className="text-xs font-bold text-gray-900 dark:text-white flex items-center space-x-2">
                    <Server className="w-4 h-4 text-indigo-500" />
                    <span>{t("setupWizardStep4ExistingTitle")} ({hosts.length})</span>
                  </div>
                  {!showHostForm && (
                    <button
                      type="button"
                      onClick={() => setShowHostForm(true)}
                      className="text-xs font-semibold text-blue-600 dark:text-blue-400 hover:underline"
                    >
                      {t("setupWizardStep4AddAnother")}
                    </button>
                  )}
                </div>
                <div className="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
                  {hosts.map((host) => (
                    <div
                      key={host.id}
                      className="p-3 rounded-2xl border border-gray-200 dark:border-gray-800 bg-gray-50/50 dark:bg-gray-800/30 flex items-center justify-between gap-2"
                    >
                      <div className="min-w-0">
                        <div className="text-xs font-bold text-gray-900 dark:text-white truncate">
                          {host.name}
                        </div>
                        <div className="text-[11px] font-mono text-gray-500 dark:text-gray-400 truncate">
                          {host.endpoint_url}
                        </div>
                      </div>
                      <div className="text-[10px] text-gray-500 dark:text-gray-400 text-right whitespace-nowrap">
                        <div>{host.ip_pools_count ?? 0} {t("setupWizardStep4IpPools")}</div>
                        <div>{host.storage_pools_count ?? 0} {t("setupWizardStep4StoragePools")}</div>
                      </div>
                    </div>
                  ))}
                </div>
              </div>
            )}

            {showHostForm && (
              <div className="border-t border-gray-100 dark:border-gray-800 pt-4">
                <HostOnboardingFlow
                  embedded
                  onHostCreated={() => {
                    void refreshStatus();
                  }}
                  onHostChanged={() => {
                    void refreshStatus();
                  }}
                  onComplete={() => {
                    void refreshStatus();
                    setShowHostForm(false);
                    setCurrentStepIndex(4);
                  }}
                />
              </div>
            )}
          </div>
        )}

        {currentStepId === "quota" && (
          <div className="space-y-4">
            <p className="text-xs text-gray-500 dark:text-gray-400">{t("setupWizardStep5Desc")}</p>
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
              <div>
                <label className="block text-xs font-semibold text-gray-700 dark:text-gray-300 mb-1">
                  {t("setupWizardQuotaNameLabel")}
                </label>
                <input
                  type="text"
                  value={quotaName}
                  onChange={(e) => setQuotaName(e.target.value)}
                  className="w-full px-3.5 py-2 rounded-xl bg-gray-50 dark:bg-gray-800/60 border border-gray-200 dark:border-gray-700 text-xs text-gray-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-blue-500"
                />
              </div>
              <div>
                <label className="block text-xs font-semibold text-gray-700 dark:text-gray-300 mb-1">
                  {t("setupWizardQuotaDescLabel")}
                </label>
                <input
                  type="text"
                  value={quotaDesc}
                  onChange={(e) => setQuotaDesc(e.target.value)}
                  className="w-full px-3.5 py-2 rounded-xl bg-gray-50 dark:bg-gray-800/60 border border-gray-200 dark:border-gray-700 text-xs text-gray-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-blue-500"
                />
              </div>
            </div>
            <QuotaLimitsFormSection value={quotaForm} onChange={setQuotaForm} columns={4} />
          </div>
        )}

        {currentStepId === "summary" && (
          <div className="space-y-5">
            <div>
              <h2 className="text-sm font-bold text-gray-900 dark:text-white">
                {t("setupWizardSummaryTitle")}
              </h2>
              <p className="text-xs text-gray-500 dark:text-gray-400 mt-0.5">
                {t("setupWizardSummaryDesc")}
              </p>
            </div>

            <div className="space-y-2">
              {summaryRows.map((row) => (
                <div
                  key={row.stepId}
                  className="flex items-center justify-between p-3.5 rounded-2xl border border-gray-200 dark:border-gray-800 bg-gray-50/50 dark:bg-gray-800/30"
                >
                  <div className="flex items-center space-x-2.5">
                    {row.configured ? (
                      <CheckCircle2 className="w-4 h-4 text-emerald-500" />
                    ) : (
                      <AlertTriangle className="w-4 h-4 text-amber-500" />
                    )}
                    <span className="text-xs font-semibold text-gray-900 dark:text-white">
                      {row.label}
                    </span>
                  </div>
                  <div className="flex items-center space-x-3">
                    <span
                      className={`text-[11px] font-semibold px-2 py-0.5 rounded-full ${
                        row.configured
                          ? "bg-emerald-500/10 text-emerald-700 dark:text-emerald-300"
                          : "bg-amber-500/10 text-amber-700 dark:text-amber-300"
                      }`}
                    >
                      {row.configured ? t("setupWizardStatusConfigured") : t("setupWizardStatusSkipped")}
                    </span>
                    <button
                      type="button"
                      onClick={() => setCurrentStepIndex(row.index)}
                      className="text-xs font-semibold text-blue-600 dark:text-blue-400 hover:underline"
                    >
                      {t("setupWizardJumpToStep")}
                    </button>
                  </div>
                </div>
              ))}
            </div>

            <div className="p-4 rounded-2xl bg-blue-500/5 border border-blue-500/20 text-xs text-blue-900 dark:text-blue-200 space-y-1">
              <div className="font-bold flex items-center space-x-2">
                <ShieldCheck className="w-4 h-4 text-blue-500" />
                <span>{t("setupWizardRegistrationNoticeTitle")}</span>
              </div>
              <p>
                {status.registration_enabled
                  ? t("setupWizardRegistrationOpenNotice")
                  : t("setupWizardRegistrationClosedNotice")}
              </p>
            </div>

            <div className="p-4 rounded-2xl bg-amber-500/5 border border-amber-500/20 text-xs text-amber-900 dark:text-amber-200 space-y-2">
              <div className="font-bold flex items-center space-x-2">
                <HardDrive className="w-4 h-4 text-amber-500" />
                <span>{t("setupWizardBackupTitle")}</span>
              </div>
              <p className="opacity-90">{t("setupWizardBackupDesc")}</p>
              <ul className="list-disc pl-5 space-y-1 font-mono text-[11px]">
                <li>{t("setupWizardBackupItemEnv")}</li>
                <li>{t("setupWizardBackupItemCerts")}</li>
                <li>{t("setupWizardBackupItemDb")}</li>
              </ul>
            </div>
          </div>
        )}

        {/* Footer Navigation */}
        <div className="pt-4 border-t border-gray-100 dark:border-gray-800 flex items-center justify-between gap-3">
          <div>
            {currentStepIndex > 0 && (
              <button
                type="button"
                onClick={() => {
                  setError(null);
                  setCurrentStepIndex((prev) => Math.max(0, prev - 1));
                }}
                disabled={saving}
                className="inline-flex items-center space-x-1.5 px-4 py-2 rounded-xl border border-gray-200 dark:border-gray-700 text-xs font-semibold text-gray-700 dark:text-gray-200 hover:bg-gray-100 dark:hover:bg-gray-800 transition"
              >
                <ArrowLeft className="w-3.5 h-3.5" />
                <span>{t("setupWizardBackBtn")}</span>
              </button>
            )}
          </div>

          <div className="flex items-center space-x-2.5">
            {currentStepId !== "platform" && currentStepId !== "summary" && (
              <button
                type="button"
                onClick={handleSkipStep}
                disabled={saving}
                className="px-4 py-2 rounded-xl text-xs font-semibold text-gray-600 dark:text-gray-400 hover:bg-gray-100 dark:hover:bg-gray-800 transition"
              >
                {t("setupWizardSkipBtn")}
              </button>
            )}

            {currentStepId === "platform" && (
              <button
                type="button"
                onClick={() => void handleSaveStep1()}
                disabled={saving}
                className="inline-flex items-center space-x-1.5 px-5 py-2 rounded-xl bg-blue-600 hover:bg-blue-500 text-white text-xs font-semibold shadow-md shadow-blue-500/20 transition disabled:opacity-50"
              >
                {saving && <Loader2 className="w-3.5 h-3.5 animate-spin" />}
                <span>{t("setupWizardSaveAndContinueBtn")}</span>
                <ArrowRight className="w-3.5 h-3.5" />
              </button>
            )}

            {currentStepId === "smtp" && (
              <button
                type="button"
                onClick={() => void handleSaveStep2()}
                disabled={saving}
                className="inline-flex items-center space-x-1.5 px-5 py-2 rounded-xl bg-blue-600 hover:bg-blue-500 text-white text-xs font-semibold shadow-md shadow-blue-500/20 transition disabled:opacity-50"
              >
                {saving && <Loader2 className="w-3.5 h-3.5 animate-spin" />}
                <span>{t("setupWizardSaveAndContinueBtn")}</span>
                <ArrowRight className="w-3.5 h-3.5" />
              </button>
            )}

            {(currentStepId === "images" || currentStepId === "node") && (
              <button
                type="button"
                onClick={() => setCurrentStepIndex((prev) => prev + 1)}
                disabled={saving}
                className="inline-flex items-center space-x-1.5 px-5 py-2 rounded-xl bg-blue-600 hover:bg-blue-500 text-white text-xs font-semibold shadow-md shadow-blue-500/20 transition disabled:opacity-50"
              >
                <span>{t("setupWizardContinueBtn")}</span>
                <ArrowRight className="w-3.5 h-3.5" />
              </button>
            )}

            {currentStepId === "quota" && (
              <button
                type="button"
                onClick={() => void handleSaveStep5()}
                disabled={saving}
                className="inline-flex items-center space-x-1.5 px-5 py-2 rounded-xl bg-blue-600 hover:bg-blue-500 text-white text-xs font-semibold shadow-md shadow-blue-500/20 transition disabled:opacity-50"
              >
                {saving && <Loader2 className="w-3.5 h-3.5 animate-spin" />}
                <span>{t("setupWizardSaveAndContinueBtn")}</span>
                <ArrowRight className="w-3.5 h-3.5" />
              </button>
            )}

            {currentStepId === "summary" && (
              <button
                type="button"
                onClick={() => void handleComplete()}
                disabled={saving}
                className="inline-flex items-center space-x-1.5 px-5 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-500 text-white text-xs font-semibold shadow-md shadow-emerald-500/20 transition disabled:opacity-50"
              >
                {saving ? (
                  <Loader2 className="w-3.5 h-3.5 animate-spin" />
                ) : (
                  <CheckCircle2 className="w-3.5 h-3.5" />
                )}
                <span>{t("setupWizardCompleteBtn")}</span>
              </button>
            )}
          </div>
        </div>
      </div>

      <ConfirmModal
        isOpen={dismissModalOpen}
        title={t("setupWizardDismissConfirmTitle")}
        message={
          missingSmtpWarning
            ? `${t("setupWizardDismissConfirmMessage")} ${t("setupWizardDismissSmtpWarning")}`
            : t("setupWizardDismissConfirmMessage")
        }
        confirmText={t("setupWizardDismissBtn")}
        cancelText={t("cancel")}
        variant={missingSmtpWarning ? "warning" : "info"}
        isLoading={saving}
        onClose={() => setDismissModalOpen(false)}
        onConfirm={() => void handleDismiss()}
      />
    </div>
  );
}
