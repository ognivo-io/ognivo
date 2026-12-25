"use client";

import React, { useCallback, useEffect, useState } from "react";
import { useRouter, useSearchParams } from "next/navigation";
import {
  AlertTriangle,
  CheckCircle2,
  Copy,
  Info,
  Loader2,
  RefreshCw,
  ShieldAlert,
  Trash2,
  X,
} from "lucide-react";
import {
  api,
  ApiError,
  type DriftListMeta,
  type DriftReportItem,
  type DriftSeverity,
} from "@/lib/api";
import { useI18n } from "@/lib/i18n/I18nContext";
import { useToast } from "@/lib/toast/ToastContext";
import { useDashboard } from "@/components/layout/DashboardContext";
import { ConfirmDeletionModal } from "./ConfirmDeletionModal";
import { ConfirmVolumeDeletionModal } from "./ConfirmVolumeDeletionModal";
import { ManualResolveDriftModal } from "./ManualResolveDriftModal";
import {
  formatHeldResourcesSummary,
  formatHeldVolumeSummary,
  formatMissingInDbCliCommand,
  resolvePrimaryDriftAction,
} from "./driftHelpers";
import { volumesApi } from "@/lib/api/volumes";

const DRIFT_KINDS = [
  "orphan_instance",
  "cleanup_failed",
  "missing_in_db",
  "resource_mismatch",
  "missing_on_host",
  "state_mismatch",
  "pool_mismatch",
  "orphan_volume",
  "volume_missing_on_host",
  "volume_missing_in_db",
  "volume_attachment_mismatch",
] as const;

