"use client";

import React, { useCallback, useEffect, useMemo, useState } from "react";
import {
  AlertCircle,
  AlertTriangle,
  ArrowLeftRight,
  CheckCircle2,
  ChevronUp,
  Eye,
  History,
  Loader2,
  RefreshCw,
  Search,
  Wrench,
  X,
  XCircle,
} from "lucide-react";
import {
  type AdminVpsPlan,
  type AdminVpsPlanChange,
  type ResolveAdminPlanChangeAction,
  type VpsPlanUsageResponse,
  type VpsPlanVersion,
  vpsPlansApi,
} from "@/lib/api";
import { extractPaginationMeta } from "@/lib/api/client";
import { PaginationBar } from "@/components/ui/PaginationBar";
import { SearchableUserSelect } from "@/components/ui/SearchableUserSelect";
import { RowActions } from "@/components/ui/rowActions/RowActions";
import { StickyActionsTd, StickyActionsTh } from "@/components/ui/rowActions/StickyActionsCell";
import { type RowAction } from "@/components/ui/rowActions/types";
import { useI18n } from "@/lib/i18n/I18nContext";
import { useToast } from "@/lib/toast/ToastContext";
import { useModalEscape } from "@/lib/hooks/useModalEscape";
import {
  extractPlanChangeApiErrorMessage,
  getPlanChangeStatusBadgeStyle,
  isPlanChangePollingActive,
  translatePlanChangeErrorCode,
  translatePlanChangeStage,
  translatePlanChangeStatus,
} from "@/components/vms/ChangePlanModal";
import {
  formatNetworkLimit,
  formatPlanRam,
  getPlanStatusBadgeStyle,
  getPlanStatusTranslationKey,
} from "./VpsPlanCard";

const ADMIN_PLAN_CHANGE_STATUS_OPTIONS = [
  "all",
  "reconciliation_required",
  "pending",
  "awaiting_authorization",
  "applying",
  "completed",
  "failed",
  "cancelled",
] as const;

const ADMIN_PLAN_CHANGE_DIRECTION_OPTIONS = [
  "all",
  "incoming",
  "outgoing",
  "internal",
] as const;

const VERSION_STATUS_OPTIONS = [
  "all",
  "published",
  "draft",
  "superseded",
] as const;

export type PlanChangesModalTab = "versions" | "operations";

export type VersionDiffField =
  | "cpu_cores"
  | "ram_mb"
  | "disk_gb"
  | "instance_type"
  | "net_download_mbps"
  | "net_upload_mbps";

export type VersionDiffKind = "increase" | "decrease" | "changed" | "set" | "remove";

export interface PlanVersionDiffItem {
  field: VersionDiffField;
  from: number | string | null;
  to: number | string | null;
  kind: VersionDiffKind;
}

export type PlanChangeDirection = "incoming" | "outgoing" | "internal";

export function computePlanVersionDiffs(
  current: VpsPlanVersion,
  previous: VpsPlanVersion | null
): PlanVersionDiffItem[] {
  if (previous === null) {
    return [];
  }

  const diffs: PlanVersionDiffItem[] = [];

  const numericFields: Array<"cpu_cores" | "ram_mb" | "disk_gb"> = [
    "cpu_cores",
    "ram_mb",
    "disk_gb",
  ];
  for (const field of numericFields) {
    if (current[field] !== previous[field]) {
      diffs.push({
        field,
        from: previous[field],
        to: current[field],
        kind: current[field] > previous[field] ? "increase" : "decrease",
      });
    }
  }

  if (current.instance_type !== previous.instance_type) {
    diffs.push({
      field: "instance_type",
      from: previous.instance_type,
      to: current.instance_type,
      kind: "changed",
    });
  }

  const netFields: Array<"net_download_mbps" | "net_upload_mbps"> = [
    "net_download_mbps",
    "net_upload_mbps",
  ];
  for (const field of netFields) {
    const prevVal = previous[field];
    const currVal = current[field];
    if (currVal !== prevVal) {
      let kind: VersionDiffKind;
      if (prevVal === null && currVal !== null) {
        kind = "set";
      } else if (prevVal !== null && currVal === null) {
        kind = "remove";
      } else {
        kind = (currVal ?? 0) > (prevVal ?? 0) ? "increase" : "decrease";
      }
      diffs.push({
        field,
        from: prevVal,
        to: currVal,
        kind,
      });
    }
  }

  return diffs;
}

export function sortPlanVersionsNewestFirst(
  versions: VpsPlanVersion[]
): VpsPlanVersion[] {
  return [...versions].sort((a, b) => {
    const aDraft = a.status === "draft" || a.version === null;
    const bDraft = b.status === "draft" || b.version === null;
    if (aDraft !== bDraft) {
      return aDraft ? -1 : 1;
    }
    if (!aDraft && !bDraft && a.version !== b.version) {
      return (b.version ?? 0) - (a.version ?? 0);
    }
    return b.id - a.id;
  });
}

function buildPreviousVersionMap(
  versions: VpsPlanVersion[]
): Map<number, VpsPlanVersion | null> {
  const map = new Map<number, VpsPlanVersion | null>();
  const numberedAsc = versions
    .filter((v) => v.status !== "draft" && v.version !== null)
    .sort((a, b) => {
      const diff = (a.version ?? 0) - (b.version ?? 0);
      return diff !== 0 ? diff : a.id - b.id;
    });

  for (let i = 0; i < numberedAsc.length; i++) {
    map.set(numberedAsc[i].id, i === 0 ? null : numberedAsc[i - 1]);
  }

  const highestNumbered =
    numberedAsc.length > 0 ? numberedAsc[numberedAsc.length - 1] : null;
  for (const v of versions) {
    if (v.status === "draft" || v.version === null) {
      map.set(v.id, highestNumbered);
    }
  }

  return map;
}

function getDiffChipStyle(kind: VersionDiffKind): string {
  switch (kind) {
    case "increase":
    case "set":
      return "bg-emerald-500/10 text-emerald-700 dark:text-emerald-300 border border-emerald-500/20";
    case "decrease":
    case "remove":
      return "bg-amber-500/10 text-amber-700 dark:text-amber-300 border border-amber-500/20";
    case "changed":
      return "bg-indigo-500/10 text-indigo-700 dark:text-indigo-300 border border-indigo-500/20";
  }
}

export function parsePositiveIntFilter(value: string): number | null {
  const trimmed = value.trim();
  if (!trimmed) return null;
  if (!/^\d+$/.test(trimmed)) return null;
  const parsed = Number.parseInt(trimmed, 10);
  return Number.isSafeInteger(parsed) && parsed > 0 ? parsed : null;
}

export function resolvePlanChangeDirection(
  change: Pick<AdminVpsPlanChange, "from_version" | "to_version">,
  planId: number
): PlanChangeDirection {
  const fromMatch = change.from_version?.vps_plan_id === planId;
  const toMatch = change.to_version?.vps_plan_id === planId;
  if (fromMatch && toMatch) {
    return "internal";
  }
  if (fromMatch) {
    return "outgoing";
  }
  return "incoming";
}

function translateDirectionLabel(
  direction: PlanChangeDirection,
  t: (key: string) => string
): string {
  switch (direction) {
    case "incoming":
      return t("vpsPlanChangeDirectionIncoming");
    case "outgoing":
      return t("vpsPlanChangeDirectionOutgoing");
    case "internal":
      return t("vpsPlanChangeDirectionInternal");
  }
}

function getDirectionBadgeStyle(direction: PlanChangeDirection): string {
  switch (direction) {
    case "incoming":
      return "bg-emerald-500/10 text-emerald-600 dark:text-emerald-400 border border-emerald-500/20";
    case "outgoing":
      return "bg-amber-500/10 text-amber-600 dark:text-amber-400 border border-amber-500/20";
    case "internal":
      return "bg-indigo-500/10 text-indigo-600 dark:text-indigo-400 border border-indigo-500/20";
  }
}

