"use client";

import React, { useCallback, useEffect, useState } from "react";
import {
  X,
  HardDrive,
  RefreshCw,
  AlertTriangle,
  CheckCircle2,
  Edit3,
  Star,
  EyeOff,
} from "lucide-react";
import { useI18n } from "@/lib/i18n/I18nContext";
import { useToast } from "@/lib/toast/ToastContext";
import { useModalEscape } from "@/lib/hooks/useModalEscape";
import { ApiError } from "@/lib/api/client";
import { hostsApi } from "@/lib/api/hosts";
import { storagePoolsApi, type HostStoragePool } from "@/lib/api/storagePools";
import type { HostNode } from "@/lib/api/types";
import { EditStoragePoolModal } from "./EditStoragePoolModal";
import { RowActions } from "@/components/ui/rowActions/RowActions";
import { type RowAction } from "@/components/ui/rowActions/types";

export interface HostStoragePoolsDrawerProps {
  host: HostNode;
  onClose: () => void;
  onChanged: () => void;
}

/**
 * Edit-only drawer listing auto-discovered storage pools on a compute node (z-[60]).
 */
export function HostStoragePoolsDrawer({
  host,
  onClose,
  onChanged,
}: HostStoragePoolsDrawerProps) {
  const { t } = useI18n();
  const { toast } = useToast();

  const [pools, setPools] = useState<HostStoragePool[]>([]);
  const [loading, setLoading] = useState(true);
  const [syncing, setSyncing] = useState(false);
  const [editingPool, setEditingPool] = useState<HostStoragePool | null>(null);

  useModalEscape(onClose, editingPool === null);

  const loadPools = useCallback(async () => {
    setLoading(true);
    try {
      const res = await storagePoolsApi.adminGetHostStoragePools(host.id);
      setPools(res.data ?? []);
    } catch (err: unknown) {
      const msg =
        err instanceof ApiError ? err.message : t("storage.pools.loadError");
      toast.error(msg);
    } finally {
      setLoading(false);
    }
  }, [host.id, t, toast]);

  useEffect(() => {
    void loadPools();
  }, [loadPools]);

  const handleSync = async () => {
    setSyncing(true);
    try {
      const res = await hostsApi.adminSyncHostResources(host.id);
      toast.success(
        t("storage.pools.syncSuccess", {
          count: String(res.newly_discovered_pools_count ?? 0),
        })
      );
      await loadPools();
      onChanged();
    } catch (err: unknown) {
      const msg =
        err instanceof ApiError ? err.message : t("storage.pools.toast.error");
      toast.error(msg);
    } finally {
      setSyncing(false);
    }
  };

  const handleEnable = async (pool: HostStoragePool) => {
    try {
      await storagePoolsApi.adminUpdateStoragePoolPolicy(host.id, pool.id, {
        is_active: true,
      });
      toast.success(t("storage.pools.toast.updated"));
      await loadPools();
      onChanged();
    } catch (err: unknown) {
      toast.error(err instanceof ApiError ? err.message : t("storage.pools.toast.error"));
    }
  };

  const handleDismiss = async (pool: HostStoragePool) => {
    try {
      await storagePoolsApi.adminUpdateStoragePoolPolicy(host.id, pool.id, {
        is_active: false,
      });
      toast.success(t("storage.pools.toast.updated"));
      await loadPools();
      onChanged();
    } catch (err: unknown) {
      toast.error(err instanceof ApiError ? err.message : t("storage.pools.toast.error"));
    }
  };

  const handleSetDefault = async (pool: HostStoragePool) => {
    try {
      await storagePoolsApi.adminSetDefaultStoragePool(host.id, pool.id);
      toast.success(t("storage.pools.toast.defaultUpdated"));
      await loadPools();
      onChanged();
    } catch (err: unknown) {
      toast.error(err instanceof ApiError ? err.message : t("storage.pools.toast.error"));
    }
  };

  const buildActions = (pool: HostStoragePool): RowAction[] => {
    const actions: RowAction[] = [];

    if (pool.needs_review) {
      actions.push({
        id: `enable-${pool.id}`,
        label: t("storage.pools.action.enable"),
        icon: CheckCircle2,
        severity: "safe",
        disabled: pool.supported_volume_types.length === 0,
        disabledReason:
          pool.supported_volume_types.length === 0
            ? t("storage.pools.warning.unsupportedDriver")
            : undefined,
        onSelect: () => void handleEnable(pool),
      });
      actions.push({
        id: `dismiss-${pool.id}`,
        label: t("storage.pools.action.dismiss"),
        icon: EyeOff,
        severity: "caution",
        onSelect: () => void handleDismiss(pool),
      });
    }

    actions.push({
      id: `edit-${pool.id}`,
      label: t("storage.pools.action.edit"),
      icon: Edit3,
      severity: "safe",
      onSelect: () => setEditingPool(pool),
    });

    if (!pool.is_default && pool.is_active && pool.status === "created" && pool.allow_instances) {
      actions.push({
        id: `default-${pool.id}`,
        label: t("storage.pools.action.setDefault"),
        icon: Star,
        severity: "caution",
        onSelect: () => void handleSetDefault(pool),
      });
    }

    return actions;
  };

  return (
    <div
      className="fixed inset-0 z-[60] flex justify-end bg-black/50 backdrop-blur-sm"
      data-testid="host-storage-pools-drawer"
    >
      <div className="bg-white dark:bg-gray-900 border-l border-gray-200 dark:border-gray-800 w-full max-w-3xl h-full flex flex-col shadow-2xl">
        <div className="flex items-center justify-between px-6 py-4 border-b border-gray-200 dark:border-gray-800">
          <div className="flex items-center space-x-3">
            <HardDrive className="w-5 h-5 text-indigo-500" />
            <div>
              <h2 className="text-lg font-bold text-gray-900 dark:text-white">
                {t("storage.pools.title")} — {host.name}
              </h2>
              <p className="text-xs text-gray-500 dark:text-gray-400">
                {t("storage.pools.subtitle", { host: host.name })}
              </p>
            </div>
          </div>
          <div className="flex items-center space-x-2">
            <button
              type="button"
              onClick={() => void handleSync()}
              disabled={syncing}
              className="inline-flex items-center space-x-1.5 px-3 py-1.5 rounded-lg bg-indigo-50 dark:bg-indigo-950/40 text-indigo-700 dark:text-indigo-300 border border-indigo-200 dark:border-indigo-800 text-xs font-medium hover:bg-indigo-100 dark:hover:bg-indigo-900/40 disabled:opacity-60 transition-colors"
            >
              <RefreshCw className={`w-3.5 h-3.5 ${syncing ? "animate-spin" : ""}`} />
              <span>{t("storage.pools.sync")}</span>
            </button>
            <button
              type="button"
              onClick={onClose}
              className="p-1.5 rounded-lg text-gray-400 hover:text-gray-600 dark:hover:text-gray-200 hover:bg-gray-100 dark:hover:bg-gray-800 transition-colors"
              aria-label={t("storage.pools.action.close")}
            >
              <X className="w-5 h-5" />
            </button>
          </div>
        </div>

        <div className="flex-1 overflow-y-auto p-6 space-y-4">
          {host.driver === "lxd" && (
            <div className="flex items-start space-x-2.5 p-3 rounded-xl bg-amber-50 dark:bg-amber-950/30 border border-amber-200 dark:border-amber-800 text-xs text-amber-800 dark:text-amber-300">
              <AlertTriangle className="w-4 h-4 shrink-0 mt-0.5" />
              <span>{t("storage.pools.warning.lxdExperimental")}</span>
            </div>
          )}

          {loading ? (
            <p className="text-sm text-gray-500 dark:text-gray-400 py-8 text-center">
              {t("storage.pools.loading")}
            </p>
          ) : pools.length === 0 ? (
            <p className="text-sm text-gray-500 dark:text-gray-400 py-8 text-center">
              {t("storage.pools.empty")}
            </p>
          ) : (
            <div className="space-y-3">
              {pools.map((pool) => (
                <div
                  key={pool.id}
                  data-testid={`storage-pool-row-${pool.name}`}
                  className="p-4 rounded-xl border border-gray-200 dark:border-gray-800 bg-gray-50/50 dark:bg-gray-800/30 space-y-2.5"
                >
                  <div className="flex items-start justify-between gap-4">
                    <div className="space-y-1">
                      <div className="flex flex-wrap items-center gap-2">
                        <span className="font-mono font-semibold text-sm text-gray-900 dark:text-white">
                          {pool.name}
                        </span>
                        <span className="px-2 py-0.5 rounded-full text-[10px] font-semibold bg-gray-200 dark:bg-gray-700 text-gray-700 dark:text-gray-200 uppercase">
                          {pool.driver}
                        </span>
                        {pool.is_default && (
                          <span className="px-2 py-0.5 rounded-full text-[10px] font-semibold bg-indigo-100 dark:bg-indigo-900/50 text-indigo-700 dark:text-indigo-300">
                            {t("storage.pools.defaultBadge")}
                          </span>
                        )}
                        <span
                          className={`px-2 py-0.5 rounded-full text-[10px] font-semibold ${
                            pool.is_active
                              ? "bg-emerald-100 dark:bg-emerald-900/40 text-emerald-700 dark:text-emerald-300"
                              : "bg-gray-200 dark:bg-gray-700 text-gray-600 dark:text-gray-300"
                          }`}
                        >
                          {pool.is_active
                            ? t("storage.pools.activeBadge")
                            : t("storage.pools.inactiveBadge")}
                        </span>
                        {pool.needs_review && (
                          <span className="px-2 py-0.5 rounded-full text-[10px] font-semibold bg-amber-100 dark:bg-amber-900/50 text-amber-800 dark:text-amber-300">
                            {t("storage.pools.needsReviewBadge")}
                          </span>
                        )}
                        {pool.cutoff_tripped && (
                          <span className="px-2 py-0.5 rounded-full text-[10px] font-semibold bg-red-100 dark:bg-red-900/50 text-red-700 dark:text-red-300">
                            {t("storage.pools.cutoffBadge")}
                          </span>
                        )}
                      </div>
                      <div className="flex flex-wrap gap-x-4 gap-y-1 text-xs text-gray-600 dark:text-gray-400">
                        <span>
                          {t(`storage.pools.usage.${pool.usage}` as Parameters<typeof t>[0])}
                        </span>
                        <span>
                          {pool.used_gb} / {pool.total_gb} GiB
                        </span>
                        <span>
                          {t("storage.pools.col.committed")}: {pool.committed_gb} GiB
                        </span>
                        <span>{pool.disk_overcommit}x</span>
                        <span>cutoff {pool.max_physical_usage_percent}%</span>
                      </div>
                    </div>

                    <div className="shrink-0">
                      <RowActions actions={buildActions(pool)} />
                    </div>
                  </div>

                  {pool.zfs_refquota_advisory && (
                    <div className="flex items-start space-x-2 p-2.5 rounded-lg bg-sky-50 dark:bg-sky-950/30 border border-sky-200 dark:border-sky-800 text-[11px] text-sky-800 dark:text-sky-300">
                      <AlertTriangle className="w-3.5 h-3.5 shrink-0 mt-0.5" />
                      <span>{t("storage.pools.warning.zfsRefquota")}</span>
                    </div>
                  )}

                  {pool.driver === "dir" && (
                    <div className="flex items-start space-x-2 p-2.5 rounded-lg bg-amber-50 dark:bg-amber-950/30 border border-amber-200 dark:border-amber-800 text-[11px] text-amber-800 dark:text-amber-300">
                      <AlertTriangle className="w-3.5 h-3.5 shrink-0 mt-0.5" />
                      <span>{t("storage.pools.warning.dirNonCowSnapshots")}</span>
                    </div>
                  )}

                  {pool.supported_volume_types.length === 0 && (
                    <div className="flex items-start space-x-2 p-2.5 rounded-lg bg-amber-50 dark:bg-amber-950/30 border border-amber-200 dark:border-amber-800 text-[11px] text-amber-800 dark:text-amber-300">
                      <AlertTriangle className="w-3.5 h-3.5 shrink-0 mt-0.5" />
                      <span>{t("storage.pools.warning.unsupportedDriver")}</span>
                    </div>
                  )}
                </div>
              ))}
            </div>
          )}
        </div>
      </div>

      {editingPool && (
        <EditStoragePoolModal
          hostId={host.id}
          pool={editingPool}
          onClose={() => setEditingPool(null)}
          onSaved={() => {
            setEditingPool(null);
            void loadPools();
            onChanged();
          }}
        />
      )}
    </div>
  );
}
