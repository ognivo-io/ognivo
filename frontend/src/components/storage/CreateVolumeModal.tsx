"use client";

import React, { useMemo, useState } from "react";
import { X, AlertTriangle, HardDrive, FolderOpen } from "lucide-react";
import { volumesApi, type TenantHost, type VirtualMachine } from "@/lib/api";
import { useI18n } from "@/lib/i18n/I18nContext";
import { useToast } from "@/lib/toast/ToastContext";
import { useModalEscape } from "@/lib/hooks/useModalEscape";
import {
  isExperimentalLxdHost,
  isValidMountPath,
  isValidVolumeLabel,
  isVolumeEligibleHost,
  maxVolumeSizeForHost,
  type VolumeContentType,
} from "@/lib/storage/volumeHelpers";

interface CreateVolumeModalProps {
  isOpen: boolean;
  onClose: () => void;
  onCreated: () => void;
  hosts: TenantHost[];
  targetVm?: VirtualMachine | null;
}

export function CreateVolumeModal({ isOpen, onClose, onCreated, hosts, targetVm = null }: CreateVolumeModalProps) {
  const { t } = useI18n();
  const { toast } = useToast();
  useModalEscape(onClose, isOpen);

  const eligibleHosts = useMemo(() => hosts.filter(isVolumeEligibleHost), [hosts]);
  const isContainer = targetVm?.instance_type === "container";

  const [label, setLabel] = useState("");
  const [contentType, setContentType] = useState<VolumeContentType>(isContainer ? "filesystem" : "block");
  const [sizeGb, setSizeGb] = useState(20);
  const [hostId, setHostId] = useState<number>(targetVm?.host_id ?? eligibleHosts[0]?.id ?? 0);
  const [mountPath, setMountPath] = useState("/mnt/data");
  const [readonly, setReadonly] = useState(false);
  const [submitting, setSubmitting] = useState(false);

  if (!isOpen) return null;

  const selectedHost = targetVm
    ? hosts.find((h) => h.id === targetVm.host_id)
    : eligibleHosts.find((h) => h.id === hostId) ?? eligibleHosts[0];

  const maxSize = maxVolumeSizeForHost(selectedHost, contentType);
  const showLxdWarning = isExperimentalLxdHost(selectedHost?.driver);

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    const normalizedLabel = label.trim().toLowerCase();
    if (!isValidVolumeLabel(normalizedLabel)) {
      toast.error(t("storage.volumes.validation.label"));
      return;
    }
    if (sizeGb < 1 || (maxSize > 0 && sizeGb > maxSize)) {
      toast.error(t("storage.volumes.validation.size"));
      return;
    }
    if (targetVm && contentType === "filesystem" && !isValidMountPath(mountPath)) {
      toast.error(t("storage.volumes.validation.mountPath"));
      return;
    }
    if (!targetVm && !selectedHost) {
      toast.error(t("storage.volumes.validation.host"));
      return;
    }

    setSubmitting(true);
    try {
      const idempotencyKey = typeof crypto !== "undefined" && crypto.randomUUID ? crypto.randomUUID() : `vol-${Date.now()}`;
      await volumesApi.createVolume(
        {
          label: normalizedLabel,
          content_type: contentType,
          size_gb: sizeGb,
          ...(targetVm
            ? {
                virtual_machine_id: targetVm.id,
                ...(contentType === "filesystem" ? { mount_path: mountPath.trim() } : {}),
                readonly,
              }
            : { host_id: selectedHost?.id }),
        },
        idempotencyKey
      );
      toast.success(t("storage.volumes.toast.created"));
      setLabel("");
      onCreated();
      onClose();
    } catch (err: unknown) {
      toast.error(err instanceof Error ? err.message : t("storage.volumes.toast.error"));
    } finally {
      setSubmitting(false);
    }
  };

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/60 backdrop-blur-sm p-4">
      <div className="w-full max-w-lg rounded-2xl border border-gray-200 dark:border-gray-800 bg-white dark:bg-[#0f1623] shadow-2xl">
        <div className="flex items-center justify-between px-5 py-4 border-b border-gray-200 dark:border-gray-800">
          <div className="flex items-center gap-2">
            <HardDrive className="w-5 h-5 text-blue-500" />
            <h3 className="text-base font-bold text-gray-900 dark:text-white">
              {targetVm ? t("storage.volumes.createInlineTitle") : t("storage.volumes.createTitle")}
            </h3>
          </div>
          <button type="button" onClick={onClose} className="p-1.5 rounded-lg text-gray-400 hover:text-gray-600 dark:hover:text-gray-200">
            <X className="w-5 h-5" />
          </button>
        </div>

        <form onSubmit={handleSubmit} className="p-5 space-y-4">
          {showLxdWarning && (
            <div className="flex items-start gap-2 rounded-xl border border-amber-500/30 bg-amber-500/10 px-3 py-2.5 text-xs text-amber-800 dark:text-amber-200">
              <AlertTriangle className="w-4 h-4 shrink-0 mt-0.5" />
              <span>{t("storage.pools.warning.lxdExperimental")}</span>
            </div>
          )}

          <div>
            <label className="block text-xs font-semibold text-gray-700 dark:text-gray-300 mb-1">
              {t("storage.volumes.field.label")}
            </label>
            <input
              type="text"
              required
              value={label}
              onChange={(e) => setLabel(e.target.value)}
              placeholder="data-disk-1"
              className="w-full rounded-xl border border-gray-300 dark:border-gray-700 bg-white dark:bg-gray-900 px-3 py-2 text-sm text-gray-900 dark:text-white"
            />
          </div>

          {!targetVm && (
            <div>
              <label className="block text-xs font-semibold text-gray-700 dark:text-gray-300 mb-1">
                {t("storage.volumes.field.node")}
              </label>
              <select
                value={selectedHost?.id ?? ""}
                onChange={(e) => setHostId(Number(e.target.value))}
                className="w-full rounded-xl border border-gray-300 dark:border-gray-700 bg-white dark:bg-gray-900 px-3 py-2 text-sm text-gray-900 dark:text-white"
              >
                {eligibleHosts.map((h) => (
                  <option key={h.id} value={h.id}>
                    {h.name} {h.region ? `(${h.region})` : ""}
                  </option>
                ))}
              </select>
            </div>
          )}

          <div className="space-y-2">
            <label className="block text-xs font-semibold text-gray-700 dark:text-gray-300">
              {t("storage.volumes.field.type")}
            </label>
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-2.5" role="radiogroup" aria-label={t("storage.volumes.field.type")}>
              {!isContainer && (
                <button
                  type="button"
                  role="radio"
                  aria-checked={contentType === "block"}
                  onClick={() => setContentType("block")}
                  className={`cursor-pointer text-left rounded-xl border p-3 transition ${
                    contentType === "block"
                      ? "border-blue-500 bg-blue-500/10 ring-1 ring-blue-500/40"
                      : "border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-900/60 hover:border-gray-300 dark:hover:border-gray-600 hover:bg-gray-50 dark:hover:bg-gray-800/60"
                  }`}
                >
                  <div className="flex items-center justify-between gap-2 mb-1">
                    <span className="inline-flex items-center gap-2 text-xs font-semibold text-gray-900 dark:text-white">
                      <span
                        aria-hidden="true"
                        className={`flex h-4 w-4 shrink-0 items-center justify-center rounded-full border transition ${
                          contentType === "block"
                            ? "border-blue-600 bg-blue-600"
                            : "border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900"
                        }`}
                      >
                        {contentType === "block" && (
                          <span className="h-1.5 w-1.5 rounded-full bg-white" />
                        )}
                      </span>
                      <HardDrive className="w-3.5 h-3.5 text-indigo-500 shrink-0" />
                      {t("storage.volumes.type.block")}
                    </span>
                    <span className="shrink-0 rounded-full bg-indigo-500/10 px-2 py-0.5 text-[10px] font-medium text-indigo-600 dark:text-indigo-400">
                      {t("storage.volumes.type.blockBadge")}
                    </span>
                  </div>
                  <p className="pl-6 text-[11px] leading-relaxed text-gray-500 dark:text-gray-400">
                    {t("storage.volumes.type.blockDesc")}
                  </p>
                </button>
              )}

              <button
                type="button"
                role="radio"
                aria-checked={contentType === "filesystem"}
                disabled={isContainer}
                onClick={() => setContentType("filesystem")}
                className={`text-left rounded-xl border p-3 transition ${
                  isContainer ? "sm:col-span-2 cursor-not-allowed opacity-80" : "cursor-pointer"
                } ${
                  contentType === "filesystem"
                    ? "border-blue-500 bg-blue-500/10 ring-1 ring-blue-500/40"
                    : "border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-900/60 hover:border-gray-300 dark:hover:border-gray-600 hover:bg-gray-50 dark:hover:bg-gray-800/60"
                }`}
              >
                <div className="flex items-center justify-between gap-2 mb-1">
                  <span className="inline-flex items-center gap-2 text-xs font-semibold text-gray-900 dark:text-white">
                    <span
                      aria-hidden="true"
                      className={`flex h-4 w-4 shrink-0 items-center justify-center rounded-full border transition ${
                        contentType === "filesystem"
                          ? "border-blue-600 bg-blue-600"
                          : "border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900"
                      }`}
                    >
                      {contentType === "filesystem" && (
                        <span className="h-1.5 w-1.5 rounded-full bg-white" />
                      )}
                    </span>
                    <FolderOpen className="w-3.5 h-3.5 text-cyan-500 shrink-0" />
                    {t("storage.volumes.type.filesystem")}
                  </span>
                  <span className="shrink-0 rounded-full bg-cyan-500/10 px-2 py-0.5 text-[10px] font-medium text-cyan-700 dark:text-cyan-400">
                    {t("storage.volumes.type.filesystemBadge")}
                  </span>
                </div>
                <p className="pl-6 text-[11px] leading-relaxed text-gray-500 dark:text-gray-400">
                  {t("storage.volumes.type.filesystemDesc")}
                </p>
              </button>
            </div>
          </div>

          <div>
            <label className="block text-xs font-semibold text-gray-700 dark:text-gray-300 mb-1">
              {t("storage.volumes.field.size")} {maxSize > 0 ? `(max ${maxSize} GiB)` : ""}
            </label>
            <input
              type="number"
              min={1}
              max={maxSize > 0 ? maxSize : 10000}
              required
              value={sizeGb}
              onChange={(e) => setSizeGb(Number(e.target.value))}
              className="w-full rounded-xl border border-gray-300 dark:border-gray-700 bg-white dark:bg-gray-900 px-3 py-2 text-sm text-gray-900 dark:text-white"
            />
          </div>

          {targetVm && contentType === "filesystem" && (
            <div>
              <label className="block text-xs font-semibold text-gray-700 dark:text-gray-300 mb-1">
                {t("storage.volumes.field.mountPath")}
              </label>
              <input
                type="text"
                required
                value={mountPath}
                onChange={(e) => setMountPath(e.target.value)}
                placeholder="/mnt/data"
                className="w-full rounded-xl border border-gray-300 dark:border-gray-700 bg-white dark:bg-gray-900 px-3 py-2 text-sm text-gray-900 dark:text-white"
              />
            </div>
          )}

          {targetVm && (
            <label className="flex items-center gap-2 text-xs text-gray-700 dark:text-gray-300">
              <input type="checkbox" checked={readonly} onChange={(e) => setReadonly(e.target.checked)} />
              {t("storage.volumes.field.readonly")}
            </label>
          )}

          <div className="flex items-center justify-end gap-2 pt-2">
            <button type="button" onClick={onClose} className="px-4 py-2 rounded-xl border border-gray-300 dark:border-gray-700 text-sm text-gray-700 dark:text-gray-300">
              {t("storage.pools.edit.cancel")}
            </button>
            <button
              type="submit"
              disabled={submitting || (!targetVm && eligibleHosts.length === 0)}
              className="px-4 py-2 rounded-xl bg-blue-600 hover:bg-blue-700 text-white text-sm font-semibold disabled:opacity-50"
            >
              {submitting ? t("storage.volumes.creating") : t("storage.volumes.create")}
            </button>
          </div>
        </form>
      </div>
    </div>
  );
}
