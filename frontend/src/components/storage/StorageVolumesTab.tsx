"use client";

import React, { useEffect, useMemo, useState } from "react";
import {
  AlertCircle,
  AlertTriangle,
  HardDrive,
  Link2,
  Loader2,
  Maximize2,
  Plus,
  RefreshCw,
  Search,
  Server,
  ShieldAlert,
  Trash2,
  Unlink,
  User as UserIcon,
  X,
} from "lucide-react";
import {
  storagePoolsApi,
  volumesApi,
  type HostStoragePool,
  type StorageVolume,
  type TenantHost,
  type VirtualMachine,
} from "@/lib/api";
import { extractPaginationMeta } from "@/lib/api/client";
import { useI18n } from "@/lib/i18n/I18nContext";
import { useToast } from "@/lib/toast/ToastContext";
import { useConfirmDialog } from "@/lib/hooks/useConfirmDialog";
import { useModalEscape } from "@/lib/hooks/useModalEscape";
import { ConfirmModal } from "@/components/ui/ConfirmModal";
import { PaginationBar } from "@/components/ui/PaginationBar";
import { SearchableUserSelect } from "@/components/ui/SearchableUserSelect";
import { RowActions } from "@/components/ui/rowActions/RowActions";
import { type RowAction } from "@/components/ui/rowActions/types";
import {
  StickyActionsTd,
  StickyActionsTh,
} from "@/components/ui/rowActions/StickyActionsCell";
import { CreateVolumeModal } from "./CreateVolumeModal";
import { AttachVolumeModal } from "./AttachVolumeModal";
import { ResizeVolumeModal } from "./ResizeVolumeModal";
import { useStorageVolumes } from "./useStorageVolumes";

interface StorageVolumesTabProps {
  isAdmin?: boolean;
  userId?: number;
  hosts: TenantHost[];
  vms: VirtualMachine[];
  canCreate?: boolean;
}

const UNATTACHED_FILTER = "__unattached__";

function ConfirmAbsenceModal({
  volume,
  onClose,
  onConfirmed,
}: {
  volume: StorageVolume;
  onClose: () => void;
  onConfirmed: () => void;
}) {
  const { t } = useI18n();
  const { toast } = useToast();
  const [reason, setReason] = useState("");
  const [submitting, setSubmitting] = useState(false);
  const [error, setError] = useState<string | null>(null);

  useModalEscape(onClose, !submitting);

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    const trimmed = reason.trim();
    if (trimmed.length < 5) {
      setError(t("storage.volumes.confirmDeletion.reasonLabel"));
      return;
    }

    setError(null);
    setSubmitting(true);
    try {
      await volumesApi.confirmVolumeDeletion(volume.id, {
        confirm_volume_absent: true,
        reason: trimmed,
      });
      toast.success(t("storage.volumes.toast.deletionConfirmed"));
      onConfirmed();
      onClose();
    } catch (err: unknown) {
      const msg =
        err instanceof Error ? err.message : t("storage.volumes.toast.error");
      setError(msg);
      toast.error(msg);
    } finally {
      setSubmitting(false);
    }
  };

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/60 backdrop-blur-sm animate-fadeIn">
      <div className="relative w-full max-w-lg rounded-3xl bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-800 shadow-2xl p-6 space-y-5">
        <div className="flex items-start justify-between gap-3">
          <div className="flex items-center gap-3">
            <div className="p-2.5 rounded-2xl bg-red-500/10 text-red-600 dark:text-red-400">
              <ShieldAlert className="w-5 h-5" />
            </div>
            <h3 className="text-base font-bold text-gray-900 dark:text-white">
              {t("storage.volumes.confirmDeletion.title")}
            </h3>
          </div>
          <button
            type="button"
            onClick={onClose}
            disabled={submitting}
            className="p-1.5 rounded-xl text-gray-400 hover:text-gray-600 dark:hover:text-gray-200 hover:bg-gray-100 dark:hover:bg-gray-800 transition"
          >
            <X className="w-4 h-4" />
          </button>
        </div>

        <p className="text-xs text-gray-600 dark:text-gray-300 leading-relaxed">
          {t("storage.volumes.confirmDeletion.description").replace(
            "{label}",
            volume.label
          )}
        </p>

        {error && (
          <div className="p-3 rounded-xl bg-red-500/10 border border-red-500/20 text-xs text-red-600 dark:text-red-400">
            {error}
          </div>
        )}

        <form onSubmit={handleSubmit} className="space-y-4">
          <div>
            <label className="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1.5">
              {t("storage.volumes.confirmDeletion.reasonLabel")}
            </label>
            <textarea
              required
              minLength={5}
              maxLength={500}
              rows={3}
              value={reason}
              onChange={(e) => setReason(e.target.value)}
              placeholder={t("storage.volumes.confirmDeletion.reasonPlaceholder")}
              className="w-full px-3 py-2 rounded-xl bg-gray-50 dark:bg-gray-800/60 border border-gray-200 dark:border-gray-700 text-xs text-gray-900 dark:text-white placeholder-gray-400 focus:outline-none focus:ring-2 focus:ring-red-500/30 focus:border-red-500 transition resize-none"
            />
          </div>

          <div className="flex items-center justify-end gap-2.5 pt-2">
            <button
              type="button"
              onClick={onClose}
              disabled={submitting}
              className="px-4 py-2 rounded-xl border border-gray-200 dark:border-gray-700 text-xs font-semibold text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-800 transition"
            >
              {t("cancel")}
            </button>
            <button
              type="submit"
              disabled={submitting || reason.trim().length < 5}
              className="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-red-600 hover:bg-red-500 text-white text-xs font-semibold shadow-sm transition disabled:opacity-50"
            >
              {submitting && <Loader2 className="w-3.5 h-3.5 animate-spin" />}
              <span>{t("storage.volumes.confirmDeletion.submit")}</span>
            </button>
          </div>
        </form>
      </div>
    </div>
  );
}

