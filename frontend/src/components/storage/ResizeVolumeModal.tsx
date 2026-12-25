"use client";

import React, { useState } from "react";
import { AlertTriangle, X } from "lucide-react";
import { volumesApi, type StorageVolume } from "@/lib/api";
import { useI18n } from "@/lib/i18n/I18nContext";
import { useToast } from "@/lib/toast/ToastContext";
import { useModalEscape } from "@/lib/hooks/useModalEscape";
import { requiresStopToResize } from "@/lib/storage/volumeHelpers";

interface ResizeVolumeModalProps {
  volume: StorageVolume | null;
  attachedVmStatus?: string | null;
  onClose: () => void;
  onResized: () => void;
}

export function ResizeVolumeModal({ volume, attachedVmStatus = null, onClose, onResized }: ResizeVolumeModalProps) {
  const { t } = useI18n();
  const { toast } = useToast();
  useModalEscape(onClose, Boolean(volume));

  const [sizeGb, setSizeGb] = useState<number>(volume ? volume.size_gb + 10 : 20);
  const [submitting, setSubmitting] = useState(false);

  if (!volume) return null;

  const stopRequired = requiresStopToResize(volume.content_type, volume.attachment ? attachedVmStatus : null);

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (sizeGb <= volume.size_gb) {
      toast.error(t("storage.volumes.validation.resizeIncrease"));
      return;
    }

    setSubmitting(true);
    try {
      await volumesApi.resizeVolume(volume.id, sizeGb);
      toast.success(t("storage.volumes.toast.resized"));
      onResized();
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
          <h3 className="text-base font-bold text-gray-900 dark:text-white">{t("storage.volumes.resizeTitle")}</h3>
          <button type="button" onClick={onClose} className="p-1.5 rounded-lg text-gray-400 hover:text-gray-600 dark:hover:text-gray-200">
            <X className="w-5 h-5" />
          </button>
        </div>

        <form onSubmit={handleSubmit} className="p-5 space-y-4">
          {stopRequired && (
            <div className="flex items-start gap-2 rounded-xl border border-amber-500/30 bg-amber-500/10 px-3 py-2.5 text-xs text-amber-800 dark:text-amber-200">
              <AlertTriangle className="w-4 h-4 shrink-0 mt-0.5" />
              <span>{t("storage.volumes.notice.requiresStop")}</span>
            </div>
          )}

          {volume.content_type === "block" && (
            <div className="rounded-xl border border-blue-500/20 bg-blue-500/10 px-3 py-2.5 text-xs text-blue-800 dark:text-blue-200">
              {t("storage.volumes.notice.guestFsExpand")}
            </div>
          )}

          <div>
            <label className="block text-xs font-semibold text-gray-700 dark:text-gray-300 mb-1">
              {t("storage.volumes.field.newSize")} ({volume.size_gb} GiB → GiB)
            </label>
            <input
              type="number"
              min={volume.size_gb + 1}
              max={10000}
              required
              value={sizeGb}
              onChange={(e) => setSizeGb(Number(e.target.value))}
              className="w-full rounded-xl border border-gray-300 dark:border-gray-700 bg-white dark:bg-gray-900 px-3 py-2 text-sm text-gray-900 dark:text-white"
            />
          </div>

          <div className="flex justify-end gap-2 pt-2">
            <button type="button" onClick={onClose} className="px-4 py-2 rounded-xl border border-gray-300 dark:border-gray-700 text-sm">
              {t("storage.pools.edit.cancel")}
            </button>
            <button
              type="submit"
              disabled={submitting || stopRequired}
              className="px-4 py-2 rounded-xl bg-blue-600 hover:bg-blue-700 text-white text-sm font-semibold disabled:opacity-50"
            >
              {t("storage.volumes.action.resize")}
            </button>
          </div>
        </form>
      </div>
    </div>
  );
}
