"use client";

import React, { useCallback, useEffect, useState } from "react";
import { AlertTriangle, ArrowLeft, CheckCircle2, HardDrive, Loader2, RefreshCw } from "lucide-react";
import type { HostNode } from "@/lib/api";
import { hostsApi } from "@/lib/api/hosts";
import {
  storagePoolsApi,
  type HostStoragePool,
  type StoragePoolUsage,
} from "@/lib/api/storagePools";
import { ApiError } from "@/lib/api/client";
import { useI18n } from "@/lib/i18n/I18nContext";
import { useToast } from "@/lib/toast/ToastContext";
import { StoragePoolCard } from "./StoragePoolCard";
import { EditStoragePoolModal } from "./EditStoragePoolModal";

export interface NodeOnboardingPoolsStepProps {
  host: HostNode;
  onBack: () => void;
  onFinish: () => void;
  onChanged: () => void;
}

/**
 * Wizard Step 3: Review, activate, dismiss, or configure auto-discovered storage pools.
 */
export function NodeOnboardingPoolsStep({
  host,
  onBack,
  onFinish,
  onChanged,
}: NodeOnboardingPoolsStepProps) {
  const { t } = useI18n();
  const { toast } = useToast();

  const [pools, setPools] = useState<HostStoragePool[]>([]);
  const [loading, setLoading] = useState(true);
  const [syncing, setSyncing] = useState(false);
  const [busyPoolId, setBusyPoolId] = useState<number | null>(null);
  const [editingPool, setEditingPool] = useState<HostStoragePool | null>(null);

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

  const pendingCount = pools.filter((p) => p.needs_review).length;

  return (
    <div className="space-y-4">
      <div className="flex items-center justify-between gap-3">
        <div>
          <p className="text-xs font-medium text-gray-800 dark:text-gray-200">
            {pendingCount > 0
              ? t("wizardPoolsReviewHint", { count: pendingCount })
              : t("wizardPoolsReadyHint")}
          </p>
        </div>
        <button
          type="button"
          onClick={() => void handleSync()}
          disabled={syncing}
          className="inline-flex items-center space-x-1.5 px-3 py-1.5 rounded-lg bg-indigo-50 dark:bg-indigo-950/40 text-indigo-700 dark:text-indigo-300 border border-indigo-200 dark:border-indigo-800 text-xs font-medium hover:bg-indigo-100 dark:hover:bg-indigo-900/40 disabled:opacity-60 transition-colors shrink-0"
        >
          <RefreshCw className={`w-3.5 h-3.5 ${syncing ? "animate-spin" : ""}`} />
          <span>{t("storage.pools.sync")}</span>
        </button>
      </div>

      {host.driver === "lxd" && (
        <div className="flex items-start space-x-2.5 p-3 rounded-xl bg-amber-50 dark:bg-amber-950/30 border border-amber-200 dark:border-amber-800 text-xs text-amber-800 dark:text-amber-300">
          <AlertTriangle className="w-4 h-4 shrink-0 mt-0.5" />
          <span>{t("storage.pools.warning.lxdExperimental")}</span>
        </div>
      )}

      {loading ? (
        <div className="flex flex-col items-center justify-center py-10 text-gray-400 space-y-2">
          <Loader2 className="w-6 h-6 animate-spin text-indigo-500" />
          <span className="text-xs">{t("storage.pools.loading")}</span>
        </div>
      ) : pools.length === 0 ? (
        <div className="p-5 rounded-2xl border border-amber-200 dark:border-amber-800 bg-amber-50/70 dark:bg-amber-950/20 space-y-2.5 text-xs text-amber-900 dark:text-amber-200">
          <div className="flex items-center space-x-2 font-semibold">
            <HardDrive className="w-4 h-4" />
            <span>{t("wizardNoPoolsTitle")}</span>
          </div>
          <p>{t("wizardNoPoolsDesc")}</p>
          <code className="block px-3 py-2 rounded-lg bg-amber-100/80 dark:bg-amber-900/40 font-mono text-[11px]">
            incus storage create default zfs
          </code>
        </div>
      ) : (
        <div className={pools.length > 1 ? "grid grid-cols-1 lg:grid-cols-2 gap-3" : "space-y-3"}>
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

      <div className="flex items-center justify-between pt-4 border-t border-gray-100 dark:border-gray-800">
        <button
          type="button"
          onClick={onBack}
          className="inline-flex items-center space-x-1.5 px-4 py-2.5 rounded-xl text-xs font-medium text-gray-600 dark:text-gray-400 hover:bg-gray-100 dark:hover:bg-gray-800 transition"
        >
          <ArrowLeft className="w-4 h-4" />
          <span>{t("wizardBackToIpPools")}</span>
        </button>
        <button
          type="button"
          onClick={onFinish}
          className="inline-flex items-center space-x-2 px-5 py-2.5 rounded-xl bg-indigo-600 hover:bg-indigo-500 text-white text-xs font-semibold shadow-md shadow-indigo-500/20 transition"
        >
          <CheckCircle2 className="w-4 h-4" />
          <span>{t("wizardFinish")}</span>
        </button>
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
