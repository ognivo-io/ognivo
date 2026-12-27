"use client";

import React, { useEffect, useState } from "react";
import {
  AlertCircle,
  AlertTriangle,
  Check,
  CheckCircle2,
  Clock,
  Eye,
  EyeOff,
  KeyRound,
  Loader2,
  Lock,
  RefreshCw,
  Terminal,
  User as UserIcon,
} from "lucide-react";
import {
  ApiError,
  type SshKeyItem,
  type User,
  type VirtualMachine,
  api,
} from "@/lib/api";
import { useI18n } from "@/lib/i18n/I18nContext";
import { useToast } from "@/lib/toast/ToastContext";
import type { PasswordRevealData } from "./PasswordRevealModal";
import { getAccessFailureGuidance } from "./accessHelpers";

export interface VmAccessSectionProps {
  vm: VirtualMachine;
  user: User | null;
  isAdmin: boolean;
  isConsoleAuthorized: boolean;
  onOpenConsole?: (vm: VirtualMachine) => void;
  onVmUpdated?: (vm: VirtualMachine) => void;
  onPasswordRevealed?: (data: PasswordRevealData) => void;
}

function generateIdempotencyKey(): string {
  if (
    typeof globalThis.crypto !== "undefined" &&
    typeof globalThis.crypto.randomUUID === "function"
  ) {
    return globalThis.crypto.randomUUID();
  }
  return `${Date.now()}-${Math.random().toString(36).slice(2, 11)}`;
}

/**
 * Instance Access & Credentials panel mounted inside the VM Overview tab view.
 */
