"use client";

import React, { useState, useMemo } from "react";
import { X, Edit3, AlertTriangle } from "lucide-react";
import { useI18n } from "@/lib/i18n/I18nContext";
import { useToast } from "@/lib/toast/ToastContext";
import { useModalEscape } from "@/lib/hooks/useModalEscape";
import { ApiError } from "@/lib/api/client";
import {
  storagePoolsApi,
  type HostStoragePool,
  type StoragePoolUsage,
  type InstanceTypeScope,
} from "@/lib/api/storagePools";
import { shouldShowAllowedInstanceTypes } from "@/lib/storage/poolHelpers";

export interface EditStoragePoolModalProps {
  hostId: number;
  pool: HostStoragePool;
  onClose: () => void;
  onSaved: (updated: HostStoragePool) => void;
}

/**
 * Policy edit modal for an auto-discovered storage pool (renders at z-[70] above drawer).
 */
export function EditStoragePoolModal({
  hostId,
  pool,
  onClose,
  onSaved,
}: EditStoragePoolModalProps) {
  const { t } = useI18n();
  const { toast } = useToast();

  const [usage, setUsage] = useState<StoragePoolUsage>(pool.usage);
  const [allowedTypes, setAllowedTypes] = useState<InstanceTypeScope>(
    pool.allowed_instance_types
  );
  const [isActive, setIsActive] = useState<boolean>(pool.is_active);
  const [allowSnapshots, setAllowSnapshots] = useState<boolean>(pool.allow_snapshots);
  const [manualTotalGb, setManualTotalGb] = useState<string>(
    pool.manual_total_gb !== null ? String(pool.manual_total_gb) : ""
  );
  const [diskReserveGb, setDiskReserveGb] = useState<string>(
    pool.disk_reserve_gb !== null ? String(pool.disk_reserve_gb) : ""
  );
  const [diskOvercommit, setDiskOvercommit] = useState<string>(
    String(pool.disk_overcommit ?? 1)
  );
  const [cutoffPercent, setCutoffPercent] = useState<string>(
    String(pool.max_physical_usage_percent ?? 85)
  );
  const [maxVolumeSizeGb, setMaxVolumeSizeGb] = useState<string>(
    pool.max_volume_size_gb !== null ? String(pool.max_volume_size_gb) : ""
  );
  const [saving, setSaving] = useState(false);

  useModalEscape(onClose, true);

  const unsupportedDriver = pool.supported_volume_types.length === 0;
  const showAllowedTypes = useMemo(
    () => shouldShowAllowedInstanceTypes(usage),
    [usage]
  );

  const parseOptionalInt = (raw: string): number | null => {
    const trimmed = raw.trim();
    if (trimmed === "") return null;
    const parsed = parseInt(trimmed, 10);
    return Number.isNaN(parsed) ? null : parsed;
  };

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    setSaving(true);
    try {
      const res = await storagePoolsApi.adminUpdateStoragePoolPolicy(hostId, pool.id, {
        usage,
        allowed_instance_types: allowedTypes,
        is_active: isActive,
        allow_snapshots: allowSnapshots,
        manual_total_gb: parseOptionalInt(manualTotalGb),
        disk_reserve_gb: parseOptionalInt(diskReserveGb),
        disk_overcommit: parseFloat(diskOvercommit) || 1,
        max_physical_usage_percent: parseInt(cutoffPercent, 10) || 85,
        max_volume_size_gb: parseOptionalInt(maxVolumeSizeGb),
      });
      toast.success(t("storage.pools.toast.updated"));
      onSaved(res.storage_pool);
    } catch (err: unknown) {
      const msg =
        err instanceof ApiError
          ? err.message
          : err instanceof Error
          ? err.message
          : t("storage.pools.toast.error");
      toast.error(msg);
    } finally {
      setSaving(false);
    }
  };

  return (
    <div
      className="fixed inset-0 z-[70] flex items-center justify-center bg-black/60 backdrop-blur-sm p-4"
      data-testid="edit-storage-pool-modal"
    >
      <div className="bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-800 rounded-2xl shadow-2xl max-w-lg w-full overflow-hidden">
        <div className="flex items-center justify-between px-6 py-4 border-b border-gray-200 dark:border-gray-800">
          <div className="flex items-center space-x-2.5">
            <Edit3 className="w-5 h-5 text-indigo-500" />
            <div>
              <h2 className="text-base font-bold text-gray-900 dark:text-white">
                {t("storage.pools.edit.title")}
              </h2>
              <p className="text-xs text-gray-500 dark:text-gray-400 font-mono">
                {pool.name} ({pool.driver})
              </p>
            </div>
          </div>
          <button
            type="button"
            onClick={onClose}
            className="p-1.5 rounded-lg text-gray-400 hover:text-gray-600 dark:hover:text-gray-200 hover:bg-gray-100 dark:hover:bg-gray-800 transition-colors"
            aria-label={t("storage.pools.action.close")}
          >
            <X className="w-5 h-5" />
          </button>
        </div>

        <form onSubmit={handleSubmit} className="p-6 space-y-4 max-h-[80vh] overflow-y-auto">
          {unsupportedDriver && (
            <div className="flex items-start space-x-2 p-3 rounded-xl bg-amber-50 dark:bg-amber-950/30 border border-amber-200 dark:border-amber-800 text-xs text-amber-800 dark:text-amber-300">
              <AlertTriangle className="w-4 h-4 shrink-0 mt-0.5" />
              <span>{t("storage.pools.warning.unsupportedDriver")}</span>
            </div>
          )}

          <div className="grid grid-cols-2 gap-3">
            <div>
              <label className="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1">
                {t("storage.pools.edit.usageLabel")}
              </label>
              <select
                value={usage}
                onChange={(e) => setUsage(e.target.value as StoragePoolUsage)}
                disabled={!pool.supports_root}
                data-testid="edit-pool-usage-select"
                className="w-full px-3 py-2 rounded-lg bg-white dark:bg-gray-950 border border-gray-300 dark:border-gray-700 text-xs text-gray-900 dark:text-white disabled:opacity-60"
              >
                <option value="instances">{t("storage.pools.usage.instances")}</option>
                <option value="volumes">{t("storage.pools.usage.volumes")}</option>
                <option value="instances_and_volumes">
                  {t("storage.pools.usage.instances_and_volumes")}
                </option>
              </select>
            </div>

            {showAllowedTypes && (
              <div>
                <label className="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1">
                  {t("storage.pools.edit.allowedTypesLabel")}
                </label>
                <select
                  value={allowedTypes}
                  onChange={(e) => setAllowedTypes(e.target.value as InstanceTypeScope)}
                  data-testid="edit-pool-types-select"
                  className="w-full px-3 py-2 rounded-lg bg-white dark:bg-gray-950 border border-gray-300 dark:border-gray-700 text-xs text-gray-900 dark:text-white"
                >
                  <option value="both">{t("storage.pools.types.both")}</option>
                  <option value="virtual-machine">
                    {t("storage.pools.types.virtual-machine")}
                  </option>
                  <option value="container">{t("storage.pools.types.container")}</option>
                </select>
              </div>
            )}
          </div>

          <div className="flex flex-wrap gap-4 pt-1">
            <label className="flex items-center space-x-2 text-xs text-gray-700 dark:text-gray-300 cursor-pointer">
              <input
                type="checkbox"
                checked={isActive}
                disabled={unsupportedDriver}
                onChange={(e) => setIsActive(e.target.checked)}
                className="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"
              />
              <span>{t("storage.pools.edit.activeLabel")}</span>
            </label>
            <label className="flex items-center space-x-2 text-xs text-gray-700 dark:text-gray-300 cursor-pointer">
              <input
                type="checkbox"
                checked={allowSnapshots}
                onChange={(e) => setAllowSnapshots(e.target.checked)}
                className="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"
              />
              <span>{t("storage.pools.edit.allowSnapshotsLabel")}</span>
            </label>
          </div>

          {pool.driver === "dir" && (
            <div className="flex items-start space-x-2 p-2.5 rounded-lg bg-amber-50 dark:bg-amber-950/30 border border-amber-200 dark:border-amber-800 text-[11px] text-amber-800 dark:text-amber-300">
              <AlertTriangle className="w-3.5 h-3.5 shrink-0 mt-0.5" />
              <span>{t("storage.pools.warning.dirNonCowSnapshots")}</span>
            </div>
          )}

          {pool.zfs_refquota_advisory && (
            <div className="flex items-start space-x-2 p-2.5 rounded-lg bg-sky-50 dark:bg-sky-950/30 border border-sky-200 dark:border-sky-800 text-[11px] text-sky-800 dark:text-sky-300">
              <AlertTriangle className="w-3.5 h-3.5 shrink-0 mt-0.5" />
              <span>{t("storage.pools.warning.zfsRefquota")}</span>
            </div>
          )}

          <div className="grid grid-cols-2 gap-3">
            <div>
              <label className="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1">
                {t("storage.pools.edit.manualTotalLabel")}
              </label>
              <input
                type="number"
                min={1}
                value={manualTotalGb}
                onChange={(e) => setManualTotalGb(e.target.value)}
                className="w-full px-3 py-2 rounded-lg bg-white dark:bg-gray-950 border border-gray-300 dark:border-gray-700 text-xs text-gray-900 dark:text-white"
              />
            </div>
            <div>
              <label className="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1">
                {t("storage.pools.edit.reserveLabel")}
              </label>
              <input
                type="number"
                min={0}
                value={diskReserveGb}
                onChange={(e) => setDiskReserveGb(e.target.value)}
                className="w-full px-3 py-2 rounded-lg bg-white dark:bg-gray-950 border border-gray-300 dark:border-gray-700 text-xs text-gray-900 dark:text-white"
              />
            </div>
            <div>
              <label className="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1">
                {t("storage.pools.edit.overcommitLabel")}
              </label>
              <input
                type="number"
                step="0.1"
                min={1}
                max={4}
                value={diskOvercommit}
                onChange={(e) => setDiskOvercommit(e.target.value)}
                className="w-full px-3 py-2 rounded-lg bg-white dark:bg-gray-950 border border-gray-300 dark:border-gray-700 text-xs text-gray-900 dark:text-white"
              />
            </div>
            <div>
              <label className="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1">
                {t("storage.pools.edit.cutoffLabel")}
              </label>
              <input
                type="number"
                min={1}
                max={99}
                value={cutoffPercent}
                onChange={(e) => setCutoffPercent(e.target.value)}
                className="w-full px-3 py-2 rounded-lg bg-white dark:bg-gray-950 border border-gray-300 dark:border-gray-700 text-xs text-gray-900 dark:text-white"
              />
            </div>
          </div>

          <div>
            <label className="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1">
              {t("storage.pools.edit.maxVolumeSizeLabel")}
            </label>
            <input
              type="number"
              min={1}
              value={maxVolumeSizeGb}
              onChange={(e) => setMaxVolumeSizeGb(e.target.value)}
              className="w-full px-3 py-2 rounded-lg bg-white dark:bg-gray-950 border border-gray-300 dark:border-gray-700 text-xs text-gray-900 dark:text-white"
            />
          </div>

          <div className="flex justify-end space-x-2 pt-3 border-t border-gray-200 dark:border-gray-800">
            <button
              type="button"
              onClick={onClose}
              className="px-4 py-2 rounded-xl border border-gray-300 dark:border-gray-700 text-xs font-medium text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-800 transition-colors"
            >
              {t("storage.pools.edit.cancel")}
            </button>
            <button
              type="submit"
              disabled={saving}
              className="px-4 py-2 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-xs font-semibold text-white disabled:opacity-60 transition-colors"
            >
              {saving ? t("storage.pools.edit.saving") : t("storage.pools.edit.save")}
            </button>
          </div>
        </form>
      </div>
    </div>
  );
}
