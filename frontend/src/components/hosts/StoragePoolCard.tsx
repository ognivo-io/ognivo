"use client";

import React, { useState } from "react";
import { AlertTriangle, Check, Copy, Edit3, Star } from "lucide-react";
import { useI18n } from "@/lib/i18n/I18nContext";
import type { HostStoragePool, StoragePoolUsage } from "@/lib/api/storagePools";
import { RowActions } from "@/components/ui/rowActions/RowActions";
import { type RowAction } from "@/components/ui/rowActions/types";

export interface StoragePoolCardProps {
  pool: HostStoragePool;
  busy?: boolean;
  onEdit: (pool: HostStoragePool) => void;
  onSetDefault: (pool: HostStoragePool) => void;
  onQuickReview: (
    pool: HostStoragePool,
    patch: { is_active: boolean; usage?: StoragePoolUsage }
  ) => void;
}

/**
 * Reusable ZFS refquota advisory box with a one-click copyable Incus command.
 */
export function ZfsRefquotaTip({ poolName }: { poolName: string }) {
  const { t } = useI18n();
  const [copied, setCopied] = useState(false);
  const command = `incus storage set ${poolName} volume.zfs.use_refquota=true`;

  const handleCopy = () => {
    if (typeof navigator === "undefined" || !navigator.clipboard) return;
    void navigator.clipboard.writeText(command).then(() => {
      setCopied(true);
      window.setTimeout(() => setCopied(false), 1800);
    });
  };

  return (
    <div className="flex items-start space-x-2 p-2.5 rounded-lg bg-sky-50 dark:bg-sky-950/30 border border-sky-200 dark:border-sky-800 text-[11px] text-sky-800 dark:text-sky-300">
      <AlertTriangle className="w-3.5 h-3.5 shrink-0 mt-0.5" />
      <div className="flex-1 min-w-0 space-y-1.5">
        <p>{t("storage.pools.warning.zfsRefquota")}</p>
        <div className="flex items-center justify-between gap-2 px-2 py-1 rounded bg-sky-100/80 dark:bg-sky-900/40 font-mono text-[10px]">
          <code className="truncate">{command}</code>
          <button
            type="button"
            onClick={handleCopy}
            className="inline-flex items-center space-x-1 shrink-0 text-sky-700 dark:text-sky-200 hover:underline"
          >
            {copied ? <Check className="w-3 h-3" /> : <Copy className="w-3 h-3" />}
            <span>{copied ? t("storage.pools.copied") : t("storage.pools.copyCommand")}</span>
          </button>
        </div>
      </div>
    </div>
  );
}

/**
 * Shared storage pool summary card used in both HostStoragePoolsDrawer and the Node Onboarding Wizard.
 */