export function StorageVolumesTab({
  isAdmin = false,
  userId,
  hosts,
  vms,
  canCreate = true,
}: StorageVolumesTabProps) {
  const { t } = useI18n();
  const { toast } = useToast();
  const { confirmDialog, requestConfirm, closeConfirmDialog } =
    useConfirmDialog();

  // Pagination
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(10);

  // Filters
  const [searchInput, setSearchInput] = useState("");
  const [debouncedSearch, setDebouncedSearch] = useState("");
  const [selectedUserId, setSelectedUserId] = useState("");
  const [selectedHostId, setSelectedHostId] = useState("");
  const [selectedPoolId, setSelectedPoolId] = useState("");
  const [selectedStatus, setSelectedStatus] = useState("");
  const [selectedType, setSelectedType] = useState("");
  const [selectedAttachment, setSelectedAttachment] = useState("");
  const [selectedVmFilter, setSelectedVmFilter] = useState("");

  // Admin pools for selected host
  const [hostPools, setHostPools] = useState<HostStoragePool[]>([]);
  const [loadingPools, setLoadingPools] = useState(false);

  // Modals
  const [createOpen, setCreateOpen] = useState(false);
  const [attachTarget, setAttachTarget] = useState<StorageVolume | null>(null);
  const [resizeTarget, setResizeTarget] = useState<StorageVolume | null>(null);
  const [confirmAbsenceTarget, setConfirmAbsenceTarget] =
    useState<StorageVolume | null>(null);
  const [refreshing, setRefreshing] = useState(false);

  useEffect(() => {
    const timer = window.setTimeout(() => {
      setDebouncedSearch(searchInput.trim());
      setPage(1);
    }, 300);
    return () => window.clearTimeout(timer);
  }, [searchInput]);

  useEffect(() => {
    if (!isAdmin || !selectedHostId) {
      return;
    }
    let cancelled = false;
    const hostIdNum = parseInt(selectedHostId, 10);
    if (Number.isNaN(hostIdNum) || hostIdNum <= 0) {
      return;
    }

    storagePoolsApi
      .adminGetHostStoragePools(hostIdNum)
      .then((res) => {
        if (!cancelled) {
          setHostPools(res.data);
        }
      })
      .catch(() => {
        if (!cancelled) {
          setHostPools([]);
        }
      })
      .finally(() => {
        if (!cancelled) {
          setLoadingPools(false);
        }
      });

    return () => {
      cancelled = true;
    };
  }, [isAdmin, selectedHostId]);

  const parsedFilterUserId = useMemo(() => {
    if (!isAdmin || !selectedUserId) return undefined;
    const parsed = parseInt(selectedUserId, 10);
    return Number.isNaN(parsed) || parsed <= 0 ? undefined : parsed;
  }, [isAdmin, selectedUserId]);

  const parsedHostId = useMemo(() => {
    if (!isAdmin || !selectedHostId) return undefined;
    const parsed = parseInt(selectedHostId, 10);
    return Number.isNaN(parsed) || parsed <= 0 ? undefined : parsed;
  }, [isAdmin, selectedHostId]);

  const parsedPoolId = useMemo(() => {
    if (!isAdmin || !selectedPoolId) return undefined;
    const parsed = parseInt(selectedPoolId, 10);
    return Number.isNaN(parsed) || parsed <= 0 ? undefined : parsed;
  }, [isAdmin, selectedPoolId]);

  const attachmentState = useMemo<"attached" | "unattached" | undefined>(() => {
    if (isAdmin) {
      return selectedAttachment === "attached" ||
        selectedAttachment === "unattached"
        ? selectedAttachment
        : undefined;
    }
    return selectedVmFilter === UNATTACHED_FILTER ? "unattached" : undefined;
  }, [isAdmin, selectedAttachment, selectedVmFilter]);

  const virtualMachineId = useMemo(() => {
    if (isAdmin || !selectedVmFilter || selectedVmFilter === UNATTACHED_FILTER) {
      return undefined;
    }
    const parsed = parseInt(selectedVmFilter, 10);
    return Number.isNaN(parsed) || parsed <= 0 ? undefined : parsed;
  }, [isAdmin, selectedVmFilter]);

  const { volumes, meta, loading, refetch } = useStorageVolumes({
    isAdmin,
    userId,
    filterUserId: parsedFilterUserId,
    hostId: parsedHostId,
    hostStoragePoolId: parsedPoolId,
    virtualMachineId,
    status: selectedStatus || undefined,
    contentType: selectedType || undefined,
    attachmentState,
    search: debouncedSearch || undefined,
    page,
    perPage,
  });

  const paginationMeta = useMemo(() => {
    if (!meta) {
      return {
        currentPage: page,
        lastPage: 1,
        perPage,
        total: volumes.length,
      };
    }
    return extractPaginationMeta({ meta }, perPage);
  }, [meta, page, perPage, volumes.length]);

  const hasActiveFilters = Boolean(
    searchInput.trim() ||
      selectedUserId ||
      selectedHostId ||
      selectedPoolId ||
      selectedStatus ||
      selectedType ||
      selectedAttachment ||
      selectedVmFilter
  );

  const handleClearFilters = () => {
    setSearchInput("");
    setDebouncedSearch("");
    setSelectedUserId("");
    setSelectedHostId("");
    setSelectedPoolId("");
    setHostPools([]);
    setLoadingPools(false);
    setSelectedStatus("");
    setSelectedType("");
    setSelectedAttachment("");
    setSelectedVmFilter("");
    setPage(1);
  };

  const handleHostChange = (val: string) => {
    setSelectedHostId(val);
    setSelectedPoolId("");
    setHostPools([]);
    setLoadingPools(Boolean(val));
    setPage(1);
  };

  const handleRefresh = async () => {
    setRefreshing(true);
    try {
      await refetch();
    } finally {
      setRefreshing(false);
    }
  };

  const vmStatusMap = useMemo(
    () => new Map(vms.map((vm) => [vm.id, vm.status])),
    [vms]
  );

  const vmLockedMap = useMemo(
    () => new Map(vms.map((vm) => [vm.id, Boolean(vm.is_suspended)])),
    [vms]
  );

  const handleDetach = (volume: StorageVolume) => {
    requestConfirm({
      title: t("storage.volumes.confirm.detachTitle"),
      message: t("storage.volumes.confirm.detachMessage").replace(
        "{label}",
        volume.label
      ),
      variant: "warning",
      onConfirm: async () => {
        try {
          await volumesApi.detachVolume(volume.id);
          toast.success(t("storage.volumes.toast.detached"));
          void refetch();
        } catch (err: unknown) {
          toast.error(
            err instanceof Error ? err.message : t("storage.volumes.toast.error")
          );
        }
      },
    });
  };

  const handleDelete = (volume: StorageVolume) => {
    requestConfirm({
      title: t("storage.volumes.confirm.deleteTitle"),
      message: t("storage.volumes.confirm.deleteMessage").replace(
        "{label}",
        volume.label
      ),
      variant: "danger",
      onConfirm: async () => {
        try {
          await volumesApi.deleteVolume(volume.id);
          toast.success(t("storage.volumes.toast.deleted"));
          void refetch();
        } catch (err: unknown) {
          toast.error(
            err instanceof Error ? err.message : t("storage.volumes.toast.error")
          );
        }
      },
    });
  };

  const renderStatusBadge = (volume: StorageVolume) => {
    switch (volume.status) {
      case "available":
        return (
          <span className="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-emerald-500/10 text-emerald-600 dark:text-emerald-400 border border-emerald-500/20">
            <span className="w-1.5 h-1.5 rounded-full bg-emerald-500 mr-1.5" />
            {t("storage.volumes.status.available")}
          </span>
        );
      case "creating":
        return (
          <span className="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-amber-500/10 text-amber-600 dark:text-amber-400 border border-amber-500/20">
            <Loader2 className="w-3 h-3 mr-1.5 animate-spin" />
            {t("storage.volumes.status.creating")}
          </span>
        );
      case "resizing":
        return (
          <span className="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-indigo-500/10 text-indigo-600 dark:text-indigo-400 border border-indigo-500/20">
            <Loader2 className="w-3 h-3 mr-1.5 animate-spin" />
            {t("storage.volumes.status.resizing")}
          </span>
        );
      case "deleting":
        return (
          <span className="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-red-500/10 text-red-600 dark:text-red-400 border border-red-500/20">
            <Loader2 className="w-3 h-3 mr-1.5 animate-spin" />
            {t("storage.volumes.status.deleting")}
          </span>
        );
      case "failed":
        return (
          <span
            title={volume.error || undefined}
            className="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-red-500/10 text-red-600 dark:text-red-400 border border-red-500/20 cursor-help"
          >
            <AlertCircle className="w-3 h-3 mr-1.5" />
            {t("storage.volumes.status.failed")}
          </span>
        );
      default:
        return (
          <span className="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-gray-100 dark:bg-gray-800 text-gray-600 dark:text-gray-400">
            {volume.status}
          </span>
        );
    }
  };

  const renderTypeBadge = (contentType: StorageVolume["content_type"]) => {
    if (contentType === "block") {
      return (
        <span className="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-medium bg-indigo-500/10 text-indigo-600 dark:text-indigo-400 border border-indigo-500/20">
          Block
        </span>
      );
    }
    return (
      <span className="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-medium bg-cyan-500/10 text-cyan-700 dark:text-cyan-400 border border-cyan-500/20">
        Filesystem
      </span>
    );
  };

  const selectClass =
    "w-full px-3 py-2 rounded-2xl bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-800 text-xs text-gray-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-blue-500/20 focus:border-blue-500 transition disabled:opacity-50 disabled:cursor-not-allowed";

  const showFiltersAndTable =
    isAdmin || canCreate || loading || hasActiveFilters || volumes.length > 0;

  return (
    <div className="space-y-6">
      {/* Header Card */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4 p-5 rounded-3xl bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-800 shadow-sm">
        <div>
          <h2 className="text-lg font-bold text-gray-900 dark:text-white tracking-tight flex items-center space-x-2">
            <HardDrive className="w-5 h-5 text-blue-600 dark:text-blue-400" />
            <span>{t("storage.volumes.title")}</span>
          </h2>
          <p className="text-xs text-gray-500 dark:text-gray-400 mt-0.5">
            {t("storage.volumes.subtitle")}
          </p>
        </div>

        <div className="flex flex-wrap items-center gap-2.5">
          <div className="flex items-center space-x-2 px-3 py-1.5 rounded-xl bg-gray-50 dark:bg-gray-800/60 border border-gray-200 dark:border-gray-700 text-xs text-gray-600 dark:text-gray-300 font-mono">
            <span className="font-semibold text-gray-900 dark:text-white">
              {paginationMeta.total}
            </span>
            <span className="text-gray-400">{t("volumesUnit")}</span>
          </div>

          <button
            type="button"
            onClick={() => void handleRefresh()}
            disabled={loading || refreshing}
            title={t("storage.volumes.refresh")}
            aria-label={t("storage.volumes.refresh")}
            className="p-2 rounded-xl text-gray-500 hover:text-gray-900 dark:text-gray-400 dark:hover:text-white hover:bg-gray-100 dark:hover:bg-gray-800 border border-gray-200 dark:border-gray-700 transition disabled:opacity-50"
          >
            <RefreshCw
              className={`w-4 h-4 ${refreshing ? "animate-spin text-blue-500" : ""}`}
            />
          </button>

          {canCreate && (
            <button
              type="button"
              onClick={() => setCreateOpen(true)}
              className="inline-flex items-center gap-1.5 rounded-xl bg-blue-600 hover:bg-blue-500 px-4 py-2 text-xs font-semibold text-white shadow-sm shadow-blue-600/20 transition"
            >
              <Plus className="w-4 h-4" />
              <span>{t("storage.volumes.create")}</span>
            </button>
          )}
        </div>
      </div>

      {/* Quota Disabled Notice */}
      {!canCreate && (
        <div className="flex items-start gap-2.5 rounded-2xl border border-amber-500/30 bg-amber-500/10 px-4 py-3 text-sm text-amber-800 dark:text-amber-200">
          <AlertTriangle className="w-4 h-4 shrink-0 mt-0.5" />
          <span>{t("storage.volumes.quotaDisabledNotice")}</span>
        </div>
      )}

      {showFiltersAndTable && (
        <>
          {/* Filter Toolbar */}
          {isAdmin ? (
            <div className="relative z-20 p-4 rounded-3xl bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-800 shadow-sm space-y-3">
              <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
                {/* Tenant */}
                <SearchableUserSelect
                  selectedUserId={selectedUserId}
                  onSelectUser={(id) => {
                    setSelectedUserId(id);
                    setPage(1);
                  }}
                />

                {/* Compute Node */}
                <div className="relative">
                  <Server className="w-4 h-4 text-gray-400 absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" />
                  <select
                    value={selectedHostId}
                    onChange={(e) => handleHostChange(e.target.value)}
                    className={`${selectClass} pl-9`}
                  >
                    <option value="">{t("allNodes")}</option>
                    {hosts.map((h) => (
                      <option key={h.id} value={h.id}>
                        {h.name}
                      </option>
                    ))}
                  </select>
                </div>

                {/* Storage Pool */}
                <select
                  value={selectedPoolId}
                  disabled={!selectedHostId || loadingPools}
                  onChange={(e) => {
                    setSelectedPoolId(e.target.value);
                    setPage(1);
                  }}
                  className={selectClass}
                >
                  <option value="">
                    {!selectedHostId
                      ? t("storage.volumes.filter.selectNodeFirst")
                      : t("storage.volumes.filter.allPools")}
                  </option>
                  {hostPools.map((p) => (
                    <option key={p.id} value={p.id}>
                      {p.name} ({p.driver})
                    </option>
                  ))}
                </select>

                {/* Status */}
                <select
                  value={selectedStatus}
                  onChange={(e) => {
                    setSelectedStatus(e.target.value);
                    setPage(1);
                  }}
                  className={selectClass}
                >
                  <option value="">{t("filterAllStatuses")}</option>
                  <option value="available">
                    {t("storage.volumes.status.available")}
                  </option>
                  <option value="creating">
                    {t("storage.volumes.status.creating")}
                  </option>
                  <option value="resizing">
                    {t("storage.volumes.status.resizing")}
                  </option>
                  <option value="deleting">
                    {t("storage.volumes.status.deleting")}
                  </option>
                  <option value="failed">
                    {t("storage.volumes.status.failed")}
                  </option>
                </select>
              </div>

              <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
                {/* Type */}
                <select
                  value={selectedType}
                  onChange={(e) => {
                    setSelectedType(e.target.value);
                    setPage(1);
                  }}
                  className={selectClass}
                >
                  <option value="">{t("storage.volumes.filter.allTypes")}</option>
                  <option value="block">Block</option>
                  <option value="filesystem">Filesystem</option>
                </select>

                {/* Attachment */}
                <select
                  value={selectedAttachment}
                  onChange={(e) => {
                    setSelectedAttachment(e.target.value);
                    setPage(1);
                  }}
                  className={selectClass}
                >
                  <option value="">
                    {t("storage.volumes.filter.allAttachments")}
                  </option>
                  <option value="attached">
                    {t("storage.volumes.filter.attached")}
                  </option>
                  <option value="unattached">
                    {t("storage.volumes.filter.unattached")}
                  </option>
                </select>

                {/* Search */}
                <div className="relative sm:col-span-2 flex items-center gap-2">
                  <div className="relative flex-1">
                    <Search className="w-4 h-4 text-gray-400 absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" />
                    <input
                      type="text"
                      value={searchInput}
                      onChange={(e) => setSearchInput(e.target.value)}
                      placeholder={t("storage.volumes.filter.searchAdmin")}
                      className="w-full pl-9 pr-4 py-2 rounded-2xl bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-800 text-xs text-gray-900 dark:text-white placeholder-gray-400 focus:outline-none focus:ring-2 focus:ring-blue-500/20 focus:border-blue-500 transition"
                    />
                  </div>
                  {hasActiveFilters && (
                    <button
                      type="button"
                      onClick={handleClearFilters}
                      className="inline-flex items-center gap-1 px-3 py-2 rounded-2xl border border-gray-200 dark:border-gray-700 text-xs font-medium text-blue-600 dark:text-blue-400 hover:bg-blue-500/10 transition shrink-0"
                    >
                      <X className="w-3.5 h-3.5" />
                      <span>{t("clearFilters")}</span>
                    </button>
                  )}
                </div>
              </div>
            </div>
          ) : (
            <div className="flex flex-col sm:flex-row gap-3">
              {/* Search */}
              <div className="relative flex-1">
                <Search className="w-4 h-4 text-gray-400 absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" />
                <input
                  type="text"
                  value={searchInput}
                  onChange={(e) => setSearchInput(e.target.value)}
                  placeholder={t("storage.volumes.filter.searchCustomer")}
                  className="w-full pl-9 pr-4 py-2 rounded-2xl bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-800 text-xs text-gray-900 dark:text-white placeholder-gray-400 focus:outline-none focus:ring-2 focus:ring-blue-500/20 focus:border-blue-500 transition"
                />
              </div>

              {/* Status */}
              <div className="w-full sm:w-44">
                <select
                  value={selectedStatus}
                  onChange={(e) => {
                    setSelectedStatus(e.target.value);
                    setPage(1);
                  }}
                  className={selectClass}
                >
                  <option value="">{t("filterAllStatuses")}</option>
                  <option value="available">
                    {t("storage.volumes.status.available")}
                  </option>
                  <option value="creating">
                    {t("storage.volumes.status.creating")}
                  </option>
                  <option value="resizing">
                    {t("storage.volumes.status.resizing")}
                  </option>
                  <option value="deleting">
                    {t("storage.volumes.status.deleting")}
                  </option>
                  <option value="failed">
                    {t("storage.volumes.status.failed")}
                  </option>
                </select>
              </div>

              {/* Type */}
              <div className="w-full sm:w-40">
                <select
                  value={selectedType}
                  onChange={(e) => {
                    setSelectedType(e.target.value);
                    setPage(1);
                  }}
                  className={selectClass}
                >
                  <option value="">{t("storage.volumes.filter.allTypes")}</option>
                  <option value="block">Block</option>
                  <option value="filesystem">Filesystem</option>
                </select>
              </div>

              {/* Attachment / Instance */}
              <div className="w-full sm:w-52">
                <select
                  value={selectedVmFilter}
                  onChange={(e) => {
                    setSelectedVmFilter(e.target.value);
                    setPage(1);
                  }}
                  className={selectClass}
                >
                  <option value="">
                    {t("storage.volumes.filter.allAttachments")}
                  </option>
                  <option value={UNATTACHED_FILTER}>
                    {t("storage.volumes.filter.unattached")}
                  </option>
                  {vms.map((vm) => (
                    <option key={vm.id} value={vm.id}>
                      {vm.name}
                    </option>
                  ))}
                </select>
              </div>

              {hasActiveFilters && (
                <button
                  type="button"
                  onClick={handleClearFilters}
                  className="inline-flex items-center justify-center gap-1 px-3 py-2 rounded-2xl border border-gray-200 dark:border-gray-700 text-xs font-medium text-blue-600 dark:text-blue-400 hover:bg-blue-500/10 transition shrink-0"
                >
                  <X className="w-3.5 h-3.5" />
                  <span>{t("clearFilters")}</span>
                </button>
              )}
            </div>
          )}

          {/* Table Card */}
          <div className="rounded-3xl bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-800 shadow-sm overflow-hidden">
            {loading && volumes.length === 0 ? (
              <div className="p-12 text-center text-gray-400">
                <Loader2 className="w-8 h-8 animate-spin mx-auto mb-3 text-blue-500" />
                <p className="text-xs">{t("storage.volumes.loading")}</p>
              </div>
            ) : volumes.length === 0 ? (
              <div className="p-12 text-center">
                <div className="w-12 h-12 rounded-2xl bg-gray-100 dark:bg-gray-800 flex items-center justify-center mx-auto mb-3 text-gray-400">
                  <HardDrive className="w-6 h-6" />
                </div>
                <p className="text-xs text-gray-500 dark:text-gray-400">
                  {hasActiveFilters
                    ? t("storage.volumes.emptyFiltered")
                    : t("storage.volumes.empty")}
                </p>
              </div>
            ) : (
              <div className="overflow-x-auto">
                <table className="min-w-full text-sm">
                  <thead className="bg-gray-50 dark:bg-gray-800/40 text-[11px] font-semibold uppercase tracking-wider text-gray-500 dark:text-gray-400 border-b border-gray-100 dark:border-gray-800">
                    <tr>
                      <th className="px-4 py-3 text-left">
                        {t("storage.volumes.col.label")}
                      </th>
                      {isAdmin && (
                        <>
                          <th className="px-4 py-3 text-left">
                            {t("storage.volumes.col.owner")}
                          </th>
                          <th className="px-4 py-3 text-left">
                            {t("storage.volumes.col.nodePool")}
                          </th>
                        </>
                      )}
                      <th className="px-4 py-3 text-left">
                        {t("storage.volumes.col.type")}
                      </th>
                      <th className="px-4 py-3 text-left">
                        {t("storage.volumes.col.size")}
                      </th>
                      <th className="px-4 py-3 text-left">
                        {t("storage.volumes.col.status")}
                      </th>
                      <th className="px-4 py-3 text-left">
                        {t("storage.volumes.col.attachedTo")}
                      </th>
                      <th className="px-4 py-3 text-left">
                        {t("storage.volumes.col.created")}
                      </th>
                      <StickyActionsTh>
                        {t("storage.volumes.col.actions")}
                      </StickyActionsTh>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-gray-100 dark:divide-gray-800/80">
                    {volumes.map((volume) => {
                      const attachedVmLocked = volume.attachment
                        ? vmLockedMap.get(volume.attachment.virtual_machine_id) === true
                        : false;
                      const tenantVolumeLocked = !isAdmin && attachedVmLocked;

                      const actions: RowAction[] = [
                        ...(!volume.attachment
                          ? [
                              {
                                id: "attach",
                                label: t("storage.volumes.action.attach"),
                                icon: Link2,
                                severity: "safe" as const,
                                disabled: volume.status !== "available",
                                disabledReason:
                                  volume.status !== "available"
                                    ? volume.status
                                    : undefined,
                                onSelect: () => setAttachTarget(volume),
                              },
                            ]
                          : [
                              {
                                id: "detach",
                                label: t("storage.volumes.action.detach"),
                                icon: Unlink,
                                severity: "caution" as const,
                                disabled: tenantVolumeLocked,
                                disabledReason: tenantVolumeLocked
                                  ? t("suspensionLockedReadOnlyReason")
                                  : undefined,
                                onSelect: () => handleDetach(volume),
                              },
                            ]),
                        {
                          id: "resize",
                          label: t("storage.volumes.action.resize"),
                          icon: Maximize2,
                          severity: "caution",
                          disabled: volume.status !== "available" || tenantVolumeLocked,
                          disabledReason: tenantVolumeLocked
                            ? t("suspensionLockedReadOnlyReason")
                            : volume.status !== "available"
                              ? volume.status
                              : undefined,
                          onSelect: () => setResizeTarget(volume),
                        },
                        ...(isAdmin &&
                        volume.status === "failed" &&
                        volume.resources_held
                          ? [
                              {
                                id: "confirm-deletion",
                                label: t(
                                  "storage.volumes.action.confirmDeletion"
                                ),
                                icon: ShieldAlert,
                                severity: "critical" as const,
                                onSelect: () => setConfirmAbsenceTarget(volume),
                              },
                            ]
                          : []),
                        {
                          id: "delete",
                          label: t("storage.volumes.action.delete"),
                          icon: Trash2,
                          severity: "critical",
                          disabled:
                            Boolean(volume.attachment) ||
                            volume.status === "deleting",
                          disabledReason: volume.attachment
                            ? t("storage.volumes.validation.detachFirst")
                            : undefined,
                          onSelect: () => handleDelete(volume),
                        },
                      ];

                      return (
                        <tr
                          key={volume.id}
                          className="hover:bg-gray-50/70 dark:hover:bg-gray-800/30 transition-colors"
                        >
                          <td className="px-4 py-3 whitespace-nowrap">
                            <div className="font-semibold text-gray-900 dark:text-white text-xs">
                              {volume.label}
                            </div>
                            {isAdmin && volume.incus_name ? (
                              <div className="text-[11px] font-mono text-gray-400">
                                {volume.incus_name}
                              </div>
                            ) : volume.host_name ? (
                              <div className="text-[11px] text-gray-500 dark:text-gray-400">
                                {volume.host_name}
                              </div>
                            ) : null}
                          </td>

                          {isAdmin && (
                            <>
                              <td className="px-4 py-3 whitespace-nowrap text-xs text-gray-700 dark:text-gray-300">
                                <div className="inline-flex items-center gap-1.5">
                                  <UserIcon className="w-3.5 h-3.5 text-gray-400 shrink-0" />
                                  <span>
                                    {volume.user_email ?? `#${volume.user_id}`}
                                  </span>
                                </div>
                              </td>
                              <td className="px-4 py-3 whitespace-nowrap text-xs">
                                <div className="font-medium text-gray-800 dark:text-gray-200">
                                  {volume.host_name ?? `#${volume.host_id}`}
                                </div>
                                {volume.storage_pool && (
                                  <div className="text-[11px] font-mono text-gray-500 dark:text-gray-400">
                                    {volume.storage_pool.name} (
                                    {volume.storage_pool.driver})
                                  </div>
                                )}
                              </td>
                            </>
                          )}

                          <td className="px-4 py-3 whitespace-nowrap">
                            {renderTypeBadge(volume.content_type)}
                          </td>

                          <td className="px-4 py-3 whitespace-nowrap font-mono text-xs text-gray-700 dark:text-gray-300">
                            {volume.size_gb} GiB
                          </td>

                          <td className="px-4 py-3 whitespace-nowrap">
                            {renderStatusBadge(volume)}
                            {volume.error && (
                              <div className="text-[11px] text-red-500 mt-1 max-w-xs truncate" title={volume.error}>
                                {volume.error}
                              </div>
                            )}
                          </td>

                          <td className="px-4 py-3 whitespace-nowrap text-xs text-gray-600 dark:text-gray-400">
                            {volume.attachment ? (
                              <div>
                                <div className="font-medium text-gray-900 dark:text-white">
                                  {volume.attachment.virtual_machine_name ??
                                    `#${volume.attachment.virtual_machine_id}`}
                                </div>
                                <div className="text-[11px] font-mono">
                                  {volume.attachment.mount_path ??
                                    volume.attachment.device_name}
                                </div>
                              </div>
                            ) : (
                              <span className="text-gray-400">—</span>
                            )}
                          </td>

                          <td className="px-4 py-3 whitespace-nowrap text-xs text-gray-500 dark:text-gray-400 font-mono">
                            {volume.created_at
                              ? new Date(volume.created_at).toLocaleDateString()
                              : "—"}
                          </td>

                          <StickyActionsTd>
                            <RowActions actions={actions} />
                          </StickyActionsTd>
                        </tr>
                      );
                    })}
                  </tbody>
                </table>
              </div>
            )}

            <PaginationBar
              currentPage={paginationMeta.currentPage}
              lastPage={paginationMeta.lastPage}
              perPage={perPage}
              total={paginationMeta.total}
              onPageChange={(nextPage) => setPage(nextPage)}
              onPerPageChange={(nextPerPage) => {
                setPerPage(nextPerPage);
                setPage(1);
              }}
            />
          </div>
        </>
      )}

      <CreateVolumeModal
        isOpen={createOpen}
        onClose={() => setCreateOpen(false)}
        onCreated={() => void refetch()}
        hosts={hosts}
      />
      <AttachVolumeModal
        volume={attachTarget}
        vms={vms}
        onClose={() => setAttachTarget(null)}
        onAttached={() => void refetch()}
      />
      <ResizeVolumeModal
        volume={resizeTarget}
        attachedVmStatus={
          resizeTarget?.attachment
            ? vmStatusMap.get(resizeTarget.attachment.virtual_machine_id) ??
              null
            : null
        }
        onClose={() => setResizeTarget(null)}
        onResized={() => void refetch()}
      />
      {confirmAbsenceTarget && (
        <ConfirmAbsenceModal
          volume={confirmAbsenceTarget}
          onClose={() => setConfirmAbsenceTarget(null)}
          onConfirmed={() => void refetch()}
        />
      )}
      <ConfirmModal
        isOpen={confirmDialog.isOpen}
        title={confirmDialog.title}
        message={confirmDialog.message}
        variant={confirmDialog.variant}
        isLoading={confirmDialog.isLoading}
        onConfirm={confirmDialog.onConfirm}
        onClose={closeConfirmDialog}
      />
    </div>
  );
}