export function AdminDriftView() {
  const { t } = useI18n();
  const { toast } = useToast();
  const router = useRouter();
  const searchParams = useSearchParams();
  const { hosts, refreshDriftBadge, driftSyncVersion, loadData, requestConfirm } = useDashboard();

  const initialHostId = searchParams.get("host_id") ?? "";
  const initialVmId = searchParams.get("vm_id") ?? "";

  const [hostFilter, setHostFilter] = useState<string>(initialHostId);
  const [kindFilter, setKindFilter] = useState<string>("");
  const [severityFilter, setSeverityFilter] = useState<DriftSeverity | "">("");
  const [statusFilter, setStatusFilter] = useState<"unresolved" | "resolved" | "all">("unresolved");
  const [vmFilter, setVmFilter] = useState<string>(initialVmId);

  const [items, setItems] = useState<DriftReportItem[]>([]);
  const [meta, setMeta] = useState<DriftListMeta>({
    unresolved_count: 0,
    critical_count: 0,
    current_page: 1,
    last_page: 1,
    per_page: 25,
    total: 0,
  });
  const [loading, setLoading] = useState(true);
  const [busyId, setBusyId] = useState<number | null>(null);

  const [confirmTarget, setConfirmTarget] = useState<{ vmId: number; name: string } | null>(null);
  const [confirmVolumeTarget, setConfirmVolumeTarget] = useState<{ volumeId: number; name: string } | null>(null);
  const [dismissTarget, setDismissTarget] = useState<{ id: number; name: string } | null>(null);

  const fetchDrifts = useCallback(async () => {
    setLoading(true);
    try {
      const res = await api.getAdminDrifts({
        host_id: hostFilter ? parseInt(hostFilter, 10) : null,
        kind: kindFilter || null,
        severity: severityFilter || null,
        status: statusFilter,
        vm_id: vmFilter ? parseInt(vmFilter, 10) : null,
        per_page: 50,
      });
      setItems(res.data);
      setMeta(res.meta);
    } catch (err: unknown) {
      toast.error(err instanceof ApiError ? err.message : t("drift.toast.loadError"));
    } finally {
      setLoading(false);
    }
  }, [hostFilter, kindFilter, severityFilter, statusFilter, vmFilter, t, toast]);

  useEffect(() => {
    const timer = setTimeout(() => {
      void fetchDrifts();
    }, 0);
    return () => clearTimeout(timer);
  }, [fetchDrifts, driftSyncVersion]);

  const hasDeletingVm = items.some(
    (d) => d.resolved_at === null && d.virtual_machine?.status?.toLowerCase() === "deleting"
  );

  // Fallback poll only while a VM shown in this list is actively deleting
  useEffect(() => {
    if (!hasDeletingVm) return;
    const intervalId = setInterval(() => {
      void Promise.all([fetchDrifts(), refreshDriftBadge(), loadData()]);
    }, 2500);
    return () => clearInterval(intervalId);
  }, [hasDeletingVm, fetchDrifts, refreshDriftBadge, loadData]);

  const warningCount = items.filter((d) => d.resolved_at === null && d.severity === "warning").length;
  const infoCount = items.filter((d) => d.resolved_at === null && d.severity === "info").length;

  const handleRecheck = async (drift: DriftReportItem) => {
    setBusyId(drift.id);
    try {
      const res = await api.recheckDrift(drift.id);
      if (res.outcome === "host_unreachable" || res.outcome === "hypervisor_error") {
        toast.info(res.message);
      } else {
        toast.success(res.message);
      }
      await Promise.all([
        fetchDrifts(),
        refreshDriftBadge(),
        res.outcome === "deletion_confirmed" ? loadData() : Promise.resolve(),
      ]);
    } catch (err: unknown) {
      toast.error(err instanceof ApiError ? err.message : t("drift.toast.recheckError"));
    } finally {
      setBusyId(null);
    }
  };

  const handleSyncState = async (drift: DriftReportItem) => {
    setBusyId(drift.id);
    try {
      const res = await api.syncDriftState(drift.id);
      toast.success(res.message || t("drift.toast.syncSuccess"));
      await Promise.all([fetchDrifts(), refreshDriftBadge(), loadData()]);
    } catch (err: unknown) {
      toast.error(err instanceof ApiError ? err.message : t("drift.toast.syncError"));
    } finally {
      setBusyId(null);
    }
  };

  const handleRetryDelete = (drift: DriftReportItem) => {
    if (!drift.virtual_machine) return;
    const vmId = drift.virtual_machine.id;
    requestConfirm({
      title: t("drift.modal.delete.title"),
      message: t("drift.modal.delete.message").replace("{name}", drift.instance_name),
      variant: "danger",
      confirmText: t("drift.modal.delete.submit"),
      onConfirm: async () => {
        setBusyId(drift.id);
        try {
          await api.vmAction(vmId, "delete", true);
          toast.info(t("drift.toast.retryDeleteSuccess"));
          await Promise.all([fetchDrifts(), refreshDriftBadge(), loadData()]);
        } catch (err: unknown) {
          toast.error(err instanceof ApiError ? err.message : t("drift.toast.retryDeleteError"));
        } finally {
          setBusyId(null);
        }
      },
    });
  };

  const handleConfirmDeletion = async (vmId: number, reason: string) => {
    try {
      await api.confirmVmDeletion(vmId, { confirm_instance_absent: true, reason });
      toast.success(t("drift.toast.confirmDeletionSuccess"));
      await Promise.all([fetchDrifts(), refreshDriftBadge(), loadData()]);
    } catch (err: unknown) {
      toast.error(err instanceof ApiError ? err.message : t("drift.toast.confirmDeletionError"));
      throw err;
    }
  };

  const handleConfirmVolumeDeletion = async (volumeId: number, reason: string) => {
    try {
      await volumesApi.confirmVolumeDeletion(volumeId, { confirm_volume_absent: true, reason });
      toast.success(t("drift.toast.confirmVolumeDeletionSuccess"));
      await Promise.all([fetchDrifts(), refreshDriftBadge(), loadData()]);
    } catch (err: unknown) {
      toast.error(err instanceof ApiError ? err.message : t("drift.toast.confirmVolumeDeletionError"));
      throw err;
    }
  };

  const handleDismiss = async (driftId: number, reason: string) => {
    try {
      await api.resolveDrift(driftId, reason);
      toast.success(t("drift.toast.dismissSuccess"));
      await Promise.all([fetchDrifts(), refreshDriftBadge()]);
    } catch (err: unknown) {
      toast.error(err instanceof ApiError ? err.message : t("drift.toast.dismissError"));
      throw err;
    }
  };

  const copyCommand = async (cmd: string) => {
    try {
      await navigator.clipboard.writeText(cmd);
      toast.success(t("drift.action.copied"));
    } catch {
      // Clipboard fallback ignored
    }
  };

  const getSeverityBadge = (severity: DriftSeverity) => {
    if (severity === "critical") {
      return (
        <span className="inline-flex items-center space-x-1 px-2 py-0.5 rounded-full text-[11px] font-bold bg-red-500/15 text-red-700 dark:text-red-300 border border-red-500/30">
          <ShieldAlert className="w-3 h-3" />
          <span>{t("drift.severity.critical")}</span>
        </span>
      );
    }
    if (severity === "warning") {
      return (
        <span className="inline-flex items-center space-x-1 px-2 py-0.5 rounded-full text-[11px] font-bold bg-amber-500/15 text-amber-700 dark:text-amber-300 border border-amber-500/30">
          <AlertTriangle className="w-3 h-3" />
          <span>{t("drift.severity.warning")}</span>
        </span>
      );
    }
    return (
      <span className="inline-flex items-center space-x-1 px-2 py-0.5 rounded-full text-[11px] font-bold bg-blue-500/15 text-blue-700 dark:text-blue-300 border border-blue-500/30">
        <Info className="w-3 h-3" />
        <span>{t("drift.severity.info")}</span>
      </span>
    );
  };

  const getKindLabel = (kind: string): string => {
    const key = `drift.kind.${kind}` as Parameters<typeof t>[0];
    return t(key);
  };

  const getKindDesc = (kind: string): string => {
    const key = `drift.desc.${kind}` as Parameters<typeof t>[0];
    return t(key);
  };

  const getKindCheck = (kind: string): string => {
    const key = `drift.check.${kind}` as Parameters<typeof t>[0];
    return t(key);
  };

  return (
    <div className="space-y-6">
      <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
          <h1 className="text-xl font-extrabold tracking-tight text-gray-900 dark:text-white flex items-center space-x-2">
            <ShieldAlert className="w-6 h-6 text-purple-500" />
            <span>{t("drift.title")}</span>
          </h1>
          <p className="text-xs text-gray-500 dark:text-gray-400 mt-1">{t("drift.subtitle")}</p>
        </div>

        <button
          type="button"
          onClick={() => void Promise.all([fetchDrifts(), refreshDriftBadge()])}
          disabled={loading}
          className="inline-flex items-center space-x-1.5 px-3.5 py-2 rounded-xl text-xs font-semibold bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-800 text-gray-700 dark:text-gray-200 hover:bg-gray-50 dark:hover:bg-gray-800 transition"
        >
          <RefreshCw className={`w-3.5 h-3.5 ${loading ? "animate-spin" : ""}`} />
          <span>{t("drift.filter.refresh")}</span>
        </button>
      </div>

      {/* Summary Pills */}
      <div className="grid grid-cols-2 sm:grid-cols-4 gap-3">
        <div className="p-3.5 rounded-2xl bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-800">
          <div className="text-[11px] font-semibold text-gray-500 dark:text-gray-400">{t("drift.summary.unresolved")}</div>
          <div className="text-2xl font-extrabold font-mono text-gray-900 dark:text-white mt-0.5">{meta.unresolved_count}</div>
        </div>
        <div className="p-3.5 rounded-2xl bg-white dark:bg-gray-900 border border-red-200 dark:border-red-900/40">
          <div className="text-[11px] font-semibold text-red-600 dark:text-red-400">{t("drift.summary.critical")}</div>
          <div className="text-2xl font-extrabold font-mono text-red-600 dark:text-red-400 mt-0.5">{meta.critical_count}</div>
        </div>
        <div className="p-3.5 rounded-2xl bg-white dark:bg-gray-900 border border-amber-200 dark:border-amber-900/40">
          <div className="text-[11px] font-semibold text-amber-600 dark:text-amber-400">{t("drift.summary.warning")}</div>
          <div className="text-2xl font-extrabold font-mono text-amber-600 dark:text-amber-400 mt-0.5">{warningCount}</div>
        </div>
        <div className="p-3.5 rounded-2xl bg-white dark:bg-gray-900 border border-blue-200 dark:border-blue-900/40">
          <div className="text-[11px] font-semibold text-blue-600 dark:text-blue-400">{t("drift.summary.info")}</div>
          <div className="text-2xl font-extrabold font-mono text-blue-600 dark:text-blue-400 mt-0.5">{infoCount}</div>
        </div>
      </div>

      {/* Filters */}
      <div className="flex flex-wrap items-center gap-2.5 p-3 rounded-2xl bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-800">
        <select
          value={hostFilter}
          onChange={(e) => setHostFilter(e.target.value)}
          className="rounded-xl border border-gray-200 dark:border-gray-700 bg-gray-50 dark:bg-gray-950 px-3 py-1.5 text-xs text-gray-800 dark:text-gray-200"
        >
          <option value="">{t("drift.filter.allHosts")}</option>
          {hosts.map((h) => (
            <option key={h.id} value={String(h.id)}>
              {h.name}
            </option>
          ))}
        </select>

        <select
          value={kindFilter}
          onChange={(e) => setKindFilter(e.target.value)}
          className="rounded-xl border border-gray-200 dark:border-gray-700 bg-gray-50 dark:bg-gray-950 px-3 py-1.5 text-xs text-gray-800 dark:text-gray-200"
        >
          <option value="">{t("drift.filter.allKinds")}</option>
          {DRIFT_KINDS.map((k) => (
            <option key={k} value={k}>
              {getKindLabel(k)}
            </option>
          ))}
        </select>

        <select
          value={severityFilter}
          onChange={(e) => setSeverityFilter(e.target.value as DriftSeverity | "")}
          className="rounded-xl border border-gray-200 dark:border-gray-700 bg-gray-50 dark:bg-gray-950 px-3 py-1.5 text-xs text-gray-800 dark:text-gray-200"
        >
          <option value="">{t("drift.filter.allSeverities")}</option>
          <option value="critical">{t("drift.severity.critical")}</option>
          <option value="warning">{t("drift.severity.warning")}</option>
          <option value="info">{t("drift.severity.info")}</option>
        </select>

        <select
          value={statusFilter}
          onChange={(e) => setStatusFilter(e.target.value as "unresolved" | "resolved" | "all")}
          className="rounded-xl border border-gray-200 dark:border-gray-700 bg-gray-50 dark:bg-gray-950 px-3 py-1.5 text-xs text-gray-800 dark:text-gray-200"
        >
          <option value="unresolved">{t("drift.filter.statusUnresolved")}</option>
          <option value="resolved">{t("drift.filter.statusResolved")}</option>
          <option value="all">{t("drift.filter.statusAll")}</option>
        </select>

        {vmFilter && (
          <button
            type="button"
            onClick={() => setVmFilter("")}
            className="inline-flex items-center space-x-1 px-2.5 py-1 rounded-full text-xs font-semibold bg-purple-500/10 text-purple-700 dark:text-purple-300 border border-purple-500/20"
          >
            <span>{t("drift.filter.vmChip").replace("{id}", vmFilter)}</span>
            <X className="w-3 h-3" />
          </button>
        )}
      </div>

      {/* Drift List */}
      {loading && items.length === 0 ? (
        <div className="flex items-center justify-center py-16 text-gray-400">
          <Loader2 className="w-6 h-6 animate-spin" />
        </div>
      ) : items.length === 0 ? (
        <div className="p-12 text-center rounded-2xl bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-800">
          <CheckCircle2 className="w-10 h-10 text-emerald-500 mx-auto mb-3" />
          <h3 className="text-sm font-bold text-gray-900 dark:text-white">{t("drift.empty.title")}</h3>
          <p className="text-xs text-gray-500 dark:text-gray-400 mt-1">{t("drift.empty.description")}</p>
        </div>
      ) : (
        <div className="space-y-4">
          {items.map((drift) => {
            const primaryAction = resolvePrimaryDriftAction(drift);
            const isBusy = busyId === drift.id;
            const isOpen = drift.resolved_at === null;
            const cliCommand =
              drift.kind === "missing_in_db"
                ? formatMissingInDbCliCommand(drift.incus_project, drift.instance_name)
                : null;
            const lastRecheckedAt =
              typeof drift.details?.last_rechecked_at === "string"
                ? drift.details.last_rechecked_at
                : null;

            return (
              <div
                key={drift.id}
                className="p-5 rounded-2xl bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-800 shadow-sm space-y-3"
              >
                <div className="flex flex-wrap items-center justify-between gap-2">
                  <div className="flex flex-wrap items-center gap-2">
                    {getSeverityBadge(drift.severity)}
                    <span className="px-2 py-0.5 rounded-full text-[11px] font-semibold bg-gray-100 dark:bg-gray-800 text-gray-700 dark:text-gray-300">
                      {getKindLabel(drift.kind)}
                    </span>
                    <span className="font-mono text-xs font-bold text-gray-900 dark:text-white">
                      {drift.instance_name}
                    </span>
                    {drift.virtual_machine?.status?.toLowerCase() === "deleting" && (
                      <span className="inline-flex items-center space-x-1 px-2 py-0.5 rounded-full text-[10px] font-bold bg-amber-500/15 text-amber-700 dark:text-amber-300 border border-amber-500/30">
                        <Loader2 className="w-2.5 h-2.5 animate-spin" />
                        <span>{t("drift.status.deleting")}</span>
                      </span>
                    )}
                    <span className="text-[11px] font-mono text-gray-500 dark:text-gray-400">
                      {t("drift.label.project")}: {drift.incus_project}
                    </span>
                  </div>

                  {drift.host && (
                    <div className="flex items-center gap-1.5 text-xs text-gray-600 dark:text-gray-300">
                      <span className="font-semibold">{t("drift.label.host")}:</span>
                      <span className="font-mono">{drift.host.name}</span>
                      <span
                        className={`px-2 py-0.5 rounded-full text-[10px] font-bold uppercase ${
                          drift.host.status.toLowerCase() === "ok"
                            ? "bg-emerald-500/10 text-emerald-700 dark:text-emerald-300"
                            : "bg-red-500/10 text-red-700 dark:text-red-300"
                        }`}
                      >
                        {drift.host.status}
                      </span>
                    </div>
                  )}
                </div>

                <p className="text-xs text-gray-700 dark:text-gray-300 leading-relaxed">
                  {getKindDesc(drift.kind)}
                </p>

                <div className="text-xs text-gray-600 dark:text-gray-400 bg-gray-50 dark:bg-gray-950/60 border border-gray-200 dark:border-gray-800 rounded-xl p-3 space-y-1">
                  <div>
                    <span className="font-semibold text-gray-800 dark:text-gray-200">
                      {t("drift.label.whatToCheck")}:{" "}
                    </span>
                    {getKindCheck(drift.kind)}
                  </div>
                  {(drift.expected_state || drift.actual_state) && (
                    <div className="font-mono text-[11px] pt-1 flex flex-wrap gap-4">
                      {drift.expected_state && (
                        <span>
                          {t("drift.label.expected")}: <strong>{drift.expected_state}</strong>
                        </span>
                      )}
                      {drift.actual_state && (
                        <span>
                          {t("drift.label.actual")}: <strong>{drift.actual_state}</strong>
                        </span>
                      )}
                    </div>
                  )}
                  {drift.virtual_machine?.resources_held && (
                    <div className="pt-1 text-[11px] font-semibold text-red-600 dark:text-red-400">
                      {t("drift.label.heldResources")}: {formatHeldResourcesSummary(drift.virtual_machine)}
                    </div>
                  )}
                  {drift.storage_volume?.resources_held && (
                    <div className="pt-1 text-[11px] font-semibold text-red-600 dark:text-red-400">
                      {t("drift.label.heldResources")}: {formatHeldVolumeSummary(drift.storage_volume)}
                    </div>
                  )}
                  {lastRecheckedAt && (
                    <div className="pt-1 text-[10px] text-gray-400">
                      {t("drift.label.lastRechecked")}: {new Date(lastRecheckedAt).toLocaleString()}
                    </div>
                  )}
                  {drift.resolved_at && (
                    <div className="pt-1 text-[10px] text-emerald-600 dark:text-emerald-400">
                      {t("drift.label.resolvedAt")}: {new Date(drift.resolved_at).toLocaleString()}
                    </div>
                  )}
                </div>

                {cliCommand && isOpen && (
                  <div className="flex items-center justify-between gap-2 px-3 py-2 rounded-xl bg-gray-900 text-gray-100 font-mono text-[11px]">
                    <span className="truncate">{cliCommand}</span>
                    <button
                      type="button"
                      onClick={() => void copyCommand(cliCommand)}
                      className="inline-flex items-center space-x-1 px-2 py-1 rounded-lg bg-gray-800 hover:bg-gray-700 text-gray-200 shrink-0 transition"
                    >
                      <Copy className="w-3 h-3" />
                      <span>{t("drift.action.copyCli")}</span>
                    </button>
                  </div>
                )}

                {isOpen && (
                  <div className="flex flex-wrap items-center gap-2 pt-1">
                    <button
                      type="button"
                      disabled={isBusy}
                      onClick={() => void handleRecheck(drift)}
                      className="inline-flex items-center space-x-1.5 px-3 py-1.5 rounded-xl text-xs font-semibold bg-blue-600 hover:bg-blue-700 text-white disabled:opacity-50 transition"
                    >
                      {isBusy ? <Loader2 className="w-3.5 h-3.5 animate-spin" /> : <RefreshCw className="w-3.5 h-3.5" />}
                      <span>{t("drift.action.recheck")}</span>
                    </button>

                    {primaryAction === "retry_delete" && (
                      <button
                        type="button"
                        disabled={isBusy}
                        onClick={() => void handleRetryDelete(drift)}
                        className="inline-flex items-center space-x-1.5 px-3 py-1.5 rounded-xl text-xs font-semibold bg-amber-600 hover:bg-amber-700 text-white disabled:opacity-50 transition"
                      >
                        <Trash2 className="w-3.5 h-3.5" />
                        <span>{t("drift.action.retryDelete")}</span>
                      </button>
                    )}

                    {(primaryAction === "confirm_absence" ||
                      ((drift.kind === "orphan_instance" || drift.kind === "cleanup_failed") &&
                        drift.virtual_machine?.resources_held)) &&
                      drift.virtual_machine && (
                        <button
                          type="button"
                          disabled={isBusy}
                          onClick={() =>
                            setConfirmTarget({
                              vmId: drift.virtual_machine!.id,
                              name: drift.instance_name,
                            })
                          }
                          className="inline-flex items-center space-x-1.5 px-3 py-1.5 rounded-xl text-xs font-semibold bg-red-600 hover:bg-red-700 text-white disabled:opacity-50 transition"
                        >
                          <AlertTriangle className="w-3.5 h-3.5" />
                          <span>{t("drift.action.confirmAbsence")}</span>
                        </button>
                      )}

                    {(primaryAction === "confirm_volume_absence" ||
                      ((drift.kind === "orphan_volume" || drift.kind === "volume_missing_on_host") &&
                        drift.storage_volume?.resources_held)) &&
                      drift.storage_volume && (
                        <button
                          type="button"
                          disabled={isBusy}
                          onClick={() =>
                            setConfirmVolumeTarget({
                              volumeId: drift.storage_volume!.id,
                              name: drift.storage_volume!.label,
                            })
                          }
                          className="inline-flex items-center space-x-1.5 px-3 py-1.5 rounded-xl text-xs font-semibold bg-red-600 hover:bg-red-700 text-white disabled:opacity-50 transition"
                        >
                          <AlertTriangle className="w-3.5 h-3.5" />
                          <span>{t("drift.action.confirmVolumeAbsence")}</span>
                        </button>
                      )}

                    {primaryAction === "delete_vm" && (
                      <button
                        type="button"
                        disabled={isBusy}
                        onClick={() => void handleRetryDelete(drift)}
                        className="inline-flex items-center space-x-1.5 px-3 py-1.5 rounded-xl text-xs font-semibold bg-red-600 hover:bg-red-700 text-white disabled:opacity-50 transition"
                      >
                        <Trash2 className="w-3.5 h-3.5" />
                        <span>{t("drift.action.deleteVm")}</span>
                      </button>
                    )}

                    {primaryAction === "sync_state" && (
                      <button
                        type="button"
                        disabled={isBusy}
                        onClick={() => void handleSyncState(drift)}
                        className="inline-flex items-center space-x-1.5 px-3 py-1.5 rounded-xl text-xs font-semibold bg-emerald-600 hover:bg-emerald-700 text-white disabled:opacity-50 transition"
                      >
                        <RefreshCw className="w-3.5 h-3.5" />
                        <span>{t("drift.action.syncState")}</span>
                      </button>
                    )}

                    {primaryAction === "open_plan_reconciliation" && (
                      <button
                        type="button"
                        onClick={() => router.push("/admin/plans")}
                        className="inline-flex items-center space-x-1.5 px-3 py-1.5 rounded-xl text-xs font-semibold bg-indigo-600 hover:bg-indigo-700 text-white transition"
                      >
                        <span>{t("drift.action.openPlanReconciliation")}</span>
                      </button>
                    )}

                    <button
                      type="button"
                      disabled={isBusy || !drift.can_manual_resolve}
                      title={!drift.can_manual_resolve ? t("drift.action.dismissDisabledHeld") : undefined}
                      onClick={() => setDismissTarget({ id: drift.id, name: drift.instance_name })}
                      className="inline-flex items-center space-x-1.5 px-3 py-1.5 rounded-xl text-xs font-semibold border border-gray-300 dark:border-gray-700 text-gray-700 dark:text-gray-300 hover:bg-gray-100 dark:hover:bg-gray-800 disabled:opacity-50 disabled:cursor-not-allowed transition"
                    >
                      <span>{t("drift.action.dismissManually")}</span>
                    </button>
                  </div>
                )}
              </div>
            );
          })}
        </div>
      )}

      {confirmTarget && (
        <ConfirmDeletionModal
          isOpen
          vmId={confirmTarget.vmId}
          instanceName={confirmTarget.name}
          onClose={() => setConfirmTarget(null)}
          onConfirm={handleConfirmDeletion}
        />
      )}

      {confirmVolumeTarget && (
        <ConfirmVolumeDeletionModal
          isOpen
          volumeId={confirmVolumeTarget.volumeId}
          volumeName={confirmVolumeTarget.name}
          onClose={() => setConfirmVolumeTarget(null)}
          onConfirm={handleConfirmVolumeDeletion}
        />
      )}

      {dismissTarget && (
        <ManualResolveDriftModal
          isOpen
          driftId={dismissTarget.id}
          instanceName={dismissTarget.name}
          onClose={() => setDismissTarget(null)}
          onConfirm={handleDismiss}
        />
      )}
    </div>
  );
}
