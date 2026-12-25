"use client";

import React, { useEffect, useRef, useState } from "react";
import {
  AlertCircle,
  AlertTriangle,
  KeyRound,
  Loader2,
  RotateCcw,
  X,
} from "lucide-react";
import {
  ApiError,
  type ImageItem,
  type SshKeyItem,
  type VirtualMachine,
  type VmPasswordMode,
  api,
} from "@/lib/api";
import { useAuth } from "@/lib/auth/AuthContext";
import { useI18n } from "@/lib/i18n/I18nContext";
import { useToast } from "@/lib/toast/ToastContext";
import { useModalEscape } from "@/lib/hooks/useModalEscape";
import { useSshKeys } from "../ssh-keys/useSshKeys";
import type { PasswordRevealData } from "./PasswordRevealModal";
import { AccessCredentialsControl } from "./create/AccessCredentialsControl";
import {
  type AccessMethod,
  type PasswordSubMode,
  buildReinstallVmPayload,
  canConfigureCloudInit,
  isAccessConfigValid,
  isCloudInitNotAllowedError,
  resolveDefaultAccessSelection,
} from "./create/createVmHelpers";

export interface ReinstallVmModalProps {
  isOpen: boolean;
  vm: VirtualMachine | null;
  onClose: () => void;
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
 * Reinstall confirmation & access configuration modal (`z-[70]`).
 */
export function ReinstallVmModal({
  isOpen,
  vm,
  onClose,
  onVmUpdated,
  onPasswordRevealed,
}: ReinstallVmModalProps) {
  const { user, isAdmin, allowTenantCloudInit } = useAuth();
  const { t } = useI18n();
  const { toast } = useToast();
  const canUseCloudInit = canConfigureCloudInit(isAdmin, allowTenantCloudInit);

  const [images, setImages] = useState<ImageItem[]>([]);
  const [imagesLoading, setImagesLoading] = useState(false);
  const [osImage, setOsImage] = useState("");

  const {
    sshKeys,
    loading: sshKeysLoading,
    hasLoaded: sshKeysHasLoaded,
    error: sshKeysLoadErrorObj,
    refetch: refetchSshKeys,
    setData: setSshKeysData,
    clearCache: clearSshKeysCache,
  } = useSshKeys({
    sessionUserId: user?.id ?? null,
    enabled: isOpen && Boolean(vm) && typeof api.getSshKeys === "function",
  });
  const sshKeysLoadError = sshKeysLoadErrorObj
    ? sshKeysLoadErrorObj.message || t("accessSshKeysLoadError")
    : null;
  const [selectedSshKeyIds, setSelectedSshKeyIds] = useState<number[]>([]);

  const [accessMethod, setAccessMethod] = useState<AccessMethod>("password");
  const [passwordSubMode, setPasswordSubMode] =
    useState<PasswordSubMode>("generate");
  const [customPassword, setCustomPassword] = useState("");
  const [showCustomPassword, setShowCustomPassword] = useState(false);
  const [cloudInitUserData, setCloudInitUserData] = useState("");
  const [openSessionId, setOpenSessionId] = useState(0);
  const appliedSessionRef = useRef(0);
  const userInteractedSessionRef = useRef(0);

  const [submitting, setSubmitting] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [osImageFieldError, setOsImageFieldError] = useState<string | null>(null);
  const [sshKeyFieldError, setSshKeyFieldError] = useState<string | null>(null);
  const [passwordFieldError, setPasswordFieldError] = useState<string | null>(null);
  const [cloudInitFieldError, setCloudInitFieldError] = useState<string | null>(null);

  useModalEscape(onClose, isOpen && !submitting);

  useEffect(() => {
    if (!isOpen || !vm) return;

    const controller = new AbortController();

    queueMicrotask(() => {
      if (controller.signal.aborted) return;
      const vmKeyIds = (vm.ssh_keys ?? []).map((k) => k.id);
      setOsImage(vm.os_image);
      setSelectedSshKeyIds(vmKeyIds);
      setAccessMethod(vmKeyIds.length > 0 ? "ssh" : "password");
      setPasswordSubMode("generate");
      setCustomPassword("");
      setShowCustomPassword(false);
      setCloudInitUserData("");
      setError(null);
      setOsImageFieldError(null);
      setSshKeyFieldError(null);
      setPasswordFieldError(null);
      setCloudInitFieldError(null);
      setImagesLoading(true);
      setOpenSessionId((prev) => prev + 1);
    });

    api
      .getImages({
        host_id: vm.host_id ?? undefined,
        instance_type: vm.instance_type,
      })
      .then((res) => {
        if (controller.signal.aborted) return;
        const filtered = (res.data ?? []).filter((img) => {
          if (vm.instance_type === "container" && img.os_type !== "linux") {
            return false;
          }
          if (Array.isArray(img.usable_types)) {
            return img.usable_types.includes(vm.instance_type);
          }
          return true;
        });
        setImages(filtered);
        if (filtered.some((img) => img.name === vm.os_image)) {
          setOsImage(vm.os_image);
        } else if (filtered.length > 0) {
          setOsImage(filtered[0].name);
        }
      })
      .catch((err: unknown) => {
        if (controller.signal.aborted) return;
        setError(err instanceof Error ? err.message : t("reinstallError"));
      })
      .finally(() => {
        if (!controller.signal.aborted) {
          setImagesLoading(false);
        }
      });

    return () => {
      controller.abort();
    };
  }, [isOpen, vm, t]);

  const hasPresetVmKeys = (vm?.ssh_keys ?? []).length > 0;
  useEffect(() => {
    if (
      !isOpen ||
      !vm ||
      openSessionId === 0 ||
      hasPresetVmKeys ||
      !sshKeysHasLoaded ||
      sshKeysLoading
    ) {
      return;
    }
    if (appliedSessionRef.current === openSessionId) {
      return;
    }
    if (userInteractedSessionRef.current === openSessionId) {
      appliedSessionRef.current = openSessionId;
      return;
    }
    appliedSessionRef.current = openSessionId;
    const defaults = resolveDefaultAccessSelection(sshKeys);
    queueMicrotask(() => {
      if (userInteractedSessionRef.current === openSessionId) {
        return;
      }
      setAccessMethod(defaults.accessMethod);
      setSelectedSshKeyIds(defaults.selectedSshKeyIds);
    });
  }, [
    isOpen,
    vm,
    openSessionId,
    hasPresetVmKeys,
    sshKeysHasLoaded,
    sshKeysLoading,
    sshKeys,
  ]);

  if (!isOpen || !vm) return null;

  const selectedImageObj = images.find((img) => img.name === osImage) ?? null;
  const selectedProfile =
    selectedImageObj?.profiles?.find((p) => p.instance_type === vm.instance_type) ??
    null;
  const isSshServerAbsent = selectedProfile?.ssh_server === "absent";
  const effectiveDefaultUser =
    selectedProfile?.default_user ?? vm.default_user ?? null;
  const effectiveAccessMethod: AccessMethod = isSshServerAbsent
    ? "password"
    : accessMethod;
  const effectivePasswordMode: VmPasswordMode =
    effectiveAccessMethod === "ssh" ? "none" : passwordSubMode;
  const activeSshKeyIds =
    effectiveAccessMethod === "ssh" && !isSshServerAbsent
      ? selectedSshKeyIds
      : [];
  const isCustomPasswordInvalid =
    effectivePasswordMode === "custom" &&
    (customPassword.length < 12 || customPassword.length > 128);
  const isAccessValid = isAccessConfigValid({
    passwordMode: effectivePasswordMode,
    customPassword,
    isSshServerAbsent,
    selectedSshKeyCount: activeSshKeyIds.length,
  });
  const showRootPasswordWarning =
    effectiveDefaultUser === "root" && effectivePasswordMode !== "none";

  const markAccessUserInteracted = () => {
    if (openSessionId > 0) {
      userInteractedSessionRef.current = openSessionId;
    }
  };

  const toggleKeyId = (keyId: number) => {
    markAccessUserInteracted();
    setSshKeyFieldError(null);
    setSelectedSshKeyIds((prev) =>
      prev.includes(keyId) ? prev.filter((id) => id !== keyId) : [...prev, keyId]
    );
  };

  const handleSshKeyCreated = (createdKey: SshKeyItem) => {
    markAccessUserInteracted();
    setSshKeyFieldError(null);
    setSelectedSshKeyIds((prev) =>
      prev.includes(createdKey.id) ? prev : [...prev, createdKey.id]
    );
    setSshKeysData((prev) => ({
      data: [
        createdKey,
        ...(prev?.data ?? []).filter((k) => k.id !== createdKey.id),
      ],
    }));
    clearSshKeysCache();
    void refetchSshKeys({ force: true });
  };

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    setError(null);
    setOsImageFieldError(null);
    setSshKeyFieldError(null);
    setPasswordFieldError(null);
    setCloudInitFieldError(null);

    if (isCustomPasswordInvalid) {
      setPasswordFieldError(t("accessCustomPasswordLengthError"));
      return;
    }

    if (
      effectivePasswordMode === "none" &&
      (isSshServerAbsent || activeSshKeyIds.length === 0)
    ) {
      setSshKeyFieldError(t("accessSshKeysSelectRequiredHint"));
      return;
    }

    setSubmitting(true);
    try {
      const payload = buildReinstallVmPayload({
        isAdmin,
        allowTenantCloudInit,
        osImage: osImage || undefined,
        sshKeyIds: activeSshKeyIds,
        passwordMode: effectivePasswordMode,
        customPassword:
          effectivePasswordMode === "custom" ? customPassword : undefined,
        cloudInitUserData,
      });

      const res = await api.reinstall(vm.id, payload, {
        idempotencyKey: generateIdempotencyKey(),
      });

      setCustomPassword("");
      setShowCustomPassword(false);

      toast.success(res.message || t("reinstallSuccess"));
      if (res.virtual_machine && onVmUpdated) {
        onVmUpdated(res.virtual_machine);
      }

      if (res.generated_password || res.password_already_revealed) {
        onPasswordRevealed?.({
          instanceName: res.virtual_machine?.name || vm.name,
          defaultUser:
            res.virtual_machine?.default_user ?? effectiveDefaultUser ?? null,
          generatedPassword: res.generated_password ?? null,
          passwordAlreadyRevealed: Boolean(res.password_already_revealed),
          accessStatus: res.virtual_machine?.access_status ?? null,
          warnings: res.virtual_machine?.access_warnings ?? [],
        });
      }

      onClose();
    } catch (err: unknown) {
      if (err instanceof ApiError && err.status === 422) {
        const errCode = (err as { code?: unknown }).code;
        const errors = err.errors ?? {};
        const osErr = errors.os_image?.[0] ?? null;
        const pwErr = errors.password?.[0] ?? errors.password_mode?.[0] ?? null;
        const ciErr =
          errors.cloud_init?.[0] ?? errors["cloud_init.user-data"]?.[0] ?? null;
        const keyErr = errors.ssh_key_ids?.[0] ?? null;

        if (osErr) setOsImageFieldError(osErr);
        if (pwErr) setPasswordFieldError(pwErr);
        if (keyErr) setSshKeyFieldError(keyErr);

        if (isCloudInitNotAllowedError(err)) {
          const notAllowedMsg = t("accessCloudInitNotAllowedError") || err.message;
          setError(notAllowedMsg);
          if (canUseCloudInit) {
            setCloudInitFieldError(ciErr ?? notAllowedMsg);
          }
        } else {
          if (ciErr && canUseCloudInit) setCloudInitFieldError(ciErr);

          setError(
            errCode === "ACCESS_CONFLICT"
              ? err.message || t("accessConflictBanner")
              : err.message || t("reinstallError")
          );
        }
      } else if (err instanceof Error) {
        setError(err.message || t("reinstallError"));
      } else {
        setError(t("reinstallError"));
      }
    } finally {
      setSubmitting(false);
    }
  };

