"use client";

import React, { useState } from "react";
import Link from "next/link";
import {
  Server,
  Globe,
  Plus,
  Edit2,
  HardDrive,
  Trash2,
  Layers,
  Network,
  ShieldAlert,
  RefreshCw,
  AlertTriangle,
  CheckCircle2,
  AlertCircle,
  Loader2,
  Activity,
  Fingerprint,
  Clock,
  Search,
  X,
} from "lucide-react";
import { HostNode } from "@/lib/api";
import { PaginationBar } from "@/components/ui/PaginationBar";
import { useI18n } from "@/lib/i18n/I18nContext";
import { formatPlanRam } from "@/components/plans/VpsPlanCard";
import { RowActions } from "@/components/ui/rowActions/RowActions";
import { type RowAction } from "@/components/ui/rowActions/types";
import { StickyActionsTh, StickyActionsTd } from "@/components/ui/rowActions/StickyActionsCell";

export interface NodesTableProps {
  hosts: HostNode[];
  loading?: boolean;
  onVerifyHost: (hostId: number) => Promise<void>;
  verifyingHostId: number | null;
  onSyncHostResources: (hostId: number) => Promise<void>;
  syncingHostId: number | null;
  onRetrustHost: (hostId: number, token: string) => Promise<void>;
  retrustLoadingId: number | null;
  onEditNode: (host: HostNode) => void;
  onManageStoragePools?: (host: HostNode) => void;
  onDeleteNode: (hostId: number, hostName: string) => void;
  onAddNode: () => void;
  hasActiveFilters?: boolean;
  onClearFilters?: () => void;
  pagination?: {
    currentPage: number;
    lastPage: number;
    perPage: number;
    total: number;
    onPageChange: (page: number) => void;
    onPerPageChange?: (perPage: number) => void;
  };
}