function formatTimestamp(iso: string | null | undefined): string {
  if (!iso) return "—";
  return new Date(iso).toLocaleString();
}

export interface PlanChangesModalProps {
  plan: AdminVpsPlan;
  onClose: () => void;
  onOpenVersions?: (plan: AdminVpsPlan) => void;
  initialTab?: PlanChangesModalTab;
}

export function PlanChangesModal({
  plan,
  onClose,
  onOpenVersions,
  initialTab = "versions",
}: PlanChangesModalProps) {
  const { t } = useI18n();
  const { toast } = useToast();

  const [activeTab, setActiveTab] = useState<PlanChangesModalTab>(initialTab);

  // Plan versions & usage state
  const [versions, setVersions] = useState<VpsPlanVersion[]>([]);
  const [usage, setUsage] = useState<VpsPlanUsageResponse | null>(null);
  const [versionsLoading, setVersionsLoading] = useState(true);
  const [versionsError, setVersionsError] = useState<string | null>(null);
  const [versionSearch, setVersionSearch] = useState("");
  const [versionStatusFilter, setVersionStatusFilter] = useState<string>("all");

  // VM migration operations state
  const [changes, setChanges] = useState<AdminVpsPlanChange[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  const [statusFilter, setStatusFilter] = useState<string>("all");
  const [directionFilter, setDirectionFilter] = useState<string>("all");
  const [selectedUserId, setSelectedUserId] = useState<string>("");
  const [searchInput, setSearchInput] = useState<string>("");
  const [debouncedSearch, setDebouncedSearch] = useState<string>("");

  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(10);
  const [lastPage, setLastPage] = useState(1);
  const [total, setTotal] = useState(0);

  const [expandedPublicId, setExpandedPublicId] = useState<string | null>(null);

  const [resolveTarget, setResolveTarget] = useState<AdminVpsPlanChange | null>(null);
  const [resolveAction, setResolveAction] =
    useState<ResolveAdminPlanChangeAction>("complete");
  const [resolveNote, setResolveNote] = useState("");
  const [resolving, setResolving] = useState(false);
  const [resolveError, setResolveError] = useState<string | null>(null);

  useModalEscape(onClose, resolveTarget === null);
  useModalEscape(
    () => {
      if (!resolving) setResolveTarget(null);
    },
    resolveTarget !== null
  );

  useEffect(() => {
    const trimmed = searchInput.trim();
    if (trimmed === debouncedSearch) {
      return;
    }

    const timer = setTimeout(() => {
      setDebouncedSearch(trimmed);
      setPage(1);
    }, 300);
    return () => clearTimeout(timer);
  }, [searchInput, debouncedSearch]);

  const fetchVersions = useCallback(
    async (signal?: AbortSignal) => {
      try {
        setVersionsLoading(true);
        setVersionsError(null);

        const [versionList, usageData] = await Promise.all([
          vpsPlansApi.listVersions(plan.id, { signal }),
          vpsPlansApi.getPlanUsage(plan.id, { signal }),
        ]);
        if (signal?.aborted) return;

        setVersions(versionList);
        setUsage(usageData);
      } catch (err: unknown) {
        if (signal?.aborted) return;
        setVersionsError(
          extractPlanChangeApiErrorMessage(err, t, t("vpsPlanVersionLoadError"))
        );
      } finally {
        if (!signal?.aborted) {
          setVersionsLoading(false);
        }
      }
    },
    [plan.id, t]
  );

  const fetchPlanChanges = useCallback(
    async (signal?: AbortSignal) => {
      try {
        setLoading(true);
        setError(null);

        const res = await vpsPlansApi.listAdminPlanChanges(
          {
            plan_id: plan.id,
            status: statusFilter,
            direction: directionFilter,
            search: debouncedSearch || null,
            user_id: parsePositiveIntFilter(selectedUserId),
            page,
            per_page: perPage,
          },
          { signal }
        );
        if (signal?.aborted) return;

        setChanges(res.data);
        const meta = extractPaginationMeta(res, perPage);
        setLastPage(meta.lastPage);
        setTotal(meta.total);
      } catch (err: unknown) {
        if (signal?.aborted) return;
        setError(
          extractPlanChangeApiErrorMessage(err, t, t("vpsPlanChangeAdminLoadError"))
        );
      } finally {
        if (!signal?.aborted) {
          setLoading(false);
        }
      }
    },
    [plan.id, statusFilter, directionFilter, debouncedSearch, selectedUserId, page, perPage, t]
  );

  useEffect(() => {
    const controller = new AbortController();
    queueMicrotask(() => {
      if (!controller.signal.aborted) {
        void fetchVersions(controller.signal);
      }
    });
    return () => controller.abort();
  }, [fetchVersions]);

  useEffect(() => {
    const controller = new AbortController();
    queueMicrotask(() => {
      if (!controller.signal.aborted) {
        void fetchPlanChanges(controller.signal);
      }
    });
    return () => controller.abort();
  }, [fetchPlanChanges]);

  const openResolveModal = (change: AdminVpsPlanChange) => {
    setResolveTarget(change);
    setResolveAction("complete");
    setResolveNote("");
    setResolveError(null);
  };

  const handleSubmitResolve = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!resolveTarget || resolving) return;

    setResolving(true);
    setResolveError(null);
    try {
      await vpsPlansApi.resolveAdminPlanChange(resolveTarget.public_id, {
        action: resolveAction,
        note: resolveNote.trim() ? resolveNote.trim() : null,
      });
      toast.success(t("vpsPlanChangeResolveSuccess"));
      setResolveTarget(null);
      await fetchPlanChanges();
    } catch (err: unknown) {
      const message = extractPlanChangeApiErrorMessage(
        err,
        t,
        t("vpsPlanChangeResolveFailed")
      );
      setResolveError(message);
      toast.error(message);
    } finally {
      setResolving(false);
    }
  };

  const hasFilters =
    statusFilter !== "all" ||
    directionFilter !== "all" ||
    selectedUserId !== "" ||
    searchInput.trim() !== "";

  const handleClearFilters = () => {
    setStatusFilter("all");
    setDirectionFilter("all");
    setSelectedUserId("");
    setSearchInput("");
    setDebouncedSearch("");
    setPage(1);
  };

  const formatNet = useCallback(
    (mbps: number | null | undefined) =>
      formatNetworkLimit(mbps, t("vpsPlanUnlimited"), (val) =>
        t("vpsPlanMbpsValue", { mbps: val })
      ),
    [t]
  );

  const formatInstanceTypeLabel = useCallback(
    (instanceType: string) =>
      instanceType === "virtual-machine"
        ? t("vpsPlanInstanceTypeVm")
        : t("vpsPlanInstanceTypeContainer"),
    [t]
  );

  const usageByVersionId = useMemo(() => {
    const map = new Map<number, number>();
    if (usage) {
      for (const item of usage.versions) {
        map.set(item.vps_plan_version_id, item.active_vms_count);
      }
    }
    return map;
  }, [usage]);

  const sortedVersions = useMemo(
    () => sortPlanVersionsNewestFirst(versions),
    [versions]
  );

  const previousByVersionId = useMemo(
    () => buildPreviousVersionMap(versions),
    [versions]
  );

  const hasVersionFilters =
    versionStatusFilter !== "all" || versionSearch.trim() !== "";

  const handleClearVersionFilters = () => {
    setVersionStatusFilter("all");
    setVersionSearch("");
  };

  const filteredVersions = useMemo(() => {
    const query = versionSearch.trim().toLowerCase();
    return sortedVersions.filter((ver) => {
      if (versionStatusFilter !== "all" && ver.status !== versionStatusFilter) {
        return false;
      }
      if (!query) {
        return true;
      }
      const versionLabel =
        ver.version !== null
          ? `v${ver.version} ${ver.version} ${t("vpsPlanVersionLabel", {
              version: ver.version,
            })}`
          : `draft ${t("vpsPlanDraftBadge")}`;
      const haystack = [
        versionLabel,
        ver.status,
        t(getPlanStatusTranslationKey(ver.status)),
        ver.change_summary ?? "",
        ver.instance_type,
        formatInstanceTypeLabel(ver.instance_type),
        `${ver.cpu_cores} vcpu`,
        formatPlanRam(ver.ram_mb),
        `${ver.ram_mb}`,
        `${ver.disk_gb} gb`,
        formatNet(ver.net_download_mbps),
        formatNet(ver.net_upload_mbps),
      ]
        .join(" ")
        .toLowerCase();

      return haystack.includes(query);
    });
  }, [
    sortedVersions,
    versionStatusFilter,
    versionSearch,
    t,
    formatInstanceTypeLabel,
    formatNet,
  ]);

  const anyLoading = loading || versionsLoading;
  const hasReconciliationRequired = changes.some(
    (c) => c.status === "reconciliation_required"
  );

  const formatDiffChip = (diff: PlanVersionDiffItem): string => {
    switch (diff.field) {
      case "cpu_cores":
        return `${t("vpsPlanCpuLabel")}: ${diff.from} → ${diff.to}`;
      case "ram_mb":
        return `${t("vpsPlanRamLabel")}: ${formatPlanRam(
          Number(diff.from)
        )} → ${formatPlanRam(Number(diff.to))}`;
      case "disk_gb":
        return `${t("vpsPlanDiskLabel")}: ${diff.from} GiB → ${diff.to} GiB`;
      case "instance_type":
        return `${t("vpsPlanFieldInstanceType")}: ${formatInstanceTypeLabel(
          String(diff.from)
        )} → ${formatInstanceTypeLabel(String(diff.to))}`;
      case "net_download_mbps":
        return `${t("vpsPlanDownloadLabel")}: ${formatNet(
          diff.from as number | null
        )} → ${formatNet(diff.to as number | null)}`;
      case "net_upload_mbps":
        return `${t("vpsPlanUploadLabel")}: ${formatNet(
          diff.from as number | null
        )} → ${formatNet(diff.to as number | null)}`;
    }
  };

  return (
    <div
      className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/60 backdrop-blur-sm animate-fadeIn"
      onClick={(e) => {
        if (e.target === e.currentTarget && !resolveTarget) {
          onClose();
        }
      }}
    >
      <div className="relative w-full max-w-6xl bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-800 rounded-3xl shadow-2xl flex flex-col overflow-hidden max-h-[90vh] transition-colors">
        {/* Modal Header */}
        <div className="flex-shrink-0 flex flex-col sm:flex-row sm:items-center justify-between gap-4 px-6 sm:px-8 pt-6 sm:pt-8 pb-4 border-b border-gray-100 dark:border-gray-800">
          <div className="flex items-start gap-3 min-w-0">
            <div className="p-2.5 rounded-2xl bg-blue-500/10 text-blue-600 dark:text-blue-400 border border-blue-500/20 shrink-0">
              <ArrowLeftRight className="w-5 h-5" />
            </div>
            <div className="min-w-0">
              <div className="flex items-center flex-wrap gap-2">
                <h2 className="text-xl font-bold text-gray-900 dark:text-white tracking-tight truncate">
                  {t("vpsPlanChangesModalTitle", { plan: plan.name })}
                </h2>
                <span className="px-2 py-0.5 rounded-lg text-[11px] font-mono bg-gray-100 dark:bg-gray-800 text-gray-600 dark:text-gray-300">
                  {plan.slug}
                </span>
              </div>
              <p className="text-xs text-gray-500 dark:text-gray-400 mt-1">
                {t("vpsPlanChangesModalSubtitle")}
              </p>
            </div>
          </div>

          <div className="flex items-center gap-2 self-end sm:self-auto shrink-0">
            <button
              type="button"
              onClick={() => void Promise.all([fetchVersions(), fetchPlanChanges()])}
              disabled={anyLoading}
              className="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-2xl border border-gray-200 dark:border-gray-800 bg-white dark:bg-gray-900 hover:bg-gray-50 dark:hover:bg-gray-800 text-xs font-semibold text-gray-700 dark:text-gray-200 transition disabled:opacity-50"
            >
              <RefreshCw className={`w-3.5 h-3.5 ${anyLoading ? "animate-spin" : ""}`} />
              <span>{t("vpsPlansRefresh")}</span>
            </button>

            <button
              type="button"
              onClick={onClose}
              aria-label={t("vpsPlanClose")}
              className="p-2 rounded-xl text-gray-400 hover:text-gray-600 dark:hover:text-gray-200 hover:bg-gray-100 dark:hover:bg-gray-800 transition"
            >
              <X className="w-5 h-5" />
            </button>
          </div>
        </div>

        <div className="flex-1 min-h-0 overflow-y-auto px-6 sm:px-8 pb-6 sm:pb-8 pt-6 space-y-5">
        {/* Tab Bar */}
        <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-3 border-b border-gray-100 dark:border-gray-800 pb-3">
          <div className="flex items-center gap-2 flex-wrap" role="tablist">
            <button
              type="button"
              role="tab"
              aria-selected={activeTab === "versions"}
              onClick={() => setActiveTab("versions")}
              className={`inline-flex items-center gap-2 px-3.5 py-2 rounded-2xl text-xs font-semibold transition ${
                activeTab === "versions"
                  ? "bg-blue-600 text-white shadow-sm shadow-blue-600/20"
                  : "bg-gray-100 dark:bg-gray-800/70 text-gray-700 dark:text-gray-300 hover:bg-gray-200/70 dark:hover:bg-gray-800"
              }`}
            >
              <History className="w-3.5 h-3.5" />
              <span>{t("vpsPlanChangesTabVersions")}</span>
              <span
                className={`px-1.5 py-0.5 rounded-full text-[10px] font-bold ${
                  activeTab === "versions"
                    ? "bg-white/20 text-white"
                    : "bg-white dark:bg-gray-900 text-gray-600 dark:text-gray-300"
                }`}
              >
                {versions.length}
              </span>
            </button>

            <button
              type="button"
              role="tab"
              aria-selected={activeTab === "operations"}
              onClick={() => setActiveTab("operations")}
              className={`inline-flex items-center gap-2 px-3.5 py-2 rounded-2xl text-xs font-semibold transition ${
                activeTab === "operations"
                  ? "bg-blue-600 text-white shadow-sm shadow-blue-600/20"
                  : "bg-gray-100 dark:bg-gray-800/70 text-gray-700 dark:text-gray-300 hover:bg-gray-200/70 dark:hover:bg-gray-800"
              }`}
            >
              <ArrowLeftRight className="w-3.5 h-3.5" />
              <span>{t("vpsPlanChangesTabOperations")}</span>
              <span
                className={`inline-flex items-center gap-1 px-1.5 py-0.5 rounded-full text-[10px] font-bold ${
                  hasReconciliationRequired
                    ? activeTab === "operations"
                      ? "bg-amber-400/25 text-amber-100"
                      : "bg-amber-500/15 text-amber-600 dark:text-amber-400 border border-amber-500/30"
                    : activeTab === "operations"
                    ? "bg-white/20 text-white"
                    : "bg-white dark:bg-gray-900 text-gray-600 dark:text-gray-300"
                }`}
              >
                {hasReconciliationRequired && (
                  <span
                    className="w-1.5 h-1.5 rounded-full bg-amber-400"
                    aria-hidden="true"
                  />
                )}
                <span>{total}</span>
              </span>
            </button>
          </div>

          {onOpenVersions && (
            <button
              type="button"
              onClick={() => onOpenVersions(plan)}
              className="inline-flex items-center gap-1.5 self-start sm:self-auto px-3 py-1.5 rounded-xl border border-gray-200 dark:border-gray-800 bg-white dark:bg-gray-900 hover:bg-gray-50 dark:hover:bg-gray-800 text-xs font-semibold text-gray-600 dark:text-gray-300 transition"
            >
              <span>{t("vpsPlanEditManage")}</span>
            </button>
          )}
        </div>

        {/* Plan Versions Tab */}
        {activeTab === "versions" && (
          <div className="space-y-4">
            {/* Version Filters & Active VMs Summary */}
            <div className="p-4 rounded-2xl bg-gray-50/70 dark:bg-gray-950/40 border border-gray-200 dark:border-gray-800">
              <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-12 gap-3 items-end">
                <div className="sm:col-span-2 lg:col-span-6">
                  <label className="block text-[11px] font-semibold text-gray-500 dark:text-gray-400 mb-1">
                    {t("vpsPlanChangeFilterSearch")}
                  </label>
                  <div className="relative flex items-center">
                    <Search className="w-3.5 h-3.5 text-gray-400 absolute left-3 pointer-events-none" />
                    <input
                      type="text"
                      value={versionSearch}
                      onChange={(e) => setVersionSearch(e.target.value)}
                      placeholder={t("vpsPlanVersionFilterSearchPlaceholder")}
                      className="w-full pl-8 pr-8 py-2 rounded-xl border border-gray-200 dark:border-gray-800 bg-white dark:bg-gray-900 text-xs font-medium text-gray-900 dark:text-gray-100 placeholder-gray-400 dark:placeholder-gray-500 focus:outline-none focus:border-blue-500"
                    />
                    {versionSearch && (
                      <button
                        type="button"
                        onClick={() => setVersionSearch("")}
                        aria-label={t("vpsPlanChangeClearFilters")}
                        className="absolute right-2 p-1 rounded-md text-gray-400 hover:text-gray-700 dark:hover:text-gray-200 hover:bg-gray-100 dark:hover:bg-gray-800 transition"
                      >
                        <X className="w-3.5 h-3.5" />
                      </button>
                    )}
                  </div>
                </div>

                <div className="lg:col-span-3">
                  <label className="block text-[11px] font-semibold text-gray-500 dark:text-gray-400 mb-1">
                    {t("vpsPlanColStatus")}
                  </label>
                  <select
                    value={versionStatusFilter}
                    onChange={(e) => setVersionStatusFilter(e.target.value)}
                    className="w-full px-3 py-2 rounded-xl border border-gray-200 dark:border-gray-800 bg-white dark:bg-gray-900 text-xs font-medium text-gray-900 dark:text-gray-100 focus:outline-none focus:border-blue-500"
                  >
                    {VERSION_STATUS_OPTIONS.map((statusOpt) => (
                      <option key={statusOpt} value={statusOpt}>
                        {statusOpt === "all"
                          ? t("vpsPlanFilterAllStatuses")
                          : t(getPlanStatusTranslationKey(statusOpt))}
                      </option>
                    ))}
                  </select>
                </div>

                <div className="lg:col-span-3 flex items-center justify-start lg:justify-end gap-2">
                  {usage && (
                    <span className="px-3 py-2 rounded-xl text-xs font-semibold bg-blue-500/10 text-blue-600 dark:text-blue-400 border border-blue-500/20 whitespace-nowrap">
                      {t("vpsPlanTotalActiveVms")}: {usage.total_active_vms}
                    </span>
                  )}
                </div>
              </div>

              {hasVersionFilters && (
                <div className="mt-3 flex justify-end">
                  <button
                    type="button"
                    onClick={handleClearVersionFilters}
                    className="inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-xl border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-900 text-xs font-semibold text-gray-600 dark:text-gray-300 hover:bg-gray-100 dark:hover:bg-gray-800 transition"
                  >
                    <X className="w-3.5 h-3.5" />
                    <span>{t("vpsPlanChangeClearFilters")}</span>
                  </button>
                </div>
              )}
            </div>

            {/* Version History List */}
            {versionsLoading ? (
              <div className="rounded-2xl border border-gray-200 dark:border-gray-800 bg-white dark:bg-gray-900 py-16 flex flex-col items-center justify-center gap-2 text-xs text-gray-500 dark:text-gray-400">
                <Loader2 className="w-6 h-6 animate-spin text-blue-500" />
                <span>{t("loading")}</span>
              </div>
            ) : versionsError ? (
              <div className="rounded-2xl border border-gray-200 dark:border-gray-800 bg-white dark:bg-gray-900 p-6 flex items-center justify-between gap-4 text-xs text-red-600 dark:text-red-400">
                <div className="flex items-center gap-2">
                  <AlertCircle className="w-4 h-4 shrink-0" />
                  <span>{versionsError}</span>
                </div>
                <button
                  type="button"
                  onClick={() => void fetchVersions()}
                  className="px-3.5 py-1.5 rounded-xl bg-red-600 text-white font-semibold hover:bg-red-500 transition"
                >
                  {t("vpsPlansRetry")}
                </button>
              </div>
            ) : versions.length === 0 ? (
              <div className="rounded-2xl border border-gray-200 dark:border-gray-800 bg-white dark:bg-gray-900 py-14 px-6 text-center flex flex-col items-center gap-3">
                <div className="p-3 rounded-2xl bg-gray-100 dark:bg-gray-800/80 text-gray-400 dark:text-gray-500">
                  <History className="w-5 h-5" />
                </div>
                <p className="text-xs font-medium text-gray-600 dark:text-gray-300">
                  {t("vpsPlanNoVersionsYet")}
                </p>
              </div>
            ) : filteredVersions.length === 0 ? (
              <div className="rounded-2xl border border-gray-200 dark:border-gray-800 bg-white dark:bg-gray-900 py-14 px-6 text-center flex flex-col items-center gap-3">
                <div className="p-3 rounded-2xl bg-gray-100 dark:bg-gray-800/80 text-gray-400 dark:text-gray-500">
                  <History className="w-5 h-5" />
                </div>
                <p className="text-xs font-medium text-gray-600 dark:text-gray-300 max-w-md">
                  {t("vpsPlanVersionFilteredEmpty")}
                </p>
                <button
                  type="button"
                  onClick={handleClearVersionFilters}
                  className="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-900 hover:bg-gray-50 dark:hover:bg-gray-800 text-xs font-semibold text-gray-700 dark:text-gray-200 transition"
                >
                  {t("vpsPlanChangeClearFilters")}
                </button>
              </div>
            ) : (
              <div className="space-y-3">
                {filteredVersions.map((ver) => {
                  const activeCount =
                    usageByVersionId.get(ver.id) ?? ver.active_vms_count ?? 0;
                  const versionLabel =
                    ver.version !== null
                      ? t("vpsPlanVersionLabel", { version: ver.version })
                      : t("vpsPlanDraftBadge");
                  const previous = previousByVersionId.get(ver.id) ?? null;
                  const diffs = computePlanVersionDiffs(ver, previous);
                  const previousLabel = previous
                    ? previous.version !== null
                      ? t("vpsPlanVersionLabel", { version: previous.version })
                      : t("vpsPlanDraftBadge")
                    : null;

                  return (
                    <div
                      key={ver.id}
                      className="p-4 sm:p-5 rounded-2xl bg-gray-50/70 dark:bg-gray-950/50 border border-gray-200 dark:border-gray-800 space-y-3"
                    >
                      {/* Header line */}
                      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                        <div className="flex items-center flex-wrap gap-2">
                          <span className="px-2.5 py-0.5 rounded-lg text-xs font-mono font-bold bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-800 text-gray-900 dark:text-white">
                            {versionLabel}
                          </span>
                          <span
                            className={`px-2.5 py-0.5 rounded-full text-[11px] font-semibold ${getPlanStatusBadgeStyle(
                              ver.status
                            )}`}
                          >
                            {t(getPlanStatusTranslationKey(ver.status))}
                          </span>
                          <span className="px-2.5 py-0.5 rounded-xl text-[11px] font-semibold bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-800 text-gray-700 dark:text-gray-300">
                            {t("vpsPlanActiveVmsCount", { count: activeCount })}
                          </span>
                        </div>
                        <span className="text-[11px] text-gray-500 dark:text-gray-400">
                          {formatTimestamp(ver.published_at ?? ver.created_at)}
                        </span>
                      </div>

                      {/* Full resource spec summary */}
                      <div className="text-xs font-medium text-gray-800 dark:text-gray-200 flex flex-wrap items-center gap-x-2 gap-y-1">
                        <span>{t("vpsPlanCpuValue", { count: ver.cpu_cores })}</span>
                        <span className="text-gray-400">&middot;</span>
                        <span>{formatPlanRam(ver.ram_mb)}</span>
                        <span className="text-gray-400">&middot;</span>
                        <span>{t("vpsPlanDiskValue", { gb: ver.disk_gb })}</span>
                        <span className="text-gray-400">&middot;</span>
                        <span>{formatInstanceTypeLabel(ver.instance_type)}</span>
                        <span className="text-gray-400">&middot;</span>
                        <span>
                          ↓ {formatNet(ver.net_download_mbps)} / ↑{" "}
                          {formatNet(ver.net_upload_mbps)}
                        </span>
                      </div>

                      {/* Changes vs previous version */}
                      <div className="flex flex-wrap items-center gap-2">
                        {previous === null ? (
                          <span className="inline-flex items-center px-2.5 py-1 rounded-xl text-[11px] font-semibold bg-gray-100 dark:bg-gray-800 text-gray-600 dark:text-gray-300 border border-gray-200 dark:border-gray-700">
                            {t("vpsPlanVersionInitial")}
                          </span>
                        ) : (
                          <>
                            <span className="text-[11px] font-semibold text-gray-500 dark:text-gray-400">
                              {t("vpsPlanVersionDiffFrom", {
                                from: previousLabel ?? "",
                              })}
                              :
                            </span>
                            {diffs.length === 0 ? (
                              <span className="inline-flex items-center px-2.5 py-0.5 rounded-xl text-[11px] font-medium bg-gray-100 dark:bg-gray-800 text-gray-600 dark:text-gray-300 border border-gray-200 dark:border-gray-700">
                                {t("vpsPlanVersionNoSpecChanges")}
                              </span>
                            ) : (
                              diffs.map((diff) => (
                                <span
                                  key={diff.field}
                                  className={`inline-flex items-center px-2.5 py-0.5 rounded-xl text-[11px] font-semibold ${getDiffChipStyle(
                                    diff.kind
                                  )}`}
                                >
                                  {formatDiffChip(diff)}
                                </span>
                              ))
                            )}
                          </>
                        )}
                      </div>

                      {/* Optional change summary */}
                      {ver.change_summary && ver.change_summary.trim() !== "" && (
                        <div className="text-xs italic text-gray-600 dark:text-gray-300 bg-white/80 dark:bg-gray-900/70 border border-gray-200/70 dark:border-gray-800/80 rounded-xl px-3 py-2">
                          &ldquo;{ver.change_summary}&rdquo;
                        </div>
                      )}
                    </div>
                  );
                })}
              </div>
            )}
          </div>
        )}

        {/* VM Migrations Tab */}
        {activeTab === "operations" && (
          <>
            {/* Filters */}
        <div className="p-4 rounded-2xl bg-gray-50/70 dark:bg-gray-950/40 border border-gray-200 dark:border-gray-800 relative z-20">
          <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-12 gap-3 items-end">
            <div className="sm:col-span-2 lg:col-span-4">
              <label className="block text-[11px] font-semibold text-gray-500 dark:text-gray-400 mb-1">
                {t("vpsPlanChangeFilterSearch")}
              </label>
              <div className="relative flex items-center">
                <Search className="w-3.5 h-3.5 text-gray-400 absolute left-3 pointer-events-none" />
                <input
                  type="text"
                  value={searchInput}
                  onChange={(e) => setSearchInput(e.target.value)}
                  placeholder={t("vpsPlanChangeFilterSearchPlaceholder")}
                  className="w-full pl-8 pr-8 py-2 rounded-xl border border-gray-200 dark:border-gray-800 bg-white dark:bg-gray-900 text-xs font-medium text-gray-900 dark:text-gray-100 placeholder-gray-400 dark:placeholder-gray-500 focus:outline-none focus:border-blue-500"
                />
                {searchInput && (
                  <button
                    type="button"
                    onClick={() => {
                      setSearchInput("");
                      setDebouncedSearch("");
                      setPage(1);
                    }}
                    aria-label={t("vpsPlanChangeClearFilters")}
                    className="absolute right-2 p-1 rounded-md text-gray-400 hover:text-gray-700 dark:hover:text-gray-200 hover:bg-gray-100 dark:hover:bg-gray-800 transition"
                  >
                    <X className="w-3.5 h-3.5" />
                  </button>
                )}
              </div>
            </div>

            <div className="sm:col-span-2 lg:col-span-4">
              <label className="block text-[11px] font-semibold text-gray-500 dark:text-gray-400 mb-1">
                {t("vpsPlanChangeFilterTenant")}
              </label>
              <SearchableUserSelect
                selectedUserId={selectedUserId}
                onSelectUser={(userId) => {
                  setSelectedUserId(userId);
                  setPage(1);
                }}
              />
            </div>

            <div className="lg:col-span-2">
              <label className="block text-[11px] font-semibold text-gray-500 dark:text-gray-400 mb-1">
                {t("vpsPlanColStatus")}
              </label>
              <select
                value={statusFilter}
                onChange={(e) => {
                  setStatusFilter(e.target.value);
                  setPage(1);
                }}
                className="w-full px-3 py-2 rounded-xl border border-gray-200 dark:border-gray-800 bg-white dark:bg-gray-900 text-xs font-medium text-gray-900 dark:text-gray-100 focus:outline-none focus:border-blue-500"
              >
                {ADMIN_PLAN_CHANGE_STATUS_OPTIONS.map((statusOpt) => (
                  <option key={statusOpt} value={statusOpt}>
                    {statusOpt === "all"
                      ? t("vpsPlanChangeFilterAllStatuses")
                      : translatePlanChangeStatus(statusOpt, t)}
                  </option>
                ))}
              </select>
            </div>

            <div className="lg:col-span-2">
              <label className="block text-[11px] font-semibold text-gray-500 dark:text-gray-400 mb-1">
                {t("vpsPlanChangeFilterDirection")}
              </label>
              <select
                value={directionFilter}
                onChange={(e) => {
                  setDirectionFilter(e.target.value);
                  setPage(1);
                }}
                className="w-full px-3 py-2 rounded-xl border border-gray-200 dark:border-gray-800 bg-white dark:bg-gray-900 text-xs font-medium text-gray-900 dark:text-gray-100 focus:outline-none focus:border-blue-500"
              >
                {ADMIN_PLAN_CHANGE_DIRECTION_OPTIONS.map((dirOpt) => (
                  <option key={dirOpt} value={dirOpt}>
                    {dirOpt === "all"
                      ? t("vpsPlanChangeFilterAllDirections")
                      : translateDirectionLabel(dirOpt, t)}
                  </option>
                ))}
              </select>
            </div>
          </div>

          {hasFilters && (
            <div className="mt-3 flex justify-end">
              <button
                type="button"
                onClick={handleClearFilters}
                className="inline-flex items-center gap-1.5 px-3.5 py-1.5 rounded-xl border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-900 text-xs font-semibold text-gray-600 dark:text-gray-300 hover:bg-gray-100 dark:hover:bg-gray-800 transition"
              >
                <X className="w-3.5 h-3.5" />
                <span>{t("vpsPlanChangeClearFilters")}</span>
              </button>
            </div>
          )}
        </div>

        {/* Table */}
        <div className="rounded-2xl border border-gray-200 dark:border-gray-800 bg-white dark:bg-gray-900 overflow-hidden shadow-sm">
          {loading ? (
            <div className="py-16 flex flex-col items-center justify-center gap-2 text-xs text-gray-500 dark:text-gray-400">
              <Loader2 className="w-6 h-6 animate-spin text-blue-500" />
              <span>{t("loading")}</span>
            </div>
          ) : error ? (
            <div className="p-6 flex items-center justify-between gap-4 text-xs text-red-600 dark:text-red-400">
              <div className="flex items-center gap-2">
                <AlertCircle className="w-4 h-4 shrink-0" />
                <span>{error}</span>
              </div>
              <button
                type="button"
                onClick={() => void fetchPlanChanges()}
                className="px-3.5 py-1.5 rounded-xl bg-red-600 text-white font-semibold hover:bg-red-500 transition"
              >
                {t("vpsPlansRetry")}
              </button>
            </div>
          ) : changes.length === 0 ? (
            <div className="py-14 px-6 text-center flex flex-col items-center gap-3">
              <div className="p-3 rounded-2xl bg-gray-100 dark:bg-gray-800/80 text-gray-400 dark:text-gray-500">
                <ArrowLeftRight className="w-5 h-5" />
              </div>
              {hasFilters ? (
                <>
                  <p className="text-xs font-medium text-gray-600 dark:text-gray-300 max-w-md">
                    {t("vpsPlanChangeAdminEmpty")}
                  </p>
                  <button
                    type="button"
                    onClick={handleClearFilters}
                    className="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-900 hover:bg-gray-50 dark:hover:bg-gray-800 text-xs font-semibold text-gray-700 dark:text-gray-200 transition"
                  >
                    {t("vpsPlanChangeClearFilters")}
                  </button>
                </>
              ) : (
                <>
                  <div className="space-y-1 max-w-md">
                    <p className="text-xs font-semibold text-gray-700 dark:text-gray-200">
                      {t("vpsPlanChangeAdminEmptyNoOperations")}
                    </p>
                    <p className="text-xs text-gray-500 dark:text-gray-400">
                      {t("vpsPlanChangeAdminEmptyVersionsHint")}
                    </p>
                  </div>
                  {versions.length > 0 && (
                    <button
                      type="button"
                      onClick={() => setActiveTab("versions")}
                      className="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-blue-600 hover:bg-blue-500 text-white text-xs font-semibold shadow-sm shadow-blue-600/20 transition"
                    >
                      {t("vpsPlanChangeOpenVersionsButton")}
                    </button>
                  )}
                </>
              )}
            </div>
          ) : (
            <>
              <div className="overflow-x-auto relative">
                <table className="w-full text-left text-xs">
                  <thead className="bg-gray-50 dark:bg-gray-950/60 border-b border-gray-200 dark:border-gray-800 text-[11px] uppercase tracking-wider text-gray-500 dark:text-gray-400">
                    <tr>
                      <th scope="col" className="px-5 py-3.5 font-semibold">
                        {t("vpsPlanChangeColOperation")}
                      </th>
                      <th scope="col" className="px-4 py-3.5 font-semibold">
                        {t("vpsPlanChangeColVm")}
                      </th>
                      <th scope="col" className="px-4 py-3.5 font-semibold">
                        {t("vpsPlanChangeColUser")}
                      </th>
                      <th scope="col" className="px-4 py-3.5 font-semibold">
                        {t("vpsPlanChangeColTransition")}
                      </th>
                      <th scope="col" className="px-4 py-3.5 font-semibold">
                        {t("vpsPlanChangeColResources")}
                      </th>
                      <th scope="col" className="px-4 py-3.5 font-semibold">
                        {t("vpsPlanChangeColStatus")}
                      </th>
                      <StickyActionsTh>{t("vpsPlanChangeColActions")}</StickyActionsTh>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-gray-200 dark:divide-gray-800">
                    {changes.map((change) => {
                      const needsResolution =
                        change.status === "reconciliation_required";
                      const isExpanded = expandedPublicId === change.public_id;
                      const direction = resolvePlanChangeDirection(change, plan.id);
                      const directionLabel = translateDirectionLabel(direction, t);

                      const rowActions: RowAction[] = [
                        {
                          id: "details",
                          icon: isExpanded ? ChevronUp : Eye,
                          label: isExpanded
                            ? t("vpsPlanChangeHideDetails")
                            : t("vpsPlanChangeViewDetails"),
                          severity: "safe",
                          tone: "info",
                          onSelect: () =>
                            setExpandedPublicId((prev) =>
                              prev === change.public_id ? null : change.public_id
                            ),
                        },
                        {
                          id: "resolve",
                          icon: Wrench,
                          label: t("vpsPlanChangeResolveButton"),
                          severity: "caution",
                          tone: "accent",
                          hidden: !needsResolution,
                          onSelect: () => openResolveModal(change),
                        },
                      ];

                      return (
                        <React.Fragment key={change.public_id}>
                          <tr
                            onClick={() =>
                              setExpandedPublicId((prev) =>
                                prev === change.public_id ? null : change.public_id
                              )
                            }
                            className="hover:bg-gray-50 dark:hover:bg-gray-800/40 transition group cursor-pointer"
                          >
                            <td className="px-5 py-3.5 align-top">
                              <div className="font-mono text-[11px] font-bold text-gray-900 dark:text-gray-100">
                                {change.public_id}
                              </div>
                              <div className="text-[11px] text-gray-400 mt-0.5">
                                {formatTimestamp(change.requested_at ?? change.created_at)}
                              </div>
                            </td>

                            <td className="px-4 py-3.5 align-top">
                              <div className="font-semibold text-gray-900 dark:text-gray-100 font-mono">
                                {change.virtual_machine?.name ??
                                  `#${change.virtual_machine_id}`}
                              </div>
                              <div className="text-[11px] text-gray-400">
                                VM #{change.virtual_machine_id}
                              </div>
                            </td>

                            <td className="px-4 py-3.5 align-top">
                              <div className="font-semibold text-gray-900 dark:text-gray-100">
                                {change.user?.name ?? `User #${change.user_id}`}
                              </div>
                              <div className="text-[11px] text-gray-400">
                                {change.user?.email
                                  ? `${change.user.email} (#${change.user_id})`
                                  : `#${change.user_id}`}
                              </div>
                            </td>

                            <td className="px-4 py-3.5 align-top space-y-1">
                              <div className="font-semibold text-gray-800 dark:text-gray-200">
                                {change.from_version?.plan_name
                                  ? `${change.from_version.plan_name} (v${
                                      change.from_version.version ?? "?"
                                    })`
                                  : t("vpsPlanChangeCustomResourcesLabel")}
                                {" → "}
                                {change.to_version?.plan_name
                                  ? `${change.to_version.plan_name} (v${
                                      change.to_version.version ?? "?"
                                    })`
                                  : "—"}
                              </div>
                              <span
                                className={`inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-semibold ${getDirectionBadgeStyle(
                                  direction
                                )}`}
                              >
                                {directionLabel}
                              </span>
                            </td>

                            <td className="px-4 py-3.5 align-top text-gray-600 dark:text-gray-300 whitespace-nowrap">
                              <div>
                                {change.old_resources.cpu_cores} vCPU &rarr;{" "}
                                <span className="font-semibold text-gray-900 dark:text-gray-100">
                                  {change.new_resources.cpu_cores} vCPU
                                </span>
                              </div>
                              <div>
                                {formatPlanRam(change.old_resources.ram_mb)} &rarr;{" "}
                                <span className="font-semibold text-gray-900 dark:text-gray-100">
                                  {formatPlanRam(change.new_resources.ram_mb)}
                                </span>
                              </div>
                              <div>
                                {change.old_resources.disk_gb} GiB &rarr;{" "}
                                <span className="font-semibold text-gray-900 dark:text-gray-100">
                                  {change.new_resources.disk_gb} GiB
                                </span>
                              </div>
                            </td>

                            <td className="px-4 py-3.5 align-top space-y-1">
                              <div className="flex items-center gap-1.5 flex-wrap">
                                <span
                                  className={`inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-[11px] font-semibold ${getPlanChangeStatusBadgeStyle(
                                    change.status
                                  )}`}
                                >
                                  {isPlanChangePollingActive(change.status) && (
                                    <Loader2 className="w-3 h-3 animate-spin" />
                                  )}
                                  {change.status === "completed" && (
                                    <CheckCircle2 className="w-3 h-3" />
                                  )}
                                  {change.status === "failed" && (
                                    <XCircle className="w-3 h-3" />
                                  )}
                                  {needsResolution && (
                                    <AlertTriangle className="w-3 h-3" />
                                  )}
                                  <span>
                                    {translatePlanChangeStatus(change.status, t)}
                                  </span>
                                </span>
                                {change.stage && (
                                  <span className="text-[11px] text-gray-500 dark:text-gray-400">
                                    ({translatePlanChangeStage(change.stage, t)})
                                  </span>
                                )}
                              </div>

                              {(change.status === "failed" || needsResolution) &&
                                (change.error_message || change.error_code) && (
                                  <div className="text-[11px] text-gray-500 dark:text-gray-400 max-w-xs break-words">
                                    {change.error_message ||
                                      translatePlanChangeErrorCode(change.error_code, t)}
                                  </div>
                                )}
                            </td>

                            <StickyActionsTd className="align-top">
                              <RowActions actions={rowActions} />
                            </StickyActionsTd>
                          </tr>

                          {isExpanded && (
                            <tr className="bg-gray-50/80 dark:bg-gray-950/60">
                              <td colSpan={7} className="px-5 py-4">
                                <div className="space-y-4">
                                  <div className="text-[11px] font-bold uppercase tracking-wider text-gray-500 dark:text-gray-400">
                                    {t("vpsPlanChangeDetailsSection")}
                                  </div>

                                  <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3 text-xs">
                                    <div className="p-3 rounded-xl bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-800">
                                      <div className="text-[11px] text-gray-400">
                                        {t("vpsPlanChangeInitiatorLabel")}
                                      </div>
                                      <div className="font-semibold text-gray-900 dark:text-gray-100 mt-0.5 truncate">
                                        {change.initiator
                                          ? `${change.initiator.name} (${change.initiator.email})`
                                          : change.initiated_by
                                          ? `#${change.initiated_by}`
                                          : "—"}
                                      </div>
                                    </div>

                                    <div className="p-3 rounded-xl bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-800">
                                      <div className="text-[11px] text-gray-400">
                                        {t("vpsPlanChangeDriverLabel")}
                                      </div>
                                      <div className="font-mono font-semibold text-gray-900 dark:text-gray-100 mt-0.5 truncate">
                                        {change.driver_name
                                          ? `${change.driver_name}${
                                              change.driver_operation_id
                                                ? ` · ${change.driver_operation_id}`
                                                : ""
                                            }`
                                          : "—"}
                                      </div>
                                    </div>

                                    <div className="p-3 rounded-xl bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-800">
                                      <div className="text-[11px] text-gray-400">
                                        {t("vpsPlanChangeAuthRefLabel")}
                                      </div>
                                      <div className="font-mono font-semibold text-gray-900 dark:text-gray-100 mt-0.5 truncate">
                                        {change.authorization_ref ?? "—"}
                                      </div>
                                    </div>

                                    <div className="p-3 rounded-xl bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-800">
                                      <div className="text-[11px] text-gray-400">
                                        {t("vpsPlanNetworkLabel")}
                                      </div>
                                      <div className="font-semibold text-gray-900 dark:text-gray-100 mt-0.5">
                                        ↓ {formatNet(change.old_resources.net_download_mbps)} &rarr;{" "}
                                        {formatNet(change.new_resources.net_download_mbps)}
                                      </div>
                                      <div className="text-[11px] text-gray-500 dark:text-gray-400">
                                        ↑ {formatNet(change.old_resources.net_upload_mbps)} &rarr;{" "}
                                        {formatNet(change.new_resources.net_upload_mbps)}
                                      </div>
                                    </div>
                                  </div>

                                  <div className="grid grid-cols-2 sm:grid-cols-4 gap-3 text-xs">
                                    <div className="p-3 rounded-xl bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-800">
                                      <div className="text-[11px] text-gray-400">
                                        {t("vpsPlanChangeColRequestedAt")}
                                      </div>
                                      <div className="font-medium text-gray-800 dark:text-gray-200 mt-0.5">
                                        {formatTimestamp(change.requested_at ?? change.created_at)}
                                      </div>
                                    </div>

                                    <div className="p-3 rounded-xl bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-800">
                                      <div className="text-[11px] text-gray-400">
                                        {t("vpsPlanChangeStartedAtLabel")}
                                      </div>
                                      <div className="font-medium text-gray-800 dark:text-gray-200 mt-0.5">
                                        {formatTimestamp(change.started_at)}
                                      </div>
                                    </div>

                                    <div className="p-3 rounded-xl bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-800">
                                      <div className="text-[11px] text-gray-400">
                                        {change.failed_at
                                          ? t("vpsPlanChangeFailedAtLabel")
                                          : t("vpsPlanChangeCompletedAtLabel")}
                                      </div>
                                      <div className="font-medium text-gray-800 dark:text-gray-200 mt-0.5">
                                        {formatTimestamp(change.failed_at ?? change.completed_at)}
                                      </div>
                                    </div>

                                    <div className="p-3 rounded-xl bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-800">
                                      <div className="text-[11px] text-gray-400">
                                        {t("vpsPlanChangeDeadlineLabel")}
                                      </div>
                                      <div className="font-medium text-gray-800 dark:text-gray-200 mt-0.5">
                                        {formatTimestamp(change.apply_deadline)}
                                      </div>
                                    </div>
                                  </div>

                                  <div className="p-3 rounded-xl bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-800 flex flex-wrap items-center gap-x-6 gap-y-1 text-xs">
                                    <div>
                                      <span className="text-gray-400">{t("vpsPlanRamLabel")}: </span>
                                      <span className="font-medium text-gray-800 dark:text-gray-200">
                                        {formatPlanRam(change.old_resources.ram_mb)} &rarr;{" "}
                                        {formatPlanRam(change.new_resources.ram_mb)}
                                      </span>
                                    </div>
                                    {change.virtual_machine && (
                                      <div>
                                        <span className="text-gray-400">Project: </span>
                                        <span className="font-mono text-gray-800 dark:text-gray-200">
                                          {change.virtual_machine.incus_project} (
                                          {change.virtual_machine.status})
                                        </span>
                                      </div>
                                    )}
                                  </div>

                                  {(change.error_code || change.error_message) && (
                                    <div className="p-3 rounded-xl bg-red-500/10 border border-red-500/20 text-xs text-red-700 dark:text-red-300 space-y-1">
                                      {change.error_code && (
                                        <div className="font-mono font-bold text-[11px]">
                                          {change.error_code}
                                        </div>
                                      )}
                                      <div>
                                        {change.error_message ||
                                          translatePlanChangeErrorCode(change.error_code, t)}
                                      </div>
                                    </div>
                                  )}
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

              <div className="px-5 py-3 border-t border-gray-100 dark:border-gray-800">
                <PaginationBar
                  currentPage={page}
                  lastPage={lastPage}
                  perPage={perPage}
                  total={total}
                  onPageChange={setPage}
                  onPerPageChange={(next) => {
                    setPerPage(next);
                    setPage(1);
                  }}
                />
              </div>
            </>
          )}
        </div>
          </>
        )}
        </div>
      </div>

      {/* Resolve Reconciliation Modal */}
      {resolveTarget && (
        <div
          className="fixed inset-0 z-[80] flex items-center justify-center p-4 bg-black/60 backdrop-blur-sm animate-fadeIn"
          onClick={(e) => {
            if (e.target === e.currentTarget && !resolving) {
              setResolveTarget(null);
            }
          }}
        >
          <form
            onSubmit={(e) => void handleSubmitResolve(e)}
            className="relative w-full max-w-lg bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-800 rounded-3xl shadow-2xl overflow-hidden"
          >
            <div className="px-6 py-4 border-b border-gray-200 dark:border-gray-800 bg-gray-50/70 dark:bg-gray-800/40 flex items-center justify-between gap-3">
              <div className="flex items-center gap-2.5">
                <div className="p-2 rounded-xl bg-orange-500/10 text-orange-600 dark:text-orange-400 border border-orange-500/20">
                  <Wrench className="w-4 h-4" />
                </div>
                <div>
                  <h3 className="text-sm font-bold text-gray-900 dark:text-white">
                    {t("vpsPlanChangeResolveModalTitle")}
                  </h3>
                  <p className="text-[11px] font-mono text-gray-500 dark:text-gray-400">
                    {resolveTarget.public_id}
                  </p>
                </div>
              </div>

              <button
                type="button"
                onClick={() => setResolveTarget(null)}
                disabled={resolving}
                className="p-1.5 rounded-xl text-gray-400 hover:text-gray-700 dark:hover:text-gray-200 hover:bg-gray-100 dark:hover:bg-gray-800 transition disabled:opacity-40"
              >
                <X className="w-4 h-4" />
              </button>
            </div>

            <div className="p-6 space-y-4 text-xs">
              <div className="p-3.5 rounded-2xl bg-gray-50 dark:bg-gray-800/50 border border-gray-200 dark:border-gray-800 space-y-1">
                <div className="font-semibold text-gray-900 dark:text-gray-100">
                  {resolveTarget.virtual_machine?.name ??
                    `VM #${resolveTarget.virtual_machine_id}`}
                </div>
                <div className="text-gray-600 dark:text-gray-300">
                  {resolveTarget.old_resources.cpu_cores} vCPU /{" "}
                  {formatPlanRam(resolveTarget.old_resources.ram_mb)} /{" "}
                  {resolveTarget.old_resources.disk_gb} GiB &rarr;{" "}
                  <span className="font-semibold text-gray-900 dark:text-gray-100">
                    {resolveTarget.new_resources.cpu_cores} vCPU /{" "}
                    {formatPlanRam(resolveTarget.new_resources.ram_mb)} /{" "}
                    {resolveTarget.new_resources.disk_gb} GiB
                  </span>
                </div>
                {(resolveTarget.error_message || resolveTarget.error_code) && (
                  <div className="text-orange-600 dark:text-orange-400 pt-1">
                    {resolveTarget.error_message ||
                      translatePlanChangeErrorCode(resolveTarget.error_code, t)}
                  </div>
                )}
              </div>

              <div className="space-y-2">
                <div className="font-semibold text-gray-700 dark:text-gray-300">
                  {t("vpsPlanChangeResolveActionLabel")}
                </div>

                {(
                  [
                    {
                      id: "complete",
                      title: t("vpsPlanChangeResolveActionComplete"),
                      desc: t("vpsPlanChangeResolveActionCompleteDesc"),
                    },
                    {
                      id: "fail",
                      title: t("vpsPlanChangeResolveActionFail"),
                      desc: t("vpsPlanChangeResolveActionFailDesc"),
                    },
                    {
                      id: "retry",
                      title: t("vpsPlanChangeResolveActionRetry"),
                      desc: t("vpsPlanChangeResolveActionRetryDesc"),
                    },
                  ] as const
                ).map((option) => (
                  <label
                    key={option.id}
                    className={`flex items-start gap-3 p-3 rounded-2xl border cursor-pointer transition ${
                      resolveAction === option.id
                        ? "border-blue-500 bg-blue-500/5"
                        : "border-gray-200 dark:border-gray-800 hover:border-gray-300 dark:hover:border-gray-700"
                    }`}
                  >
                    <input
                      type="radio"
                      name="resolve-action"
                      value={option.id}
                      checked={resolveAction === option.id}
                      onChange={() => setResolveAction(option.id)}
                      className="mt-0.5 text-blue-600 focus:ring-blue-500"
                    />
                    <div>
                      <div className="font-semibold text-gray-900 dark:text-gray-100">
                        {option.title}
                      </div>
                      <div className="text-[11px] text-gray-500 dark:text-gray-400 mt-0.5">
                        {option.desc}
                      </div>
                    </div>
                  </label>
                ))}
              </div>

              <div>
                <label className="block font-semibold text-gray-700 dark:text-gray-300 mb-1.5">
                  {t("vpsPlanChangeResolveNoteLabel")}
                </label>
                <textarea
                  rows={3}
                  maxLength={1000}
                  value={resolveNote}
                  onChange={(e) => setResolveNote(e.target.value)}
                  placeholder={t("vpsPlanChangeResolveNotePlaceholder")}
                  className="w-full px-3.5 py-2.5 rounded-2xl border border-gray-200 dark:border-gray-800 bg-gray-50 dark:bg-gray-950 text-xs text-gray-900 dark:text-gray-100 focus:outline-none focus:border-blue-500"
                />
              </div>

              {resolveError && (
                <div className="p-3 rounded-2xl bg-red-500/10 border border-red-500/20 flex items-start gap-2 text-red-700 dark:text-red-300">
                  <AlertCircle className="w-4 h-4 text-red-500 shrink-0 mt-0.5" />
                  <span>{resolveError}</span>
                </div>
              )}
            </div>

            <div className="px-6 py-4 border-t border-gray-200 dark:border-gray-800 bg-gray-50/70 dark:bg-gray-900 flex items-center justify-end gap-3">
              <button
                type="button"
                disabled={resolving}
                onClick={() => setResolveTarget(null)}
                className="px-4 py-2 rounded-xl border border-gray-200 dark:border-gray-700 text-xs font-semibold text-gray-700 dark:text-gray-300 hover:bg-gray-100 dark:hover:bg-gray-800 transition disabled:opacity-40"
              >
                {t("vpsPlanCancel")}
              </button>

              <button
                type="submit"
                disabled={resolving}
                className="inline-flex items-center gap-2 px-5 py-2 rounded-xl bg-orange-600 hover:bg-orange-500 text-white text-xs font-semibold shadow-sm shadow-orange-600/20 transition disabled:opacity-50"
              >
                {resolving && <Loader2 className="w-3.5 h-3.5 animate-spin" />}
                <span>
                  {resolving
                    ? t("vpsPlanChangeResolving")
                    : t("vpsPlanChangeResolveSubmit")}
                </span>
              </button>
            </div>
          </form>
        </div>
      )}
    </div>
  );
}