  return (
    <div
      data-testid="reinstall-vm-modal"
      className="fixed inset-0 z-[70] flex items-center justify-center p-4 bg-black/65 backdrop-blur-sm animate-in fade-in duration-200"
      onClick={(e) => {
        if (e.target === e.currentTarget && !submitting) {
          onClose();
        }
      }}
    >
      <div className="bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-800 rounded-3xl w-full max-w-2xl max-h-[90vh] flex flex-col overflow-hidden shadow-2xl">
        {/* Header */}
        <div className="flex items-center justify-between px-6 py-4 border-b border-gray-200 dark:border-gray-800 flex-shrink-0">
          <div className="flex items-center space-x-3">
            <div className="p-2 rounded-xl bg-red-500/10 border border-red-500/20 text-red-600 dark:text-red-400">
              <RotateCcw className="w-5 h-5" />
            </div>
            <div>
              <h3 className="text-base font-semibold text-gray-900 dark:text-white">
                {t("reinstallModalTitle")}
              </h3>
              <p className="text-xs text-gray-500 dark:text-gray-400">
                {t("reinstallModalSubtitle", { name: vm.name })}
              </p>
            </div>
          </div>
          <button
            type="button"
            onClick={onClose}
            disabled={submitting}
            className="p-1.5 rounded-lg text-gray-400 hover:text-gray-700 dark:hover:text-white hover:bg-gray-100 dark:hover:bg-gray-800 transition disabled:opacity-40"
          >
            <X className="w-5 h-5" />
          </button>
        </div>

        {/* Attached block volumes notice */}
        {vm.instance_type === "virtual-machine" && (
          <div className="mx-6 mt-4 flex items-start gap-2 rounded-xl border border-amber-500/30 bg-amber-500/10 px-3 py-2.5 text-xs text-amber-800 dark:text-amber-200">
            <AlertTriangle className="w-4 h-4 shrink-0 mt-0.5" />
            <span>{t("storage.volumes.notice.reinstallFstab")}</span>
          </div>
        )}

        {/* Form */}
        <form onSubmit={handleSubmit} className="flex flex-col flex-1 min-h-0">
          <div className="p-6 space-y-5 overflow-y-auto flex-1">
            {/* Destructive Warning */}
            <div className="p-3.5 rounded-2xl bg-red-500/10 border border-red-500/25 text-xs text-red-700 dark:text-red-300 flex items-start space-x-2.5 leading-relaxed">
              <AlertTriangle className="w-4 h-4 text-red-500 flex-shrink-0 mt-0.5" />
              <span>{t("reinstallModalWarning")}</span>
            </div>

            {error && (
              <div className="p-3 rounded-xl bg-red-500/10 border border-red-500/30 text-red-600 dark:text-red-400 text-xs flex items-center space-x-2">
                <AlertCircle className="w-4 h-4 flex-shrink-0" />
                <span>{error}</span>
              </div>
            )}

            {/* OS Image Selector */}
            <div className="space-y-1.5">
              <label className="block text-xs font-medium text-gray-700 dark:text-gray-300">
                {t("reinstallModalImageLabel")}
              </label>
              {imagesLoading ? (
                <div className="flex items-center space-x-2 py-2 text-xs text-gray-400">
                  <Loader2 className="w-4 h-4 animate-spin text-blue-500" />
                  <span>{t("reinstallModalImagesLoading")}</span>
                </div>
              ) : images.length === 0 ? (
                <div className="p-3 rounded-xl bg-amber-500/10 border border-amber-500/25 text-xs text-amber-700 dark:text-amber-300">
                  {t("reinstallModalImagesEmpty")}
                </div>
              ) : (
                <select
                  value={osImage}
                  onChange={(e) => {
                    setOsImage(e.target.value);
                    setOsImageFieldError(null);
                  }}
                  className="w-full bg-gray-50 dark:bg-gray-950 border border-gray-200 dark:border-gray-800 rounded-xl px-3.5 py-2.5 text-xs text-gray-900 dark:text-white focus:outline-none focus:border-blue-500 font-mono transition"
                >
                  {!images.some((img) => img.name === vm.os_image) && (
                    <option value={vm.os_image}>
                      {vm.os_image_alias || vm.os_image} ({vm.os_image})
                    </option>
                  )}
                  {images.map((img) => (
                    <option key={img.id} value={img.name}>
                      {img.alias || img.name} ({img.name})
                    </option>
                  ))}
                </select>
              )}
              {osImageFieldError && (
                <p className="text-[11px] text-red-500 font-medium">
                  {osImageFieldError}
                </p>
              )}
            </div>

            {/* Access & Credentials */}
            <div className="p-4 rounded-2xl border border-gray-200 dark:border-gray-800 bg-gray-50/60 dark:bg-gray-950/40 space-y-4">
              <div className="flex items-center justify-between gap-2">
                <div className="flex items-center space-x-2">
                  <KeyRound className="w-4 h-4 text-blue-500" />
                  <span className="text-xs font-semibold text-gray-900 dark:text-white">
                    {t("accessSectionTitle")}
                  </span>
                </div>
                {effectiveDefaultUser && (
                  <span className="text-[11px] px-2 py-0.5 rounded-lg bg-gray-200/70 dark:bg-gray-800 text-gray-700 dark:text-gray-300 font-mono">
                    {effectiveDefaultUser}
                  </span>
                )}
              </div>

              <AccessCredentialsControl
                testIdPrefix="reinstall-vm"
                effectiveInstanceType={vm.instance_type}
                effectiveDefaultUser={effectiveDefaultUser}
                showDefaultUserRow={false}
                isSshServerAbsent={isSshServerAbsent}
                effectiveAccessMethod={effectiveAccessMethod}
                onSelectAccessMethod={(method) => {
                  if (method === "ssh" && isSshServerAbsent) return;
                  markAccessUserInteracted();
                  setAccessMethod(method);
                  setPasswordFieldError(null);
                  setSshKeyFieldError(null);
                }}
                passwordSubMode={passwordSubMode}
                onToggleCustomPasswordMode={(useCustom) => {
                  markAccessUserInteracted();
                  setPasswordSubMode(useCustom ? "custom" : "generate");
                  setPasswordFieldError(null);
                }}
                customPassword={customPassword}
                onCustomPasswordChange={(val) => {
                  markAccessUserInteracted();
                  setCustomPassword(val);
                  setPasswordFieldError(null);
                }}
                showCustomPassword={showCustomPassword}
                onToggleShowCustomPassword={() =>
                  setShowCustomPassword((prev) => !prev)
                }
                passwordFieldError={passwordFieldError}
                showRootPasswordWarning={showRootPasswordWarning}
                sshKeys={sshKeys}
                sshKeysLoading={sshKeysLoading}
                sshKeysLoadError={sshKeysLoadError}
                activeSshKeyIds={activeSshKeyIds}
                onToggleSshKey={toggleKeyId}
                onSshKeyCreated={handleSshKeyCreated}
                sshKeyFieldError={sshKeyFieldError}
              />

              {/* Cloud-Init User Data (Admin or when allow_tenant_cloud_init is enabled) */}
              {canUseCloudInit && (
                <div
                  data-testid="reinstall-vm-cloud-init-section"
                  className="space-y-2 pt-2 border-t border-gray-200/70 dark:border-gray-800/70"
                >
                  <div className="p-2.5 rounded-xl bg-amber-500/10 border border-amber-500/25 text-[11px] text-amber-700 dark:text-amber-300 flex items-start space-x-2">
                    <AlertTriangle className="w-3.5 h-3.5 text-amber-500 flex-shrink-0 mt-0.5" />
                    <span>{t("accessCloudInitUnreachableWarning")}</span>
                  </div>
                  <label className="block text-xs font-medium text-gray-700 dark:text-gray-300">
                    {t("accessCloudInitLabel")}
                  </label>
                  <textarea
                    rows={4}
                    value={cloudInitUserData}
                    onChange={(e) => {
                      setCloudInitUserData(e.target.value);
                      setCloudInitFieldError(null);
                    }}
                    placeholder={t("accessCloudInitPlaceholder")}
                    className={`w-full bg-white dark:bg-gray-900 border rounded-xl px-3.5 py-2 text-xs font-mono text-gray-900 dark:text-white focus:outline-none focus:ring-1 transition resize-y ${
                      cloudInitFieldError
                        ? "border-red-500 focus:border-red-500 focus:ring-red-500"
                        : "border-gray-200 dark:border-gray-800 focus:border-blue-500 focus:ring-blue-500"
                    }`}
                  />
                  {cloudInitFieldError ? (
                    <p className="text-[11px] text-red-500 font-medium">
                      {cloudInitFieldError}
                    </p>
                  ) : (
                    <p className="text-[11px] text-gray-500 dark:text-gray-400">
                      {t("accessCloudInitHint")}
                    </p>
                  )}
                </div>
              )}
            </div>
          </div>

          {/* Footer */}
          <div className="px-6 py-4 flex items-center justify-end space-x-3 border-t border-gray-200 dark:border-gray-800 flex-shrink-0">
            <button
              type="button"
              onClick={onClose}
              disabled={submitting}
              className="px-4 py-2 rounded-xl text-xs font-medium text-gray-600 dark:text-gray-300 hover:bg-gray-100 dark:hover:bg-gray-800 transition"
            >
              {t("cancel")}
            </button>
            <button
              type="submit"
              disabled={submitting || !isAccessValid}
              className="px-5 py-2 rounded-xl text-xs font-semibold text-white bg-red-600 hover:bg-red-500 disabled:opacity-50 transition flex items-center space-x-1.5 shadow-lg shadow-red-600/20"
            >
              {submitting ? (
                <>
                  <Loader2 className="w-3.5 h-3.5 animate-spin" />
                  <span>{t("reinstallModalSubmitting")}</span>
                </>
              ) : (
                <>
                  <RotateCcw className="w-3.5 h-3.5" />
                  <span>{t("reinstallModalSubmit")}</span>
                </>
              )}
            </button>
          </div>
        </form>
      </div>
    </div>
  );
}
