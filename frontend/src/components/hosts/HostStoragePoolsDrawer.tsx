"use client";

import React, { useCallback, useEffect, useState } from "react";
import { X, HardDrive, RefreshCw, AlertTriangle } from "lucide-react";
import { useI18n } from "@/lib/i18n/I18nContext";
import { useToast } from "@/lib/toast/ToastContext";
import { useModalEscape } from "@/lib/hooks/useModalEscape";
import { ApiError } from "@/lib/api/client";
import { hostsApi } from "@/lib/api/hosts";
import {
  storagePoolsApi,
  type HostStoragePool,
  type StoragePoolUsage,
} from "@/lib/api/storagePools";
import type { HostNode } from "@/lib/api/types";
import { EditStoragePoolModal } from "./EditStoragePoolModal";
import { StoragePoolCard } from "./StoragePoolCard";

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
  const [busyPoolId, setBusyPoolId] = useState<number | null>(null);
  const [editingPool, setEditingPool] = useState<HostStoragePool | null>(null);

  useModalEscape(onClose, editingPool === null);

  const loadPools = useCallback(async () => {
    setLoading(true);
    try {
      const res = await storagePoolsApi.adminGetHostStoragePools(host.id);
      setPools(res.data ?? []);
    } catch (err: unknown) {
      toast.error(err instanceof ApiError ? err.message : t("storage.pools.loadError"));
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
      toast.error(err instanceof ApiError ? err.message : t("storage.pools.toast.error"));
    } finally {
      setSyncing(false);
    }
  };

  const handleQuickReview = async (
    pool: HostStoragePool,
    patch: { is_active: boolean; usage?: StoragePoolUsage }
  ) => {
    setBusyPoolId(pool.id);
    try {
      await storagePoolsApi.adminUpdateStoragePoolPolicy(host.id, pool.id, patch);
      toast.success(t("storage.pools.toast.updated"));
      await loadPools();
      onChanged();
    } catch (err: unknown) {
      toast.error(err instanceof ApiError ? err.message : t("storage.pools.toast.error"));
    } finally {
      setBusyPoolId(null);
    }
  };

  const handleSetDefault = async (pool: HostStoragePool) => {
    setBusyPoolId(pool.id);
    try {
      await storagePoolsApi.adminSetDefaultStoragePool(host.id, pool.id);
      toast.success(t("storage.pools.toast.defaultUpdated"));
      await loadPools();
      onChanged();
    } catch (err: unknown) {
      toast.error(err instanceof ApiError ? err.message : t("storage.pools.toast.error"));
    } finally {
      setBusyPoolId(null);
    }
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
                <StoragePoolCard
                  key={pool.id}
                  pool={pool}
                  busy={busyPoolId === pool.id}
                  onEdit={setEditingPool}
                  onSetDefault={(p) => void handleSetDefault(p)}
                  onQuickReview={(p, patch) => void handleQuickReview(p, patch)}
                />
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