export function VmAccessSection({
  vm,
  isConsoleAuthorized,
  onOpenConsole,
  onVmUpdated,
  onPasswordRevealed,
}: VmAccessSectionProps) {
  const { t } = useI18n();
  const { toast } = useToast();

  const [activeForm, setActiveForm] = useState<"none" | "reset-password" | "manage-keys">("none");

  // Reset Password form state
  const [resetMode, setResetMode] = useState<"generate" | "custom">("generate");
  const [customPassword, setCustomPassword] = useState("");
  const [showCustomPassword, setShowCustomPassword] = useState(false);
  const [resetSubmitting, setResetSubmitting] = useState(false);
  const [resetError, setResetError] = useState<string | null>(null);

  // Manage SSH Keys form state
  const [savedKeys, setSavedKeys] = useState<SshKeyItem[]>([]);
  const [savedKeysLoading, setSavedKeysLoading] = useState(false);
  const [savedKeysError, setSavedKeysError] = useState<string | null>(null);
  const [selectedKeyIds, setSelectedKeyIds] = useState<number[]>([]);
  const [keysSubmitting, setKeysSubmitting] = useState(false);
  const [keysSubmitError, setKeysSubmitError] = useState<string | null>(null);

  // Retry state
  const [retrySubmitting, setRetrySubmitting] = useState(false);

  // Load saved SSH keys whenever Manage SSH Keys inline form is opened
  useEffect(() => {
    if (activeForm !== "manage-keys") return;
    const controller = new AbortController();
    queueMicrotask(() => {
      if (!controller.signal.aborted) {
        setSavedKeysLoading(true);
        setSavedKeysError(null);
      }
    });

    api
      .getSshKeys({ signal: controller.signal })
      .then((res) => {
        if (controller.signal.aborted) return;
        setSavedKeys(res.data ?? []);
      })
      .catch((err: unknown) => {
        if (
          controller.signal.aborted ||
          (err instanceof Error && err.name === "AbortError")
        ) {
          return;
        }
        setSavedKeysError(
          err instanceof Error ? err.message : t("accessSshKeysLoadError")
        );
      })
      .finally(() => {
        if (!controller.signal.aborted) {
          setSavedKeysLoading(false);
        }
      });

    return () => {
      controller.abort();
    };
  }, [activeForm, t]);

  const statusLower = vm.status.toLowerCase();
  const isRunning = statusLower === "running";
  const isPolicyLocked = Boolean(vm.is_suspended);
  const isHostUnavailable = Boolean(vm.host && vm.host.status !== "ok");
  const capabilities = vm.capabilities;
  const accessStatus = vm.access_status ?? null;
  const accessWarnings = vm.access_warnings ?? [];

  const translateUnavailableReason = (reason: string | null | undefined): string => {
    switch (reason) {
      case "not_running":
        return t("accessUnavailableNotRunning");
      case "no_agent":
        return t("accessUnavailableNoAgent");
      case "access_pending":
        return t("accessUnavailablePending");
      case "administratively_suspended":
        return t("suspensionLockedReadOnlyReason");
      default:
        return t("accessUnavailableNotRunning");
    }
  };

  const inferredReason: string | null =
    capabilities?.unavailable_reason ??
    (!isRunning
      ? "not_running"
      : accessStatus === "pending"
        ? "access_pending"
        : vm.access_method !== "exec"
          ? "no_agent"
          : null);

  const canResetPassword =
    !isPolicyLocked &&
    !isHostUnavailable &&
    (capabilities ? capabilities.can_reset_password : isRunning && vm.access_method === "exec" && accessStatus !== "pending");
  const resetDisabledReason = isPolicyLocked
    ? t("suspensionLockedReadOnlyReason")
    : isHostUnavailable
      ? t("accessUnavailableHost")
      : !canResetPassword
        ? translateUnavailableReason(inferredReason)
        : null;

  const isSshAbsent = capabilities?.ssh_server === "absent";
  const canManageKeys =
    !isPolicyLocked &&
    !isHostUnavailable &&
    !isSshAbsent &&
    (capabilities ? capabilities.can_manage_keys : isRunning && vm.access_method === "exec" && accessStatus !== "pending");
  const manageKeysDisabledReason = isPolicyLocked
    ? t("suspensionLockedReadOnlyReason")
    : isHostUnavailable
      ? t("accessUnavailableHost")
      : capabilities?.unavailable_reason
        ? translateUnavailableReason(capabilities.unavailable_reason)
        : isSshAbsent
          ? t("accessUnavailableSshAbsent")
          : !canManageKeys
            ? translateUnavailableReason(inferredReason)
            : null;

  const canRetry =
    !isPolicyLocked &&
    !isHostUnavailable &&
    (capabilities ? capabilities.can_retry : isRunning && accessStatus === "failed");
  const retryDisabledReason = isPolicyLocked
    ? t("suspensionLockedReadOnlyReason")
    : isHostUnavailable
      ? t("accessUnavailableHost")
      : !isRunning
        ? t("accessUnavailableNotRunning")
        : null;

  const canClickConsole =
    !isPolicyLocked && isConsoleAuthorized && Boolean(onOpenConsole) && isRunning && !isHostUnavailable;

  const getAccessStatusBadge = () => {
    switch (accessStatus) {
      case "pending":
        return (
          <span
            data-testid="vm-access-status-badge"
            className="inline-flex items-center px-2.5 py-0.5 rounded-full text-[11px] font-medium bg-amber-500/10 text-amber-600 dark:text-amber-400 border border-amber-500/20"
          >
            <Loader2 className="w-3 h-3 mr-1.5 animate-spin" />
            {t("accessStatusPending")}
          </span>
        );
      case "applied":
        return (
          <span
            data-testid="vm-access-status-badge"
            className="inline-flex items-center px-2.5 py-0.5 rounded-full text-[11px] font-medium bg-emerald-500/10 text-emerald-600 dark:text-emerald-400 border border-emerald-500/20"
          >
            <CheckCircle2 className="w-3 h-3 mr-1.5" />
            {t("accessStatusApplied")}
          </span>
        );
      case "applied_unverified":
        return (
          <span
            data-testid="vm-access-status-badge"
            className="inline-flex items-center px-2.5 py-0.5 rounded-full text-[11px] font-medium bg-blue-500/10 text-blue-600 dark:text-blue-400 border border-blue-500/20"
          >
            <Clock className="w-3 h-3 mr-1.5" />
            {t("accessStatusAppliedUnverified")}
          </span>
        );
      case "failed":
        return (
          <span
            data-testid="vm-access-status-badge"
            className="inline-flex items-center px-2.5 py-0.5 rounded-full text-[11px] font-medium bg-red-500/10 text-red-600 dark:text-red-400 border border-red-500/20"
          >
            <AlertCircle className="w-3 h-3 mr-1.5" />
            {t("accessStatusFailed")}
          </span>
        );
      default:
        return (
          <span
            data-testid="vm-access-status-badge"
            className="inline-flex items-center px-2.5 py-0.5 rounded-full text-[11px] font-medium bg-zinc-200 dark:bg-zinc-800 text-zinc-600 dark:text-zinc-400 border border-zinc-300 dark:border-zinc-700"
          >
            {t("accessStatusUnknown")}
          </span>
        );
    }
  };

  const getAccessMethodLabel = (): string => {
    switch (vm.access_method) {
      case "exec":
        return t("accessMethodExec");
      case "cloud_init":
        return t("accessMethodCloudInit");
      case "none":
        return t("accessMethodNone");
      default:
        return "—";
    }
  };

  const translateAccessError = (code: string | null | undefined): string => {
    if (!code) {
      return t("accessFailureDefaultMessage");
    }

    switch (code) {
      case "agent_unavailable":
        return t("accessErrorAgentUnavailable");
      case "chpasswd_unavailable":
        return t("accessErrorChpasswdUnavailable");
      case "ssh_install_failed":
        return t("accessErrorSshInstallFailed");
      case "cloud_init_failed":
        return t("accessErrorCloudInitFailed");
      case "authorized_keys_failed":
        return t("accessErrorAuthorizedKeysFailed");
      case "ssh_policy_not_effective":
        return t("accessErrorSshPolicyNotEffective");
      case "ACCESS_MATERIAL_EXPIRED":
      case "access_material_expired": {
        const guidance = getAccessFailureGuidance(code, canResetPassword);
        return guidance.actionHint === "reset"
          ? t("accessErrorMaterialExpiredResetHint")
          : t("accessErrorMaterialExpiredReinstallHint");
      }
      case "access_provision_failed":
        return t("accessErrorProvisionFailed");
      default:
        return code;
    }
  };

  const translateWarning = (code: string): string => {
    switch (code) {
      case "root_ssh_password_may_be_refused":
        return t("accessWarningRootSshRefused");
      case "default_user_missing":
        return t("accessWarningDefaultUserMissing", {
          user: vm.default_user || "default",
        });
      case "root_ssh_disabled":
        return t("accessWarningRootSshDisabled");
      default:
        return code;
    }
  };

  const handleOpenResetPassword = () => {
    if (!canResetPassword) return;
    setResetMode("generate");
    setCustomPassword("");
    setShowCustomPassword(false);
    setResetError(null);
    setActiveForm((prev) => (prev === "reset-password" ? "none" : "reset-password"));
  };

  const handleOpenManageKeys = () => {
    if (!canManageKeys) return;
    setSelectedKeyIds((vm.ssh_keys ?? []).map((k) => k.id));
    setKeysSubmitError(null);
    setActiveForm((prev) => (prev === "manage-keys" ? "none" : "manage-keys"));
  };

  const handleResetPasswordSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    setResetError(null);

    if (
      resetMode === "custom" &&
      (customPassword.length < 12 || customPassword.length > 128)
    ) {
      setResetError(t("accessCustomPasswordLengthError"));
      return;
    }

    setResetSubmitting(true);
    try {
      const res = await vmsApiResetPassword();
      setCustomPassword("");
      setShowCustomPassword(false);
      setActiveForm("none");

      if (res.virtual_machine && onVmUpdated) {
        onVmUpdated(res.virtual_machine);
      }

      if (res.generated_password || res.password_already_revealed) {
        onPasswordRevealed?.({
          instanceName: res.virtual_machine?.name || vm.name,
          defaultUser:
            res.virtual_machine?.default_user ?? vm.default_user ?? null,
          generatedPassword: res.generated_password ?? null,
          passwordAlreadyRevealed: Boolean(res.password_already_revealed),
          accessStatus:
            res.virtual_machine?.access_status ?? vm.access_status ?? null,
          warnings: res.virtual_machine?.access_warnings ?? vm.access_warnings ?? [],
        });
      } else {
        toast.success(res.message || t("accessResetPasswordSuccess"));
      }
    } catch (err: unknown) {
      if (err instanceof ApiError) {
        const fieldMsg = err.errors?.password?.[0] ?? err.errors?.virtual_machine?.[0];
        setResetError(fieldMsg || err.message || t("accessResetPasswordError"));
      } else if (err instanceof Error) {
        setResetError(err.message || t("accessResetPasswordError"));
      } else {
        setResetError(t("accessResetPasswordError"));
      }
    } finally {
      setResetSubmitting(false);
    }
  };

  const vmsApiResetPassword = () =>
    api.resetVmPassword(
      vm.id,
      {
        password_mode: resetMode,
        ...(resetMode === "custom" ? { password: customPassword } : {}),
      },
      { idempotencyKey: generateIdempotencyKey() }
    );

  const handleSaveSshKeys = async (e: React.FormEvent) => {
    e.preventDefault();
    setKeysSubmitError(null);
    setKeysSubmitting(true);

    try {
      const res = await api.updateVmSshKeys(vm.id, selectedKeyIds);
      toast.success(res.message || t("accessManageKeysSuccess"));
      if (res.virtual_machine && onVmUpdated) {
        onVmUpdated(res.virtual_machine);
      }
      setActiveForm("none");
    } catch (err: unknown) {
      if (err instanceof ApiError) {
        const fieldMsg =
          err.errors?.ssh_key_ids?.[0] ??
          err.errors?.ssh_keys?.[0] ??
          err.errors?.virtual_machine?.[0];
        setKeysSubmitError(fieldMsg || err.message || t("accessManageKeysError"));
      } else if (err instanceof Error) {
        setKeysSubmitError(err.message || t("accessManageKeysError"));
      } else {
        setKeysSubmitError(t("accessManageKeysError"));
      }
    } finally {
      setKeysSubmitting(false);
    }
  };

  const handleRetryAccess = async () => {
    if (!canRetry || retrySubmitting) return;
    setRetrySubmitting(true);
    try {
      const res = await api.retryVmAccess(vm.id, {
        idempotencyKey: generateIdempotencyKey(),
      });
      toast.success(res.message || t("accessRetrySuccess"));
      if (res.virtual_machine && onVmUpdated) {
        onVmUpdated(res.virtual_machine);
      }
    } catch (err: unknown) {
      const msg =
        err instanceof ApiError
          ? err.errors?.virtual_machine?.[0] || err.message
          : err instanceof Error
            ? err.message
            : t("accessRetryError");
      toast.error(msg || t("accessRetryError"));
    } finally {
      setRetrySubmitting(false);
    }
  };

  const toggleKeyId = (keyId: number) => {
    setSelectedKeyIds((prev) =>
      prev.includes(keyId) ? prev.filter((id) => id !== keyId) : [...prev, keyId]
    );
  };

  const attachedKeys = vm.ssh_keys ?? [];

  return (
    <div
      data-testid="vm-access-section"
      className="rounded-xl border border-zinc-200 dark:border-zinc-800 bg-white dark:bg-zinc-900 overflow-hidden"
    >
      {/* Section Header */}
      <div className="px-5 py-3.5 bg-zinc-50 dark:bg-zinc-800/40 border-b border-zinc-200 dark:border-zinc-800 flex flex-wrap items-center justify-between gap-2">
        <div className="flex items-center space-x-2 text-xs font-semibold text-zinc-900 dark:text-zinc-100">
          <KeyRound className="w-4 h-4 text-blue-500" />
          <span>{t("accessSectionTitle")}</span>
        </div>
        <div>{getAccessStatusBadge()}</div>
      </div>

      <div className="p-5 space-y-4">
        {/* Failure Banner (shown ONLY when access_status === 'failed') */}
        {accessStatus === "failed" && (
          <div
            data-testid="vm-access-failure-banner"
            className="p-4 rounded-xl bg-red-500/10 border border-red-500/25 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 text-xs text-red-700 dark:text-red-300"
          >
            <div className="flex items-start space-x-3 min-w-0">
              <AlertCircle className="w-5 h-5 text-red-500 flex-shrink-0 mt-0.5" />
              <div className="space-y-1 min-w-0">
                <div className="font-semibold text-red-800 dark:text-red-200">
                  {t("accessFailureTitle")}
                </div>
                <div className="text-[11px] break-words leading-relaxed">
                  {translateAccessError(vm.access_error)}
                </div>
              </div>
            </div>

            <div className="flex items-center gap-2 flex-shrink-0">
              {isConsoleAuthorized && onOpenConsole && (
                <button
                  type="button"
                  onClick={() => onOpenConsole(vm)}
                  disabled={!canClickConsole}
                  title={
                    !canClickConsole
                      ? retryDisabledReason || t("accessUnavailableNotRunning")
                      : t("openConsole")
                  }
                  data-testid="vm-access-failure-console-btn"
                  className="inline-flex items-center space-x-1.5 px-3 py-1.5 rounded-lg text-xs font-medium bg-white dark:bg-zinc-900 text-zinc-800 dark:text-zinc-200 border border-zinc-200 dark:border-zinc-700 hover:bg-zinc-100 dark:hover:bg-zinc-800 transition disabled:opacity-50 disabled:cursor-not-allowed"
                >
                  <Terminal className="w-3.5 h-3.5 text-blue-500" />
                  <span>{t("openConsole")}</span>
                </button>
              )}

              <button
                type="button"
                onClick={() => void handleRetryAccess()}
                disabled={!canRetry || retrySubmitting}
                title={retryDisabledReason || undefined}
                data-testid="vm-access-failure-retry-btn"
                className="inline-flex items-center space-x-1.5 px-3 py-1.5 rounded-lg text-xs font-semibold bg-red-600 hover:bg-red-500 text-white transition disabled:opacity-50 disabled:cursor-not-allowed"
              >
                {retrySubmitting ? (
                  <Loader2 className="w-3.5 h-3.5 animate-spin" />
                ) : (
                  <RefreshCw className="w-3.5 h-3.5" />
                )}
                <span>{retrySubmitting ? t("accessRetryingBtn") : t("accessRetryBtn")}</span>
              </button>
            </div>
          </div>
        )}

        {/* Warning Banner (shown when access_warnings is non-empty) */}
        {accessWarnings.length > 0 && (
          <div
            data-testid="vm-access-warning-banner"
            className="p-3.5 rounded-xl bg-amber-500/10 border border-amber-500/25 flex items-start space-x-2.5 text-xs text-amber-800 dark:text-amber-200"
          >
            <AlertTriangle className="w-4 h-4 text-amber-500 flex-shrink-0 mt-0.5" />
            <div className="space-y-1">
              <div className="font-semibold">{t("accessWarningBannerTitle")}</div>
              <ul className="list-disc list-inside space-y-0.5 text-[11px]">
                {accessWarnings.map((warning) => (
                  <li key={warning}>{translateWarning(warning)}</li>
                ))}
              </ul>
            </div>
          </div>
        )}

        {/* Metadata Grid */}
        <div className="grid grid-cols-1 sm:grid-cols-3 gap-4 text-xs">
          <div>
            <div className="text-zinc-400 font-medium mb-1">
              {t("accessMethodLabel")}
            </div>
            <div className="font-medium text-zinc-800 dark:text-zinc-200">
              {getAccessMethodLabel()}
            </div>
          </div>

          <div>
            <div className="text-zinc-400 font-medium mb-1">
              {t("accessDefaultUserLabel")}
            </div>
            <div className="font-mono font-medium text-zinc-800 dark:text-zinc-200 flex items-center space-x-1.5">
              <UserIcon className="w-3.5 h-3.5 text-zinc-400" />
              <span>{vm.default_user || "—"}</span>
            </div>
          </div>

          <div>
            <div className="text-zinc-400 font-medium mb-1">
              {t("accessAppliedAtLabel")}
            </div>
            <div className="text-zinc-800 dark:text-zinc-200">
              {vm.access_applied_at
                ? new Date(vm.access_applied_at).toLocaleString()
                : "—"}
            </div>
          </div>
        </div>

        {/* Assigned SSH Keys */}
        <div className="pt-3 border-t border-zinc-200/70 dark:border-zinc-800/70 space-y-2">
          <div className="text-xs font-medium text-zinc-500 dark:text-zinc-400">
            {t("accessAttachedSshKeysLabel")}
          </div>

          {isSshAbsent ? (
            <div className="text-[11px] text-amber-600 dark:text-amber-400">
              {t("accessUnavailableSshAbsent")}
            </div>
          ) : attachedKeys.length === 0 ? (
            <div className="text-xs text-zinc-500 dark:text-zinc-400">
              {t("accessAttachedSshKeysNone")}
            </div>
          ) : (
            <div className="flex flex-wrap gap-2">
              {attachedKeys.map((sshKey) => (
                <div
                  key={sshKey.id}
                  className="inline-flex items-center space-x-2 px-3 py-1.5 rounded-lg bg-zinc-50 dark:bg-zinc-800/60 border border-zinc-200 dark:border-zinc-700/70 text-xs"
                >
                  <KeyRound className="w-3 h-3 text-blue-500 flex-shrink-0" />
                  <span className="font-medium text-zinc-800 dark:text-zinc-200">
                    {sshKey.name}
                  </span>
                  <span className="font-mono text-[10px] text-zinc-400">
                    {sshKey.fingerprint}
                  </span>
                </div>
              ))}
            </div>
          )}
        </div>

        {/* Post-Create Actions Bar (unavailable actions remain visible & disabled with translated reason) */}
        <div className="pt-3 border-t border-zinc-200/70 dark:border-zinc-800/70 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
          {/* Reset Password */}
          <div className="space-y-1">
            <button
              type="button"
              onClick={handleOpenResetPassword}
              disabled={!canResetPassword || resetSubmitting}
              title={resetDisabledReason || undefined}
              data-testid="vm-access-reset-password-btn"
              className="w-full inline-flex items-center justify-center space-x-2 px-3.5 py-2 rounded-xl text-xs font-semibold border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800/60 hover:bg-zinc-100 dark:hover:bg-zinc-800 text-zinc-800 dark:text-zinc-200 transition disabled:opacity-50 disabled:cursor-not-allowed"
            >
              <Lock className="w-3.5 h-3.5 text-blue-500" />
              <span>{t("accessResetPasswordBtn")}</span>
            </button>
            {resetDisabledReason && (
              <p
                data-testid="vm-access-reset-disabled-reason"
                className="text-[11px] text-zinc-500 dark:text-zinc-400 leading-snug"
              >
                {resetDisabledReason}
              </p>
            )}
          </div>

          {/* Manage SSH Keys */}
          <div className="space-y-1">
            <button
              type="button"
              onClick={handleOpenManageKeys}
              disabled={!canManageKeys || keysSubmitting}
              title={manageKeysDisabledReason || undefined}
              data-testid="vm-access-manage-keys-btn"
              className="w-full inline-flex items-center justify-center space-x-2 px-3.5 py-2 rounded-xl text-xs font-semibold border border-zinc-200 dark:border-zinc-700 bg-zinc-50 dark:bg-zinc-800/60 hover:bg-zinc-100 dark:hover:bg-zinc-800 text-zinc-800 dark:text-zinc-200 transition disabled:opacity-50 disabled:cursor-not-allowed"
            >
              <KeyRound className="w-3.5 h-3.5 text-emerald-500" />
              <span>{t("accessManageSshKeysBtn")}</span>
            </button>
            {manageKeysDisabledReason && (
              <p
                data-testid="vm-access-manage-keys-disabled-reason"
                className="text-[11px] text-zinc-500 dark:text-zinc-400 leading-snug"
              >
                {manageKeysDisabledReason}
              </p>
            )}
          </div>

          {/* Retry (visible when failed) */}
          {accessStatus === "failed" && (
            <div className="space-y-1">
              <button
                type="button"
                onClick={() => void handleRetryAccess()}
                disabled={!canRetry || retrySubmitting}
                title={retryDisabledReason || undefined}
                data-testid="vm-access-retry-btn"
                className="w-full inline-flex items-center justify-center space-x-2 px-3.5 py-2 rounded-xl text-xs font-semibold border border-red-500/30 bg-red-500/10 hover:bg-red-500/20 text-red-700 dark:text-red-300 transition disabled:opacity-50 disabled:cursor-not-allowed"
              >
                {retrySubmitting ? (
                  <Loader2 className="w-3.5 h-3.5 animate-spin" />
                ) : (
                  <RefreshCw className="w-3.5 h-3.5" />
                )}
                <span>
                  {retrySubmitting ? t("accessRetryingBtn") : t("accessRetryBtn")}
                </span>
              </button>
              {retryDisabledReason && (
                <p
                  data-testid="vm-access-retry-disabled-reason"
                  className="text-[11px] text-zinc-500 dark:text-zinc-400 leading-snug"
                >
                  {retryDisabledReason}
                </p>
              )}
            </div>
          )}
        </div>

        {/* Inline Reset Password Form */}
        {activeForm === "reset-password" && (
          <form
            onSubmit={handleResetPasswordSubmit}
            data-testid="vm-access-reset-password-form"
            className="p-4 rounded-xl border border-blue-500/30 bg-blue-500/5 space-y-3"
          >
            <div className="text-xs font-semibold text-zinc-900 dark:text-zinc-100">
              {t("accessResetPasswordFormTitle")}
            </div>

            {resetError && (
              <div className="p-2.5 rounded-lg bg-red-500/10 border border-red-500/25 text-xs text-red-600 dark:text-red-400 flex items-center space-x-2">
                <AlertCircle className="w-4 h-4 flex-shrink-0" />
                <span>{resetError}</span>
              </div>
            )}

            <div className="grid grid-cols-1 sm:grid-cols-2 gap-2">
              <button
                type="button"
                onClick={() => {
                  setResetMode("generate");
                  setCustomPassword("");
                  setResetError(null);
                }}
                className={`p-2.5 rounded-xl border text-left transition ${
                  resetMode === "generate"
                    ? "bg-white dark:bg-zinc-900 border-blue-500 text-zinc-900 dark:text-white"
                    : "bg-zinc-50/70 dark:bg-zinc-900/40 border-zinc-200 dark:border-zinc-800 text-zinc-600 dark:text-zinc-400"
                }`}
              >
                <div className="text-xs font-semibold">
                  {t("accessPasswordModeGenerate")}
                </div>
                <div className="text-[10px] text-zinc-500 mt-0.5">
                  {t("accessPasswordModeGenerateDesc")}
                </div>
              </button>

              <button
                type="button"
                onClick={() => {
                  setResetMode("custom");
                  setResetError(null);
                }}
                className={`p-2.5 rounded-xl border text-left transition ${
                  resetMode === "custom"
                    ? "bg-white dark:bg-zinc-900 border-blue-500 text-zinc-900 dark:text-white"
                    : "bg-zinc-50/70 dark:bg-zinc-900/40 border-zinc-200 dark:border-zinc-800 text-zinc-600 dark:text-zinc-400"
                }`}
              >
                <div className="text-xs font-semibold">
                  {t("accessPasswordModeCustom")}
                </div>
                <div className="text-[10px] text-zinc-500 mt-0.5">
                  {t("accessPasswordModeCustomDesc")}
                </div>
              </button>
            </div>

            {resetMode === "custom" && (
              <div className="space-y-1">
                <label className="block text-xs font-medium text-zinc-700 dark:text-zinc-300">
                  {t("accessCustomPasswordLabel")}
                </label>
                <div className="relative">
                  <input
                    type={showCustomPassword ? "text" : "password"}
                    value={customPassword}
                    onChange={(e) => {
                      setCustomPassword(e.target.value);
                      setResetError(null);
                    }}
                    minLength={12}
                    maxLength={128}
                    required
                    placeholder={t("accessCustomPasswordPlaceholder")}
                    className="w-full bg-white dark:bg-zinc-900 border border-zinc-300 dark:border-zinc-700 rounded-xl pl-3.5 pr-10 py-2 text-xs font-mono text-zinc-900 dark:text-white focus:outline-none focus:border-blue-500"
                  />
                  <button
                    type="button"
                    onClick={() => setShowCustomPassword((prev) => !prev)}
                    aria-label={
                      showCustomPassword
                        ? t("accessHidePassword")
                        : t("accessShowPassword")
                    }
                    className="absolute right-2.5 top-1/2 -translate-y-1/2 p-1 text-zinc-400 hover:text-zinc-700 dark:hover:text-zinc-200"
                  >
                    {showCustomPassword ? (
                      <EyeOff className="w-3.5 h-3.5" />
                    ) : (
                      <Eye className="w-3.5 h-3.5" />
                    )}
                  </button>
                </div>
                <p className="text-[11px] text-zinc-500">
                  {t("accessCustomPasswordHint")}
                </p>
              </div>
            )}

            {vm.default_user === "root" && (
              <div className="p-2.5 rounded-lg bg-amber-500/10 border border-amber-500/25 text-[11px] text-amber-700 dark:text-amber-300 flex items-start space-x-2">
                <AlertTriangle className="w-3.5 h-3.5 text-amber-500 flex-shrink-0 mt-0.5" />
                <span>{t("accessRootPasswordWarning")}</span>
              </div>
            )}

            <div className="flex items-center justify-end space-x-2 pt-1">
              <button
                type="button"
                disabled={resetSubmitting}
                onClick={() => {
                  setCustomPassword("");
                  setResetError(null);
                  setActiveForm("none");
                }}
                className="px-3.5 py-1.5 rounded-lg text-xs font-medium text-zinc-600 dark:text-zinc-300 hover:bg-zinc-200/70 dark:hover:bg-zinc-800 transition"
              >
                {t("cancel")}
              </button>
              <button
                type="submit"
                disabled={
                  resetSubmitting ||
                  (resetMode === "custom" &&
                    (customPassword.length < 12 || customPassword.length > 128))
                }
                className="inline-flex items-center space-x-1.5 px-4 py-1.5 rounded-lg text-xs font-semibold bg-blue-600 hover:bg-blue-500 text-white disabled:opacity-50 transition"
              >
                {resetSubmitting && (
                  <Loader2 className="w-3.5 h-3.5 animate-spin" />
                )}
                <span>
                  {resetSubmitting
                    ? t("accessResetPasswordSubmitting")
                    : t("accessResetPasswordSubmit")}
                </span>
              </button>
            </div>
          </form>
        )}

        {/* Inline Manage SSH Keys Form */}
        {activeForm === "manage-keys" && (
          <form
            onSubmit={handleSaveSshKeys}
            data-testid="vm-access-manage-keys-form"
            className="p-4 rounded-xl border border-emerald-500/30 bg-emerald-500/5 space-y-3"
          >
            <div>
              <div className="text-xs font-semibold text-zinc-900 dark:text-zinc-100">
                {t("accessManageKeysFormTitle")}
              </div>
              <p className="text-[11px] text-zinc-500 dark:text-zinc-400 mt-0.5">
                {t("accessManageKeysDesc")}
              </p>
            </div>

            {keysSubmitError && (
              <div className="p-2.5 rounded-lg bg-red-500/10 border border-red-500/25 text-xs text-red-600 dark:text-red-400 flex items-center space-x-2">
                <AlertCircle className="w-4 h-4 flex-shrink-0" />
                <span>{keysSubmitError}</span>
              </div>
            )}

            {savedKeysLoading ? (
              <div className="flex items-center space-x-2 py-2 text-xs text-zinc-400">
                <Loader2 className="w-3.5 h-3.5 animate-spin text-blue-500" />
                <span>{t("accessSshKeysLoading")}</span>
              </div>
            ) : savedKeysError ? (
              <div className="p-2.5 rounded-lg bg-red-500/10 border border-red-500/25 text-xs text-red-600 dark:text-red-400">
                {savedKeysError}
              </div>
            ) : savedKeys.length === 0 ? (
              <div className="text-xs text-zinc-500 dark:text-zinc-400">
                {t("accessSshKeysEmpty")}
              </div>
            ) : (
              <div className="space-y-1.5 max-h-48 overflow-y-auto pr-1">
                {savedKeys.map((sshKey) => {
                  const checked = selectedKeyIds.includes(sshKey.id);
                  return (
                    <label
                      key={sshKey.id}
                      className={`flex items-center justify-between p-2.5 rounded-xl border cursor-pointer transition text-xs ${
                        checked
                          ? "bg-white dark:bg-zinc-900 border-emerald-500/60 text-zinc-900 dark:text-white"
                          : "bg-zinc-50/70 dark:bg-zinc-900/40 border-zinc-200 dark:border-zinc-800 text-zinc-700 dark:text-zinc-300"
                      }`}
                    >
                      <div className="flex items-center space-x-2.5 min-w-0">
                        <input
                          type="checkbox"
                          checked={checked}
                          onChange={() => toggleKeyId(sshKey.id)}
                          className="rounded border-zinc-300 dark:border-zinc-700 text-emerald-600 focus:ring-emerald-500"
                        />
                        <span className="font-medium truncate">{sshKey.name}</span>
                      </div>
                      <span className="font-mono text-[10px] text-zinc-400 ml-2 truncate max-w-[200px]">
                        {sshKey.fingerprint}
                      </span>
                    </label>
                  );
                })}
              </div>
            )}

            <div className="flex items-center justify-end space-x-2 pt-1">
              <button
                type="button"
                disabled={keysSubmitting}
                onClick={() => {
                  setKeysSubmitError(null);
                  setActiveForm("none");
                }}
                className="px-3.5 py-1.5 rounded-lg text-xs font-medium text-zinc-600 dark:text-zinc-300 hover:bg-zinc-200/70 dark:hover:bg-zinc-800 transition"
              >
                {t("cancel")}
              </button>
              <button
                type="submit"
                disabled={keysSubmitting || savedKeysLoading || Boolean(savedKeysError)}
                className="inline-flex items-center space-x-1.5 px-4 py-1.5 rounded-lg text-xs font-semibold bg-emerald-600 hover:bg-emerald-500 text-white disabled:opacity-50 transition"
              >
                {keysSubmitting ? (
                  <Loader2 className="w-3.5 h-3.5 animate-spin" />
                ) : (
                  <Check className="w-3.5 h-3.5" />
                )}
                <span>
                  {keysSubmitting
                    ? t("accessManageKeysSubmitting")
                    : t("accessManageKeysSubmit")}
                </span>
              </button>
            </div>
          </form>
        )}
      </div>
    </div>
  );
}
