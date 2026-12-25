"use client";

import React, { useState } from "react";
import { X, Edit3, AlertTriangle, ChevronDown, ChevronUp } from "lucide-react";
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
import { ZfsRefquotaTip } from "./StoragePoolCard";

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
  const [isActive, setIsActive] = useState<boolean>(
    pool.needs_review && pool.supported_volume_types.length > 0 ? true : pool.is_active
  );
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
  const [showAdvanced, setShowAdvanced] = useState<boolean>(false);
  const [saving, setSaving] = useState(false);

  useModalEscape(onClose, !saving);

  const unsupportedDriver = pool.supported_volume_types.length === 0;
  const showAllowedTypes = shouldShowAllowedInstanceTypes(usage);
  const showMaxVolumeSize = usage !== "instances";
  const effectiveCapLabel = manualTotalGb.trim()
    ? `${manualTotalGb.trim()} GiB`
    : t("storage.pools.edit.autoCapSummary", { total: pool.total_gb });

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
      <div className="bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-800 rounded-2xl shadow-2xl max-w-xl w-full overflow-hidden">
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

        <form onSubmit={handleSubmit} className="p-6 space-y-4 max-h-[92vh] overflow-y-auto">
          <div className="grid grid-cols-3 gap-2 p-3 rounded-xl bg-gray-50 dark:bg-gray-800/60 border border-gray-200 dark:border-gray-700/70 text-xs">
            <div>
              <span className="text-[10px] text-gray-500 dark:text-gray-400 block">
                {t("storage.pools.metric.discovered")}
              </span>
              <span className="font-mono font-semibold text-gray-900 dark:text-white">
                {pool.total_gb} GiB
              </span>
            </div>
            <div>
              <span className="text-[10px] text-gray-500 dark:text-gray-400 block">
                {t("storage.pools.metric.used")}
              </span>
              <span className="font-mono font-semibold text-gray-900 dark:text-white">
                {pool.used_gb} GiB
              </span>
            </div>
            <div>
              <span className="text-[10px] text-gray-500 dark:text-gray-400 block">
                {t("storage.pools.col.committed")}
              </span>
              <span className="font-mono font-semibold text-gray-900 dark:text-white">
                {pool.committed_gb} GiB
              </span>
            </div>
          </div>

          {unsupportedDriver && (
            <div className="flex items-start space-x-2 p-3 rounded-xl bg-amber-50 dark:bg-amber-950/30 border border-amber-200 dark:border-amber-800 text-xs text-amber-800 dark:text-amber-300">
              <AlertTriangle className="w-4 h-4 shrink-0 mt-0.5" />
              <span>{t("storage.pools.warning.unsupportedDriver")}</span>
            </div>
          )}

          <div
            className={`flex items-center justify-between gap-4 p-3.5 rounded-xl border transition-colors ${
              isActive
                ? "bg-emerald-50/70 dark:bg-emerald-950/25 border-emerald-200 dark:border-emerald-800/70"
                : "bg-amber-50/70 dark:bg-amber-950/25 border-amber-200 dark:border-amber-800/70"
            }`}
          >
            <div className="min-w-0 space-y-0.5">
              <span className="text-xs font-semibold text-gray-900 dark:text-white block">
                {t("storage.pools.edit.activeLabel")}
              </span>
              <p
                className={`text-[11px] ${
                  isActive
                    ? "text-emerald-800 dark:text-emerald-300"
                    : "text-amber-800 dark:text-amber-300"
                }`}
              >
                {isActive
                  ? t("storage.pools.edit.statusActiveDesc")
                  : t("storage.pools.edit.statusInactiveDesc")}
              </p>
              {pool.needs_review && isActive && (
                <p className="text-[11px] font-medium text-emerald-700 dark:text-emerald-400">
                  {t("storage.pools.edit.needsReviewEnableHint")}
                </p>
              )}
            </div>
            <button
              type="button"
              role="switch"
              aria-checked={isActive}
              aria-label={t("storage.pools.edit.activeLabel")}
              disabled={unsupportedDriver}
              onClick={() => setIsActive((prev) => !prev)}
              className={`relative inline-flex h-6 w-11 shrink-0 items-center rounded-full transition-colors focus:outline-none focus:ring-2 focus:ring-indigo-500 disabled:opacity-50 disabled:cursor-not-allowed ${
                isActive ? "bg-emerald-600" : "bg-gray-300 dark:bg-gray-700"
              }`}
            >
              <span
                className={`inline-block h-4 w-4 transform rounded-full bg-white shadow transition-transform ${
                  isActive ? "translate-x-6" : "translate-x-1"
                }`}
              />
            </button>
          </div>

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

          <div className="pt-1">
            <label className="flex items-start space-x-2.5 text-xs text-gray-700 dark:text-gray-300 cursor-pointer">
              <input
                type="checkbox"
                checked={allowSnapshots}
                onChange={(e) => setAllowSnapshots(e.target.checked)}
                className="mt-0.5 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"
              />
              <span>
                <span className="font-medium block">
                  {t("storage.pools.edit.allowSnapshotsLabel")}
                </span>
                <span className="text-[11px] text-gray-500 dark:text-gray-400">
                  {t("storage.pools.edit.allowSnapshotsHint")}
                </span>
              </span>
            </label>
          </div>

          {pool.driver === "dir" && (
            <div className="flex items-start space-x-2 p-2.5 rounded-lg bg-amber-50 dark:bg-amber-950/30 border border-amber-200 dark:border-amber-800 text-[11px] text-amber-800 dark:text-amber-300">
              <AlertTriangle className="w-3.5 h-3.5 shrink-0 mt-0.5" />
              <span>{t("storage.pools.warning.dirNonCowSnapshots")}</span>
            </div>
          )}

          {pool.zfs_refquota_advisory && <ZfsRefquotaTip poolName={pool.name} />}

          <div className="rounded-xl border border-gray-200 dark:border-gray-800 overflow-hidden">
            <button
              type="button"
              onClick={() => setShowAdvanced((prev) => !prev)}
              className="w-full flex items-center justify-between px-4 py-3 bg-gray-50 dark:bg-gray-800/50 hover:bg-gray-100 dark:hover:bg-gray-800 text-left transition-colors"
            >
              <div>
                <span className="text-xs font-semibold text-gray-800 dark:text-gray-200 block">
                  {t("storage.pools.edit.advancedTitle")}
                </span>
                <span className="text-[11px] text-gray-500 dark:text-gray-400">
                  {t("storage.pools.edit.advancedSummary", {
                    cap: effectiveCapLabel,
                    overcommit: diskOvercommit || "1",
                    cutoff: cutoffPercent || "85",
                  })}
                </span>
              </div>
              {showAdvanced ? (
                <ChevronUp className="w-4 h-4 text-gray-500 shrink-0" />
              ) : (
                <ChevronDown className="w-4 h-4 text-gray-500 shrink-0" />
              )}
            </button>

            {showAdvanced && (
              <div className="p-4 space-y-3 border-t border-gray-200 dark:border-gray-800">
                <div className="grid grid-cols-2 gap-3">
                  <div>
                    <label className="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1">
                      {t("storage.pools.edit.manualTotalLabel")}
                    </label>
                    <input
                      type="number"
                      min={1}
                      value={manualTotalGb}
                      placeholder={t("storage.pools.edit.manualTotalPlaceholder", {
                        total: pool.total_gb,
                      })}
                      onChange={(e) => setManualTotalGb(e.target.value)}
                      className="w-full px-3 py-2 rounded-lg bg-white dark:bg-gray-950 border border-gray-300 dark:border-gray-700 text-xs text-gray-900 dark:text-white"
                    />
                    <p className="mt-1 text-[10px] text-gray-500 dark:text-gray-400">
                      {t("storage.pools.edit.manualTotalHint")}
                    </p>
                  </div>
                  <div>
                    <label className="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1">
                      {t("storage.pools.edit.reserveLabel")}
                    </label>
                    <input
                      type="number"
                      min={0}
                      value={diskReserveGb}
                      placeholder={t("storage.pools.edit.reservePlaceholder", {
                        reserve: pool.effective_reserve_gb,
                      })}
                      onChange={(e) => setDiskReserveGb(e.target.value)}
                      className="w-full px-3 py-2 rounded-lg bg-white dark:bg-gray-950 border border-gray-300 dark:border-gray-700 text-xs text-gray-900 dark:text-white"
                    />
                    <p className="mt-1 text-[10px] text-gray-500 dark:text-gray-400">
                      {t("storage.pools.edit.reserveHint")}
                    </p>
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
                    <p className="mt-1 text-[10px] text-gray-500 dark:text-gray-400">
                      {t("storage.pools.edit.overcommitHint")}
                    </p>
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
                    <p className="mt-1 text-[10px] text-gray-500 dark:text-gray-400">
                      {t("storage.pools.edit.cutoffHint")}
                    </p>
                  </div>
                </div>

                {showMaxVolumeSize && (
                  <div>
                    <label className="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1">
                      {t("storage.pools.edit.maxVolumeSizeLabel")}
                    </label>
                    <input
                      type="number"
                      min={1}
                      value={maxVolumeSizeGb}
                      placeholder={t("storage.pools.edit.maxVolumeSizePlaceholder")}
                      onChange={(e) => setMaxVolumeSizeGb(e.target.value)}
                      className="w-full px-3 py-2 rounded-lg bg-white dark:bg-gray-950 border border-gray-300 dark:border-gray-700 text-xs text-gray-900 dark:text-white"
                    />
                    <p className="mt-1 text-[10px] text-gray-500 dark:text-gray-400">
                      {t("storage.pools.edit.maxVolumeSizeHint")}
                    </p>
                  </div>
                )}
              </div>
            )}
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
