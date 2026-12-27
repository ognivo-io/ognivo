"use client";

import React, { useMemo, useState } from "react";
import { X, Info } from "lucide-react";
import { volumesApi, type StorageVolume, type VirtualMachine } from "@/lib/api";
import { useI18n } from "@/lib/i18n/I18nContext";
import { useToast } from "@/lib/toast/ToastContext";
import { useModalEscape } from "@/lib/hooks/useModalEscape";
import { isValidMountPath } from "@/lib/storage/volumeHelpers";

interface AttachVolumeModalProps {
  volume: StorageVolume | null;
  vms: VirtualMachine[];
  onClose: () => void;
  onAttached: () => void;
}

export function AttachVolumeModal({ volume, vms, onClose, onAttached }: AttachVolumeModalProps) {
  const { t } = useI18n();
  const { toast } = useToast();
  useModalEscape(onClose, Boolean(volume));

  const compatibleVms = useMemo(() => {
    if (!volume) return [];
    return vms.filter((vm) => {
      if (vm.host_id !== volume.host_id) return false;
      if (vm.is_suspended) return false;
      if (["deleted", "deleting"].includes(vm.status.toLowerCase())) return false;
      if (volume.content_type === "block" && vm.instance_type === "container") return false;
      return true;
    });
  }, [volume, vms]);

  const [selectedVmId, setSelectedVmId] = useState<number>(compatibleVms[0]?.id ?? 0);
  const [mountPath, setMountPath] = useState("/mnt/data");
  const [readonly, setReadonly] = useState(false);
  const [submitting, setSubmitting] = useState(false);

  if (!volume) return null;

  const effectiveVmId = compatibleVms.some((vm) => vm.id === selectedVmId)
    ? selectedVmId
    : compatibleVms[0]?.id ?? 0;

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!effectiveVmId) {
      toast.error(t("storage.volumes.validation.vm"));
      return;
    }
    if (volume.content_type === "filesystem" && !isValidMountPath(mountPath)) {
      toast.error(t("storage.volumes.validation.mountPath"));
      return;
    }

    setSubmitting(true);
    try {
      await volumesApi.attachVolume(volume.id, {
        virtual_machine_id: effectiveVmId,
        ...(volume.content_type === "filesystem" ? { mount_path: mountPath.trim() } : {}),
        readonly,
      });
      toast.success(t("storage.volumes.toast.attached"));
      onAttached();
      onClose();
    } catch (err: unknown) {
      toast.error(err instanceof Error ? err.message : t("storage.volumes.toast.error"));
    } finally {
      setSubmitting(false);
    }
  };

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/60 backdrop-blur-sm p-4">
      <div className="w-full max-w-md rounded-2xl border border-gray-200 dark:border-gray-800 bg-white dark:bg-[#0f1623] shadow-2xl">
        <div className="flex items-center justify-between px-5 py-4 border-b border-gray-200 dark:border-gray-800">
          <h3 className="text-base font-bold text-gray-900 dark:text-white">{t("storage.volumes.attachTitle")}</h3>
          <button type="button" onClick={onClose} className="p-1.5 rounded-lg text-gray-400 hover:text-gray-600 dark:hover:text-gray-200">
            <X className="w-5 h-5" />
          </button>
        </div>

        <form onSubmit={handleSubmit} className="p-5 space-y-4">
          <p className="text-xs text-gray-600 dark:text-gray-400">{volume.label}</p>
          <div>
            <label className="block text-xs font-semibold text-gray-700 dark:text-gray-300 mb-1">
              {t("storage.volumes.field.instance")}
            </label>
            <select
              value={effectiveVmId}
              onChange={(e) => setSelectedVmId(Number(e.target.value))}
              className="w-full rounded-xl border border-gray-300 dark:border-gray-700 bg-white dark:bg-gray-900 px-3 py-2 text-sm text-gray-900 dark:text-white"
            >
              {compatibleVms.map((vm) => (
                <option key={vm.id} value={vm.id}>
                  {vm.name} ({vm.instance_type})
                </option>
              ))}
            </select>
          </div>

          {volume.content_type === "filesystem" && (
            <div>
              <label className="block text-xs font-semibold text-gray-700 dark:text-gray-300 mb-1">
                {t("storage.volumes.field.mountPath")}
              </label>
              <input
                type="text"
                required
                value={mountPath}
                onChange={(e) => setMountPath(e.target.value)}
                className="w-full rounded-xl border border-gray-300 dark:border-gray-700 bg-white dark:bg-gray-900 px-3 py-2 text-sm text-gray-900 dark:text-white"
              />
            </div>
          )}

          {volume.content_type === "block" && (
            <div className="flex items-start gap-2 rounded-xl border border-blue-500/25 bg-blue-500/10 px-3 py-2.5 text-xs text-blue-900 dark:text-blue-200">
              <Info className="w-4 h-4 shrink-0 mt-0.5 text-blue-600 dark:text-blue-400" />
              <div>
                <div className="font-semibold mb-0.5">{t("storage.volumes.attach.blockHintTitle")}</div>
                <p className="text-[11px] leading-relaxed opacity-90">{t("storage.volumes.attach.blockHintBody")}</p>
              </div>
            </div>
          )}

          <label className="flex items-center gap-2 text-xs text-gray-700 dark:text-gray-300">
            <input type="checkbox" checked={readonly} onChange={(e) => setReadonly(e.target.checked)} />
            {t("storage.volumes.field.readonly")}
          </label>

          <div className="flex justify-end gap-2 pt-2">
            <button type="button" onClick={onClose} className="px-4 py-2 rounded-xl border border-gray-300 dark:border-gray-700 text-sm">
              {t("storage.pools.edit.cancel")}
            </button>
            <button
              type="submit"
              disabled={submitting || compatibleVms.length === 0}
              className="px-4 py-2 rounded-xl bg-blue-600 hover:bg-blue-700 text-white text-sm font-semibold disabled:opacity-50"
            >
              {t("storage.volumes.action.attach")}
            </button>
          </div>
        </form>
      </div>
    </div>
  );
}