export function StoragePoolCard({
  pool,
  busy = false,
  onEdit,
  onSetDefault,
  onQuickReview,
}: StoragePoolCardProps) {
  const { t } = useI18n();

  const totalGb = Math.max(0, pool.manual_total_gb ?? pool.total_gb);
  const usedPercent =
    totalGb > 0 ? Math.min(100, Math.round((pool.used_gb / totalGb) * 100)) : 0;
  const barTone = pool.cutoff_tripped
    ? "bg-red-500"
    : usedPercent >= Math.max(0, pool.max_physical_usage_percent - 10)
      ? "bg-amber-500"
      : "bg-indigo-500";
  const unsupported = pool.supported_volume_types.length === 0;

  const actions: RowAction[] = [
    {
      id: `edit-${pool.id}`,
      label: t("storage.pools.action.edit"),
      icon: Edit3,
      severity: "safe",
      disabled: busy,
      onSelect: () => onEdit(pool),
    },
  ];

  if (!pool.is_default && pool.is_active && pool.status === "created" && pool.allow_instances) {
    actions.push({
      id: `default-${pool.id}`,
      label: t("storage.pools.action.setDefault"),
      icon: Star,
      severity: "caution",
      disabled: busy,
      onSelect: () => onSetDefault(pool),
    });
  }

  return (
    <div
      data-testid={`storage-pool-row-${pool.name}`}
      className={`p-4 rounded-xl border space-y-3 ${
        pool.needs_review
          ? "border-amber-300 dark:border-amber-700/80 bg-amber-50/40 dark:bg-amber-950/15"
          : "border-gray-200 dark:border-gray-800 bg-gray-50/50 dark:bg-gray-800/30"
      }`}
    >
      <div className="flex items-start justify-between gap-4">
        <div className="min-w-0 space-y-1.5 flex-1">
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
              {pool.is_active ? t("storage.pools.activeBadge") : t("storage.pools.inactiveBadge")}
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

          <div className="space-y-1.5">
            <div className="relative h-1.5 w-full rounded-full bg-gray-200 dark:bg-gray-700/80 overflow-hidden">
              <div
                className={`h-full rounded-full transition-all ${barTone}`}
                style={{ width: `${usedPercent}%` }}
              />
              <div
                className="absolute top-0 bottom-0 w-0.5 bg-gray-500/60 dark:bg-gray-300/60"
                style={{ left: `${Math.min(99, Math.max(1, pool.max_physical_usage_percent))}%` }}
                title={`${t("storage.pools.edit.cutoffLabel")}: ${pool.max_physical_usage_percent}%`}
              />
            </div>
            <div className="flex flex-wrap gap-x-4 gap-y-1 text-xs text-gray-600 dark:text-gray-400">
              <span>{t(`storage.pools.usage.${pool.usage}` as Parameters<typeof t>[0])}</span>
              <span>
                {t("storage.pools.metric.used")}:{" "}
                <strong className="font-mono text-gray-800 dark:text-gray-200">
                  {pool.used_gb} / {totalGb} GiB
                </strong>
              </span>
              <span>
                {t("storage.pools.col.committed")}:{" "}
                <strong className="font-mono text-gray-800 dark:text-gray-200">
                  {pool.committed_gb} GiB
                </strong>
              </span>
              <span>
                {t("storage.pools.metric.free")}:{" "}
                <strong className="font-mono text-gray-800 dark:text-gray-200">
                  {pool.free_gb} GiB
                </strong>
              </span>
              <span>{pool.disk_overcommit}x</span>
              <span>
                {t("storage.pools.metric.cutoff", { percent: pool.max_physical_usage_percent })}
              </span>
            </div>
          </div>
        </div>

        <div className="shrink-0">
          <RowActions actions={actions} />
        </div>
      </div>

      {pool.needs_review && (
        <div className="p-3 rounded-lg bg-amber-100/70 dark:bg-amber-900/25 border border-amber-300/80 dark:border-amber-700/60 space-y-2">
          <p className="text-xs font-medium text-amber-900 dark:text-amber-200">
            {t("storage.pools.reviewPrompt")}
          </p>
          <div className="flex flex-wrap gap-2">
            {pool.supports_root && (
              <>
                <button
                  type="button"
                  disabled={busy}
                  onClick={() =>
                    onQuickReview(pool, { is_active: true, usage: "instances_and_volumes" })
                  }
                  className="px-2.5 py-1.5 rounded-lg bg-indigo-600 hover:bg-indigo-500 text-white text-[11px] font-semibold disabled:opacity-50 transition"
                >
                  {t("storage.pools.review.enableBoth")}
                </button>
                <button
                  type="button"
                  disabled={busy}
                  onClick={() => onQuickReview(pool, { is_active: true, usage: "instances" })}
                  className="px-2.5 py-1.5 rounded-lg bg-white dark:bg-gray-900 border border-gray-300 dark:border-gray-700 hover:bg-gray-50 dark:hover:bg-gray-800 text-gray-800 dark:text-gray-200 text-[11px] font-semibold disabled:opacity-50 transition"
                >
                  {t("storage.pools.review.enableInstances")}
                </button>
              </>
            )}
            {!unsupported && (
              <button
                type="button"
                disabled={busy}
                onClick={() => onQuickReview(pool, { is_active: true, usage: "volumes" })}
                className="px-2.5 py-1.5 rounded-lg bg-white dark:bg-gray-900 border border-gray-300 dark:border-gray-700 hover:bg-gray-50 dark:hover:bg-gray-800 text-gray-800 dark:text-gray-200 text-[11px] font-semibold disabled:opacity-50 transition"
              >
                {t("storage.pools.review.enableVolumes")}
              </button>
            )}
            <button
              type="button"
              disabled={busy}
              onClick={() => onQuickReview(pool, { is_active: false })}
              className="px-2.5 py-1.5 rounded-lg border border-amber-400/70 dark:border-amber-700 text-amber-900 dark:text-amber-200 hover:bg-amber-200/60 dark:hover:bg-amber-900/40 text-[11px] font-medium disabled:opacity-50 transition"
            >
              {t("storage.pools.action.dismiss")}
            </button>
          </div>
        </div>
      )}

      {pool.zfs_refquota_advisory && <ZfsRefquotaTip poolName={pool.name} />}

      {pool.driver === "dir" && (
        <div className="flex items-start space-x-2 p-2.5 rounded-lg bg-amber-50 dark:bg-amber-950/30 border border-amber-200 dark:border-amber-800 text-[11px] text-amber-800 dark:text-amber-300">
          <AlertTriangle className="w-3.5 h-3.5 shrink-0 mt-0.5" />
          <span>{t("storage.pools.warning.dirNonCowSnapshots")}</span>
        </div>
      )}

      {unsupported && (
        <div className="flex items-start space-x-2 p-2.5 rounded-lg bg-amber-50 dark:bg-amber-950/30 border border-amber-200 dark:border-amber-800 text-[11px] text-amber-800 dark:text-amber-300">
          <AlertTriangle className="w-3.5 h-3.5 shrink-0 mt-0.5" />
          <span>{t("storage.pools.warning.unsupportedDriver")}</span>
        </div>
      )}
    </div>
  );
}