export function NodesTable({
  hosts,
  loading = false,
  onVerifyHost,
  verifyingHostId,
  onSyncHostResources,
  syncingHostId,
  onRetrustHost,
  retrustLoadingId,
  onEditNode,
  onManageStoragePools,
  onDeleteNode,
  onAddNode,
  hasActiveFilters = false,
  onClearFilters,
  pagination,
}: NodesTableProps) {
  const { t } = useI18n();
  const [retrustTokens, setRetrustTokens] = useState<Record<number, string>>({});

  const handleRetrustSubmit = async (hostId: number) => {
    const token = retrustTokens[hostId]?.trim();
    if (!token) return;

    try {
      await onRetrustHost(hostId, token);
      setRetrustTokens((prev) => {
        const next = { ...prev };
        delete next[hostId];
        return next;
      });
    } catch {
      // Preserve entered token so the administrator can correct it if re-trust fails.
    }
  };

  const renderConnectionBadge = (status?: string) => {
    switch (status) {
      case "ok":
        return (
          <span className="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-medium bg-emerald-500/10 text-emerald-600 dark:text-emerald-400 border border-emerald-500/20">
            <CheckCircle2 className="w-3 h-3 mr-1" />
            Verified &amp; Trusted
          </span>
        );
      case "unreachable":
        return (
          <span className="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-medium bg-slate-500/10 text-slate-600 dark:text-slate-400 border border-slate-500/20">
            <AlertCircle className="w-3 h-3 mr-1" />
            Unreachable
          </span>
        );
      case "fingerprint_mismatch":
        return (
          <span className="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-medium bg-amber-500/15 text-amber-700 dark:text-amber-300 border border-amber-500/30">
            <ShieldAlert className="w-3 h-3 mr-1 text-amber-600 dark:text-amber-400" />
            Fingerprint Mismatch
          </span>
        );
      case "not_trusted":
        return (
          <span className="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-medium bg-orange-500/10 text-orange-700 dark:text-orange-400 border border-orange-500/20">
            <AlertTriangle className="w-3 h-3 mr-1" />
            Untrusted
          </span>
        );
      case "error":
        return (
          <span className="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-medium bg-red-500/10 text-red-600 dark:text-red-400 border border-red-500/20">
            <AlertCircle className="w-3 h-3 mr-1" />
            Error
          </span>
        );
      default:
        return null;
    }
  };

  const renderCapacitySourceBadge = (source?: string) => {
    const resolved = source || "unknown";
    if (resolved === "discovered") {
      return (
        <span className="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-semibold bg-emerald-500/10 text-emerald-600 dark:text-emerald-400 border border-emerald-500/20">
          <CheckCircle2 className="w-2.5 h-2.5 mr-1" />
          {t("capacitySourceDetected") || "Detected"}
        </span>
      );
    }
    if (resolved === "manual") {
      return (
        <span className="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-semibold bg-indigo-500/10 text-indigo-600 dark:text-indigo-400 border border-indigo-500/20">
          {t("capacitySourceManual") || "Manual"}
        </span>
      );
    }
    return (
      <span className="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-semibold bg-amber-500/10 text-amber-600 dark:text-amber-400 border border-amber-500/20">
        <AlertTriangle className="w-2.5 h-2.5 mr-1" />
        {t("capacitySourceUnknown") || "Unknown — sync needed"}
      </span>
    );
  };

  return (
    <div className="bg-white dark:bg-gray-900/60 border border-gray-200 dark:border-gray-800 rounded-2xl overflow-hidden backdrop-blur-sm shadow-sm dark:shadow-none transition-colors">
      {loading && hosts.length === 0 ? (
        <div className="flex flex-col items-center justify-center py-14 text-gray-400 space-y-2.5">
          <Loader2 className="w-7 h-7 animate-spin text-indigo-500" />
          <span className="text-xs text-gray-500 dark:text-gray-400">
            Loading compute nodes...
          </span>
        </div>
      ) : hosts.length === 0 ? (
        hasActiveFilters ? (
          <div className="p-12 text-center">
            <div className="w-12 h-12 rounded-2xl bg-indigo-500/10 text-indigo-600 dark:text-indigo-400 flex items-center justify-center mx-auto mb-4">
              <Search className="w-6 h-6" />
            </div>
            <h3 className="text-base font-semibold text-gray-900 dark:text-white mb-1">
              No compute nodes match your filters
            </h3>
            <p className="text-xs text-gray-500 dark:text-gray-400 mb-5 max-w-sm mx-auto">
              Try adjusting or clearing your search query, status, or driver filters.
            </p>
            {onClearFilters && (
              <button
                type="button"
                onClick={onClearFilters}
                className="inline-flex items-center space-x-2 px-4 py-2 rounded-xl bg-gray-100 hover:bg-gray-200 dark:bg-gray-800 dark:hover:bg-gray-700 text-gray-700 dark:text-gray-200 text-xs font-semibold transition"
              >
                <X className="w-4 h-4" />
                <span>Clear Filters</span>
              </button>
            )}
          </div>
        ) : (
          <div className="p-12 text-center">
            <div className="w-12 h-12 rounded-2xl bg-indigo-500/10 text-indigo-600 dark:text-indigo-400 flex items-center justify-center mx-auto mb-4">
              <Server className="w-6 h-6" />
            </div>
            <h3 className="text-base font-semibold text-gray-900 dark:text-white mb-1">
              No compute nodes configured
            </h3>
            <p className="text-xs text-gray-500 dark:text-gray-400 mb-5 max-w-sm mx-auto">
              Add your first Incus compute node via trust token or public certificate to begin deploying workloads.
            </p>
            <button
              type="button"
              onClick={onAddNode}
              className="inline-flex items-center space-x-2 px-4 py-2 rounded-xl bg-indigo-600 hover:bg-indigo-500 text-white text-xs font-semibold shadow-md shadow-indigo-500/20 transition"
            >
              <Plus className="w-4 h-4" />
              <span>{t("createNode")}</span>
            </button>
          </div>
        )
      ) : (
        <div className="overflow-x-auto relative">
          <table className="w-full text-left text-sm text-gray-600 dark:text-gray-300">
            <thead className="bg-gray-50 dark:bg-gray-950/60 text-xs uppercase text-gray-500 dark:text-gray-400 border-b border-gray-200 dark:border-gray-800 font-semibold tracking-wider">
              <tr>
                <th scope="col" className="px-4 sm:px-5 lg:px-6 py-3.5">
                  {t("colNode")}
                </th>
                <th scope="col" className="px-4 sm:px-5 lg:px-6 py-3.5">
                  {t("colStatus")} &amp; Trust
                </th>
                <th scope="col" className="px-4 sm:px-5 lg:px-6 py-3.5">
                  {t("nodeCapacity")}
                </th>
                <th scope="col" className="px-4 sm:px-5 lg:px-6 py-3.5">
                  {t("colWorkloadsCount")}
                </th>
                <StickyActionsTh>{t("colActions")}</StickyActionsTh>
              </tr>
            </thead>
            <tbody className="divide-y divide-gray-200 dark:divide-gray-800/60">
              {hosts.map((host) => {
                const isVerifying = verifyingHostId === host.id;
                const isSyncing = syncingHostId === host.id;
                const isRetrusting = retrustLoadingId === host.id;
                const capacitySource = host.capacity_source || host.capacity?.source;
                const committedCpu = host.capacity?.cpu?.committed ?? 0;
                const committedRamMb = host.capacity?.ram?.committed ?? 0;
                const committedDisk = host.capacity?.disk?.committed ?? 0;
                const usableCpu = host.capacity?.cpu?.usable ?? host.total_cpu_cores;
                const reservedCpu = host.capacity?.cpu?.reserved ?? 0;
                const usableRamMb = host.capacity?.ram?.usable ?? host.total_ram_mb;
                const reservedRamMb = host.capacity?.ram?.reserved ?? 0;
                const pendingPoolsCount = host.pending_storage_pools_count ?? 0;
                const cpuTooltip =
                  reservedCpu > 0
                    ? `${t("nodeTotalVcpusHint")} (${t("nodeReserveTooltip", {
                        total: host.total_cpu_cores,
                        reserved: reservedCpu,
                      })})`
                    : t("nodeTotalVcpusHint");
                const ramTooltip =
                  reservedRamMb > 0
                    ? t("nodeReserveTooltip", {
                        total: formatPlanRam(host.total_ram_mb),
                        reserved: formatPlanRam(reservedRamMb),
                      })
                    : undefined;

                const actions: RowAction[] = [
                  {
                    id: "edit",
                    icon: Edit2,
                    label: t("editNode"),
                    severity: "safe",
                    tone: "neutral",
                    onSelect: () => onEditNode(host),
                  },
                  ...(onManageStoragePools
                    ? [
                        {
                          id: "storage-pools",
                          icon: HardDrive,
                          label:
                            pendingPoolsCount > 0
                              ? `${t("storage.pools.manage")} (${t("storage.pools.pendingChip", { count: pendingPoolsCount })})`
                              : t("storage.pools.manage"),
                          severity: "safe" as const,
                          tone: "neutral" as const,
                          badge: pendingPoolsCount > 0 ? pendingPoolsCount : undefined,
                          badgeTone: "amber" as const,
                          onSelect: () => onManageStoragePools(host),
                        },
                      ]
                    : []),
                  {
                    id: "verify",
                    icon: Activity,
                    label: t("verifyConnection"),
                    severity: "safe",
                    tone: "accent",
                    disabled: isVerifying,
                    loading: isVerifying,
                    onSelect: () => {
                      void onVerifyHost(host.id);
                    },
                  },
                  {
                    id: "sync",
                    icon: RefreshCw,
                    label: t("syncFromHypervisor"),
                    severity: "caution",
                    tone: "accent",
                    disabled: isSyncing,
                    loading: isSyncing,
                    onSelect: () => {
                      void onSyncHostResources(host.id);
                    },
                  },
                  {
                    id: "delete",
                    icon: Trash2,
                    label: t("deleteNode"),
                    severity: "critical",
                    tone: "neutral",
                    onSelect: () => onDeleteNode(host.id, host.name),
                  },
                ];

                return (
                  <React.Fragment key={host.id}>
                    <tr className="hover:bg-gray-50 dark:hover:bg-gray-800/40 transition group">
                      {/* Node Name, Driver, Region, Endpoint URL & Fingerprint */}
                      <td className="px-4 sm:px-5 lg:px-6 py-3.5 align-top">
                        <div className="flex items-center space-x-2 flex-wrap gap-y-1">
                          <span className="font-mono text-sm font-bold text-gray-900 dark:text-white">
                            {host.name}
                          </span>
                          <span className="font-mono text-[10px] uppercase font-bold text-indigo-600 dark:text-indigo-400 px-1.5 py-0.5 rounded bg-indigo-50 dark:bg-indigo-950/40 border border-indigo-200/50 dark:border-indigo-800/50">
                            {host.driver}
                          </span>
                        </div>

                        {host.region && (
                          <div className="flex items-center space-x-1.5 text-xs text-gray-500 dark:text-gray-400 mt-1">
                            <Globe className="w-3.5 h-3.5 text-gray-400 shrink-0" />
                            <span>{host.region}</span>
                          </div>
                        )}

                        {host.endpoint_url && (
                          <div className="mt-1.5 font-mono text-[11px] text-gray-600 dark:text-gray-400 truncate max-w-xs">
                            {host.endpoint_url}
                          </div>
                        )}

                        {host.server_fingerprint && (
                          <div
                            title={host.server_fingerprint}
                            className="mt-1 flex items-center space-x-1 text-[10px] text-gray-400 font-mono truncate max-w-xs"
                          >
                            <Fingerprint className="w-3 h-3 shrink-0 text-indigo-400" />
                            <span className="truncate">{host.server_fingerprint}</span>
                          </div>
                        )}
                      </td>

                      {/* Status & Trust */}
                      <td className="px-4 sm:px-5 lg:px-6 py-3.5 align-top whitespace-nowrap">
                        <div className="flex flex-col items-start space-y-1.5">
                          <div className="flex items-center flex-wrap gap-1.5">
                            <span
                              className={`inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-medium ${
                                host.is_active
                                  ? "bg-emerald-500/10 text-emerald-600 dark:text-emerald-400 border border-emerald-500/20"
                                  : "bg-gray-500/10 text-gray-600 dark:text-gray-400 border border-gray-500/20"
                              }`}
                            >
                              <span
                                className={`w-1.5 h-1.5 rounded-full mr-1.5 ${
                                  host.is_active ? "bg-emerald-500" : "bg-gray-400"
                                }`}
                              />
                              {host.is_active ? t("nodeActive") : t("nodeInactive")}
                            </span>
                            {renderConnectionBadge(host.status)}
                            {(host.unresolved_drifts_count ?? 0) > 0 && (
                              <Link
                                href={`/admin/drift?host_id=${host.id}`}
                                className="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-bold bg-red-500/10 text-red-600 dark:text-red-400 border border-red-500/20 hover:bg-red-500/20 transition"
                              >
                                {t(
                                  (host.unresolved_drifts_count ?? 0) === 1
                                    ? "drift.badge.driftCount"
                                    : "drift.badge.driftsCount"
                                ).replace("{count}", String(host.unresolved_drifts_count ?? 0))}
                              </Link>
                            )}
                          </div>

                          {host.last_checked_at && (
                            <div className="flex items-center space-x-1 text-[10px] text-gray-400">
                              <Clock className="w-3 h-3 shrink-0" />
                              <span>{new Date(host.last_checked_at).toLocaleString()}</span>
                            </div>
                          )}

                          {host.metrics_health &&
                          (host.metrics_health.consecutive_failures > 0 ||
                            host.metrics_health.last_error) ? (
                            <span
                              title={
                                [
                                  host.metrics_health.last_error,
                                  host.metrics_health.last_success_at
                                    ? `Last OK: ${new Date(
                                        host.metrics_health.last_success_at
                                      ).toLocaleString()}`
                                    : null,
                                ]
                                  .filter(Boolean)
                                  .join(" — ") || undefined
                              }
                              className="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-medium bg-amber-500/10 text-amber-700 dark:text-amber-400 border border-amber-500/20"
                            >
                              <AlertTriangle className="w-3 h-3 mr-1 shrink-0" />
                              <span>
                                {t("hostMetricsError", {
                                  count: host.metrics_health.consecutive_failures,
                                })}
                              </span>
                            </span>
                          ) : host.metrics_health?.last_success_at ? (
                            <span
                              title={new Date(
                                host.metrics_health.last_success_at
                              ).toLocaleString()}
                              className="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-medium bg-emerald-500/10 text-emerald-600 dark:text-emerald-400 border border-emerald-500/20"
                            >
                              <Activity className="w-3 h-3 mr-1 shrink-0" />
                              <span>
                                {t("hostMetricsOk", {
                                  ms: host.metrics_health.last_duration_ms ?? 0,
                                })}
                              </span>
                            </span>
                          ) : null}
                        </div>
                      </td>

                      {/* Capacity */}
                      <td className="px-4 sm:px-5 lg:px-6 py-3.5 align-top whitespace-nowrap">
                        <div className="mb-1.5">{renderCapacitySourceBadge(capacitySource)}</div>
                        <div className="grid grid-cols-3 gap-x-3 gap-y-1 text-xs">
                          <div>
                            <span
                              className="text-[10px] text-gray-400 block cursor-help"
                              title={`${t("nodeTotalVcpus")}: ${cpuTooltip}`}
                            >
                              {t("nodeTotalVcpus")}
                            </span>
                            <span
                              className="font-mono font-semibold text-gray-900 dark:text-white cursor-help"
                              title={cpuTooltip}
                            >
                              {committedCpu} / {usableCpu}
                            </span>
                            {(host.cpu_overcommit ?? 1) > 1 && (
                              <span className="ml-1 text-[10px] text-indigo-500 font-mono">
                                ({host.cpu_overcommit}x)
                              </span>
                            )}
                          </div>
                          <div>
                            <span className="text-[10px] text-gray-400 block">RAM</span>
                            <span
                              className={`font-mono font-semibold text-gray-900 dark:text-white${ramTooltip ? " cursor-help" : ""}`}
                              title={ramTooltip}
                            >
                              {formatPlanRam(committedRamMb)} / {formatPlanRam(usableRamMb)}
                            </span>
                            {(host.ram_overcommit ?? 1) > 1 && (
                              <span className="ml-1 text-[10px] text-indigo-500 font-mono">
                                ({host.ram_overcommit}x)
                              </span>
                            )}
                          </div>
                          <div>
                            <span className="text-[10px] text-gray-400 block">Storage</span>
                            <span className="font-mono font-semibold text-gray-900 dark:text-white">
                              {committedDisk} / {host.capacity?.disk?.total ?? 0} GiB
                            </span>
                          </div>
                        </div>
                      </td>

                      {/* Workloads */}
                      <td className="px-4 sm:px-5 lg:px-6 py-3.5 align-top whitespace-nowrap">
                        <div className="flex flex-col space-y-1.5 text-xs text-gray-600 dark:text-gray-300">
                          <span className="inline-flex items-center space-x-1.5">
                            <Layers className="w-3.5 h-3.5 text-blue-500 shrink-0" />
                            <span className="font-mono font-semibold text-gray-900 dark:text-white">
                              {host.virtual_machines_count ?? 0}
                            </span>
                            <span className="text-gray-500 dark:text-gray-400">
                              {t("colInstance")}
                            </span>
                          </span>
                          <span className="inline-flex items-center space-x-1.5">
                            <Network className="w-3.5 h-3.5 text-teal-500 shrink-0" />
                            <span className="font-mono font-semibold text-gray-900 dark:text-white">
                              {host.ip_pools_count ?? 0}
                            </span>
                            <span className="text-gray-500 dark:text-gray-400">
                              {t("ipPools")}
                            </span>
                          </span>
                        </div>
                      </td>

                      {/* Sticky Right Actions */}
                      <StickyActionsTd className="align-top">
                        <RowActions actions={actions} />
                      </StickyActionsTd>
                    </tr>

                    {host.needs_retrust && (
                      <tr className="bg-amber-500/5 dark:bg-amber-500/10">
                        <td colSpan={5} className="px-4 sm:px-5 lg:px-6 py-3">
                          <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                            <div className="flex items-center space-x-2 text-xs text-amber-800 dark:text-amber-300">
                              <ShieldAlert className="w-4 h-4 text-amber-600 dark:text-amber-400 shrink-0" />
                              <span className="font-medium">
                                {t("needsRetrustWarning") ||
                                  "Needs re-trust after panel certificate rotation"}
                              </span>
                            </div>
                            <div className="flex items-center space-x-2 sm:min-w-[320px]">
                              <input
                                type="password"
                                placeholder="Paste Incus trust token..."
                                value={retrustTokens[host.id] ?? ""}
                                onChange={(e) =>
                                  setRetrustTokens((prev) => ({
                                    ...prev,
                                    [host.id]: e.target.value,
                                  }))
                                }
                                className="flex-1 px-2.5 py-1.5 text-xs rounded-lg bg-white dark:bg-gray-900 border border-amber-300 dark:border-amber-700 font-mono text-gray-900 dark:text-gray-100 placeholder-gray-400 focus:outline-none focus:ring-1 focus:ring-amber-500"
                              />
                              <button
                                type="button"
                                onClick={() => handleRetrustSubmit(host.id)}
                                disabled={isRetrusting || !retrustTokens[host.id]?.trim()}
                                className="px-3 py-1.5 text-xs font-semibold rounded-lg bg-amber-600 hover:bg-amber-700 text-white disabled:opacity-50 transition flex items-center space-x-1.5 shrink-0"
                              >
                                {isRetrusting ? (
                                  <Loader2 className="w-3.5 h-3.5 animate-spin" />
                                ) : (
                                  <span>Re-trust</span>
                                )}
                              </button>
                            </div>
                          </div>
                        </td>
                      </tr>
                    )}
                  </React.Fragment>
                );
              })}
            </tbody>
          </table>
        </div>
      )}

      {pagination && (
        <PaginationBar
          currentPage={pagination.currentPage}
          lastPage={pagination.lastPage}
          perPage={pagination.perPage}
          total={pagination.total}
          onPageChange={pagination.onPageChange}
          onPerPageChange={pagination.onPerPageChange}
        />
      )}
    </div>
  );
}
