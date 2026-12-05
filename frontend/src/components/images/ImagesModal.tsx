"use client";

import React, { useCallback, useEffect, useRef, useState } from "react";
import {
  X,
  Layers,
  Server,
  Plus,
  Edit2,
  Trash2,
  Search,
  AlertTriangle,
  Loader2,
  CheckCircle2,
  XCircle,
  Check,
  Minus,
} from "lucide-react";
import { api, HostNode, ImageInstanceType, ImageItem } from "@/lib/api";
import type { AdminImagesResponse, CapabilitiesSource, SshServerMode } from "@/lib/api/types";
import { computeCursorPaginationMeta } from "@/components/audit/auditUrl";
import { CreateImageModal } from "./CreateImageModal";
import { ConfirmModal } from "@/components/ui/ConfirmModal";
import { PaginationBar } from "@/components/ui/PaginationBar";
import { useI18n } from "@/lib/i18n/I18nContext";
import { useToast } from "@/lib/toast/ToastContext";
import { useModalEscape } from "@/lib/hooks/useModalEscape";

interface ImagesModalProps {
  onClose: () => void;
  hosts: HostNode[];
}

type SourceBadgeKind = CapabilitiesSource | "unconfigured";

function resolveCapabilitiesSource(img: ImageItem): SourceBadgeKind {
  const profiles = img.profiles ?? [];
  if (profiles.length === 0) {
    return "unconfigured";
  }
  if (profiles.some((p) => p.capabilities_source === "declared")) {
    return "declared";
  }
  if (profiles.some((p) => p.capabilities_source === "discovered")) {
    return "discovered";
  }
  if (profiles.some((p) => p.capabilities_source === "probed")) {
    return "probed";
  }
  return "unknown";
}

function getSshHintKey(mode: SshServerMode): string {
  switch (mode) {
    case "present":
      return "imagesSshHintPresent";
    case "install":
      return "imagesSshHintInstall";
    case "absent":
      return "imagesSshHintAbsent";
  }
}

export function ImagesModal({ onClose, hosts }: ImagesModalProps) {
  const { t } = useI18n();
  const { toast } = useToast();

  const [images, setImages] = useState<ImageItem[]>([]);
  const [loading, setLoading] = useState(true);
  const [search, setSearch] = useState("");
  const [debouncedSearch, setDebouncedSearch] = useState("");
  const [osTypeFilter, setOsTypeFilter] = useState<string>("all");
  const [page, setPage] = useState(1);
  const [perPage, setPerPage] = useState(10);
  const [lastPage, setLastPage] = useState(1);
  const [total, setTotal] = useState(0);
  const [editingImage, setEditingImage] = useState<ImageItem | null>(null);
  const [isCreateOpen, setIsCreateOpen] = useState(false);
  const [togglingId, setTogglingId] = useState<number | null>(null);
  const [deleteTarget, setDeleteTarget] = useState<ImageItem | null>(null);
  const [deleting, setDeleting] = useState(false);
  const pageCursorsRef = useRef<Record<number, string | null>>({ 1: null });

  useModalEscape(onClose, !deleting && togglingId === null);

  useEffect(() => {
    const timer = setTimeout(() => {
      setDebouncedSearch((prev) => {
        if (prev !== search) {
          setPage(1);
        }
        return search;
      });
    }, 300);
    return () => clearTimeout(timer);
  }, [search]);

  // Reset cursor history and target page whenever filters or perPage change
  useEffect(() => {
    pageCursorsRef.current = { 1: null };
    queueMicrotask(() => {
      setPage(1);
    });
  }, [debouncedSearch, osTypeFilter, perPage]);

  const fetchImagesList = useCallback(
    async (targetPage?: number) => {
      const safeTarget = Math.max(1, targetPage ?? page);
      setLoading(true);
      try {
        // Determine highest page number for which we already have a keyset cursor
        let cursorPage = safeTarget;
        while (cursorPage > 1 && !(cursorPage in pageCursorsRef.current)) {
          cursorPage--;
        }

        let currentRes: AdminImagesResponse | null = null;

        // Walk forward from the nearest known cursor up to safeTarget without using SQL OFFSET
        for (let p = cursorPage; p <= safeTarget; p++) {
          const cursorForPage = p === 1 ? null : (pageCursorsRef.current[p] ?? null);
          if (p > 1 && cursorForPage === null) {
            // Reached the end of available keyset pages before safeTarget
            break;
          }

          const res = await api.adminGetImages({
            search: debouncedSearch.trim() || undefined,
            os_type: osTypeFilter === "all" ? undefined : osTypeFilter,
            cursor: cursorForPage,
            per_page: perPage,
          });
          currentRes = res;

          if (res.next_cursor) {
            pageCursorsRef.current[p + 1] = res.next_cursor;
          } else {
            delete pageCursorsRef.current[p + 1];
            if (p < safeTarget) {
              // No further pages exist beyond page p
              const meta = computeCursorPaginationMeta({
                currentPage: p,
                perPage,
                itemsCount: res.data.length,
                nextCursor: res.next_cursor,
                reportedTotal: res.counts?.filtered?.catalog,
              });
              setImages(res.data);
              setPage(p);
              setTotal(meta.total);
              setLastPage(meta.lastPage);
              return;
            }
          }
        }

        if (currentRes) {
          const meta = computeCursorPaginationMeta({
            currentPage: safeTarget,
            perPage,
            itemsCount: currentRes.data.length,
            nextCursor: currentRes.next_cursor,
            reportedTotal: currentRes.counts?.filtered?.catalog,
          });
          setImages(currentRes.data);
          setPage(safeTarget);
          setTotal(meta.total);
          setLastPage(meta.lastPage);
        }
      } catch (err: unknown) {
        console.error("Failed to load images", err);
        toast.error(err instanceof Error ? err.message : t("imagesFailedToLoad"));
      } finally {
        setLoading(false);
      }
    },
    [debouncedSearch, osTypeFilter, page, perPage, toast, t]
  );

  useEffect(() => {
    let ignore = false;
    queueMicrotask(() => {
      if (!ignore) {
        void fetchImagesList();
      }
    });
    return () => {
      ignore = true;
    };
  }, [fetchImagesList]);

  const handleToggleEnabled = async (image: ImageItem) => {
    try {
      setTogglingId(image.id);
      const updated = await api.adminUpdateImage(image.id, {
        enabled: !image.enabled,
      });
      setImages((prev) =>
        prev.map((img) =>
          img.id === image.id ? { ...img, ...updated.image, enabled: updated.image.enabled } : img
        )
      );
    } catch (err: unknown) {
      console.error("Failed to toggle status", err);
      toast.error(err instanceof Error ? err.message : t("imagesToggleStatusError"));
    } finally {
      setTogglingId(null);
    }
  };

  const handleUnlinkHost = async (image: ImageItem, hostIdToRemove: number) => {
    const currentHostIds = image.host_ids ?? image.hosts?.map((h) => h.id) ?? [];
    const newHostIds = currentHostIds.filter((id) => id !== hostIdToRemove);

    try {
      const updated = await api.adminUpdateImage(image.id, {
        host_ids: newHostIds,
      });
      setImages((prev) =>
        prev.map((img) => (img.id === image.id ? updated.image : img))
      );
    } catch (err: unknown) {
      console.error("Failed to remove compute node from image", err);
      toast.error(err instanceof Error ? err.message : t("imagesUnlinkHostError"));
    }
  };

  const handleConfirmDeleteImage = async () => {
    if (!deleteTarget || (deleteTarget.active_vms_count ?? 0) > 0) return;

    try {
      setDeleting(true);
      await api.adminDeleteImage(deleteTarget.id);
      toast.success(
        t("imagesDeleteSuccess", { name: deleteTarget.alias || deleteTarget.name })
      );
      setDeleteTarget(null);
      pageCursorsRef.current = { 1: null };
      await fetchImagesList();
    } catch (err: unknown) {
      console.error("Failed to delete image", err);
      toast.error(err instanceof Error ? err.message : t("imagesDeleteError"));
    } finally {
      setDeleting(false);
    }
  };

  const renderProfileCell = (img: ImageItem, type: ImageInstanceType) => {
    const profile = img.profiles?.find((p) => p.instance_type === type);
    const isUsable = profile
      ? profile.is_usable
      : Boolean(img.usable_types?.includes(type));

    if (!profile && !isUsable) {
      return (
        <div className="inline-flex items-center space-x-1 px-2 py-0.5 rounded-md bg-gray-100 dark:bg-gray-800/80 text-gray-400 dark:text-gray-500 text-[11px]">
          <Minus className="w-3 h-3" />
          <span>{t("imagesProfileNone")}</span>
        </div>
      );
    }

    return (
      <div className="flex flex-col items-start gap-1">
        <span
          className={`inline-flex items-center space-x-1 px-2 py-0.5 rounded-md text-[11px] font-semibold border ${
            isUsable
              ? "bg-emerald-500/10 text-emerald-700 dark:text-emerald-400 border-emerald-500/20"
              : "bg-amber-500/10 text-amber-700 dark:text-amber-400 border-amber-500/20"
          }`}
        >
          {isUsable ? <Check className="w-3 h-3" /> : <Minus className="w-3 h-3" />}
          <span>{isUsable ? t("imagesProfileUsable") : t("imagesProfileIncomplete")}</span>
        </span>
        {profile && (
          <span className="text-[10px] font-mono text-gray-500 dark:text-gray-400">
            {t(getSshHintKey(profile.ssh_server))}
          </span>
        )}
      </div>
    );
  };

  const renderSourceBadge = (img: ImageItem) => {
    const sourceKind = resolveCapabilitiesSource(img);
    const labelKey =
      sourceKind === "declared"
        ? "imagesSourceDeclared"
        : sourceKind === "discovered"
        ? "imagesSourceDiscovered"
        : sourceKind === "probed"
        ? "imagesSourceProbed"
        : sourceKind === "unknown"
        ? "imagesSourceUnknown"
        : "imagesSourceUnconfigured";

    const colorClasses =
      sourceKind === "discovered"
        ? "bg-teal-500/10 text-teal-700 dark:text-teal-400 border-teal-500/20"
        : sourceKind === "declared"
        ? "bg-indigo-500/10 text-indigo-700 dark:text-indigo-400 border-indigo-500/20"
        : sourceKind === "probed"
        ? "bg-sky-500/10 text-sky-700 dark:text-sky-400 border-sky-500/20"
        : sourceKind === "unknown"
        ? "bg-amber-500/10 text-amber-700 dark:text-amber-400 border-amber-500/20"
        : "bg-gray-100 dark:bg-gray-800 text-gray-500 dark:text-gray-400 border-gray-200 dark:border-gray-700";

    return (
      <span
        className={`inline-flex items-center px-2 py-0.5 rounded-md text-[10px] font-semibold uppercase tracking-wide border ${colorClasses}`}
      >
        {t(labelKey)}
      </span>
    );
  };

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/60 backdrop-blur-sm animate-in fade-in duration-200">
      <div className="bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-800 rounded-3xl w-full max-w-5xl overflow-hidden shadow-2xl relative transition-colors flex flex-col max-h-[85vh]">
        {/* Header */}
        <div className="flex items-center justify-between px-6 py-4 border-b border-gray-200 dark:border-gray-800">
          <div className="flex items-center space-x-3">
            <div className="p-2.5 bg-blue-500/10 dark:bg-blue-500/20 text-blue-600 dark:text-blue-400 rounded-2xl">
              <Layers className="w-5 h-5" />
            </div>
            <div>
              <h2 className="text-base font-bold text-gray-900 dark:text-white flex items-center space-x-2">
                <span>{t("imagesCatalogTitle")}</span>
                <span className="px-2 py-0.5 rounded-full text-[10px] font-mono bg-blue-500/10 text-blue-600 dark:text-blue-400">
                  {total > 0 ? total : images.length}
                </span>
              </h2>
              <p className="text-xs text-gray-500 dark:text-gray-400">
                {t("imagesCatalogSubtitle")}
              </p>
            </div>
          </div>
          <button
            onClick={onClose}
            className="text-gray-400 hover:text-gray-600 dark:hover:text-gray-200 transition"
          >
            <X className="w-5 h-5" />
          </button>
        </div>

        {/* Toolbar */}
        <div className="p-4 border-b border-gray-200 dark:border-gray-800 bg-gray-50/50 dark:bg-gray-800/30 flex flex-col sm:flex-row items-center justify-between gap-3">
          <div className="flex items-center space-x-2 w-full sm:w-auto">
            {/* Search */}
            <div className="relative w-full sm:w-64">
              <Search className="w-3.5 h-3.5 absolute left-3 top-1/2 -translate-y-1/2 text-gray-400" />
              <input
                type="text"
                placeholder={t("imagesSearchPlaceholder")}
                value={search}
                onChange={(e) => setSearch(e.target.value)}
                className="w-full pl-9 pr-3 py-1.5 bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-700 rounded-xl text-xs text-gray-900 dark:text-white placeholder-gray-400 focus:outline-none focus:ring-2 focus:ring-blue-500"
              />
            </div>

            {/* OS Family Filter */}
            <select
              value={osTypeFilter}
              onChange={(e) => {
                setOsTypeFilter(e.target.value);
                setPage(1);
              }}
              className="px-3 py-1.5 bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-700 rounded-xl text-xs text-gray-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-blue-500"
            >
              <option value="all">{t("imagesAllOsTypes")}</option>
              <option value="linux">{t("imagesOsLinuxOption")}</option>
            </select>
          </div>

          <button
            onClick={() => {
              setEditingImage(null);
              setIsCreateOpen(true);
            }}
            className="w-full sm:w-auto flex items-center justify-center space-x-1.5 px-3.5 py-1.5 bg-blue-600 hover:bg-blue-700 text-white rounded-xl text-xs font-semibold shadow-md shadow-blue-600/20 transition"
          >
            <Plus className="w-4 h-4" />
            <span>{t("imagesAddBtn")}</span>
          </button>
        </div>

        {/* Table Content */}
        <div className="flex-1 overflow-y-auto p-4">
          {loading ? (
            <div className="flex flex-col items-center justify-center py-12 text-gray-400 space-y-2">
              <Loader2 className="w-6 h-6 animate-spin text-blue-500" />
              <span className="text-xs">{t("imagesLoading")}</span>
            </div>
          ) : images.length === 0 ? (
            <div className="text-center py-12 text-gray-400">
              <Layers className="w-8 h-8 mx-auto mb-2 opacity-40" />
              <p className="text-xs">{t("imagesEmpty")}</p>
            </div>
          ) : (
            <div className="overflow-x-auto border border-gray-200 dark:border-gray-800 rounded-2xl">
              <table className="w-full text-left border-collapse">
                <thead>
                  <tr className="bg-gray-50 dark:bg-gray-800/60 border-b border-gray-200 dark:border-gray-800 text-[11px] font-semibold uppercase tracking-wider text-gray-500 dark:text-gray-400">
                    <th className="py-2.5 px-4">{t("imagesColumnImage")}</th>
                    <th className="py-2.5 px-3 whitespace-nowrap">{t("imagesColumnContainer")}</th>
                    <th className="py-2.5 px-3 whitespace-nowrap">{t("imagesColumnVm")}</th>
                    <th className="py-2.5 px-3 whitespace-nowrap">{t("imagesColumnSource")}</th>
                    <th className="py-2.5 px-4 text-right whitespace-nowrap">{t("imagesColumnActions")}</th>
                  </tr>
                </thead>
                {images.map((img) => {
                  const assignedHosts = hosts.filter((h) =>
                    (img.host_ids ?? img.hosts?.map((host) => host.id) ?? []).includes(h.id)
                  );
                  const activeCount = img.active_vms_count ?? 0;

                  return (
                    <tbody
                      key={img.id}
                      className={`border-b border-gray-200 dark:border-gray-800 last:border-b-0 transition ${
                        img.enabled
                          ? "bg-white dark:bg-gray-900/40"
                          : "bg-gray-50/70 dark:bg-gray-900/20 opacity-70"
                      }`}
                    >
                      <tr>
                        {/* Image Info */}
                        <td className="py-3 px-4 align-top">
                          <div className="space-y-1">
                            <div className="flex flex-wrap items-center gap-2">
                              <span className="text-xs font-bold text-gray-900 dark:text-white">
                                {img.alias || img.name}
                              </span>
                              <span className="font-mono text-[11px] text-gray-500 dark:text-gray-400 bg-gray-100 dark:bg-gray-800 px-1.5 py-0.5 rounded">
                                {img.name}
                              </span>

                              {/* OS Type Badge */}
                              <span
                                className={`px-2 py-0.5 rounded-md text-[10px] font-bold uppercase tracking-wider ${
                                  img.os_type === "linux"
                                    ? "bg-emerald-500/10 text-emerald-600 dark:text-emerald-400 border border-emerald-500/20"
                                    : "bg-sky-500/10 text-sky-600 dark:text-sky-400 border border-sky-500/20"
                                }`}
                              >
                                {img.os_type}
                              </span>

                              {/* Compatibility Badge */}
                              <span className="text-[10px] text-gray-400">
                                {img.os_type === "linux"
                                  ? t("imagesLinuxCompatibility")
                                  : t("imagesKvmOnlyCompatibility")}
                              </span>

                              {activeCount > 0 && (
                                <span className="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-medium bg-amber-500/10 text-amber-600 dark:text-amber-400 border border-amber-500/20">
                                  {activeCount === 1
                                    ? t("imagesActiveVmsSingular", { count: activeCount })
                                    : t("imagesActiveVmsPlural", { count: activeCount })}
                                </span>
                              )}
                            </div>

                            <div className="text-[11px] text-gray-500 dark:text-gray-400 font-mono flex items-center space-x-1.5">
                              <span>{img.source}</span>
                              <span>·</span>
                              <span className="text-gray-400">{img.protocol}</span>
                            </div>
                          </div>
                        </td>

                        {/* Container Profile Column */}
                        <td className="py-3 px-3 align-top whitespace-nowrap">
                          {renderProfileCell(img, "container")}
                        </td>

                        {/* VM Profile Column */}
                        <td className="py-3 px-3 align-top whitespace-nowrap">
                          {renderProfileCell(img, "virtual-machine")}
                        </td>

                        {/* Capabilities Source Badge */}
                        <td className="py-3 px-3 align-top whitespace-nowrap">
                          {renderSourceBadge(img)}
                        </td>

                        {/* Actions */}
                        <td className="py-3 px-4 align-top">
                          <div className="flex items-center justify-end space-x-2">
                            <button
                              onClick={() => handleToggleEnabled(img)}
                              disabled={togglingId === img.id}
                              className={`flex items-center space-x-1.5 px-2.5 py-1 rounded-xl text-xs font-semibold border transition ${
                                img.enabled
                                  ? "bg-emerald-500/10 border-emerald-500/30 text-emerald-600 dark:text-emerald-400"
                                  : "bg-gray-100 dark:bg-gray-800 border-gray-300 dark:border-gray-700 text-gray-500"
                              }`}
                              title={t("imagesToggleStatusTitle")}
                            >
                              {img.enabled ? (
                                <>
                                  <CheckCircle2 className="w-3.5 h-3.5" />
                                  <span>{t("imagesStatusActive")}</span>
                                </>
                              ) : (
                                <>
                                  <XCircle className="w-3.5 h-3.5" />
                                  <span>{t("imagesStatusDisabled")}</span>
                                </>
                              )}
                            </button>

                            <button
                              onClick={() => {
                                setEditingImage(img);
                                setIsCreateOpen(true);
                              }}
                              className="p-1.5 text-gray-500 hover:text-blue-600 dark:hover:text-blue-400 hover:bg-gray-100 dark:hover:bg-gray-800 rounded-lg transition"
                              title={t("imagesEditTitle")}
                            >
                              <Edit2 className="w-4 h-4" />
                            </button>

                            <button
                              onClick={() => setDeleteTarget(img)}
                              className="p-1.5 text-gray-500 hover:text-red-600 dark:hover:text-red-400 hover:bg-red-50 dark:hover:bg-red-500/10 rounded-lg transition"
                              title={t("imagesDeleteTitle")}
                            >
                              <Trash2 className="w-4 h-4" />
                            </button>
                          </div>
                        </td>
                      </tr>

                      {/* Associated Compute Nodes Row */}
                      <tr>
                        <td
                          colSpan={5}
                          className="px-4 pb-3 pt-1 border-t border-gray-100 dark:border-gray-800/60"
                        >
                          <div className="flex flex-wrap items-center gap-1.5">
                            <span className="text-[11px] font-semibold text-gray-500 dark:text-gray-400 flex items-center space-x-1 mr-1">
                              <Server className="w-3 h-3 text-blue-500" />
                              <span>{t("imagesAvailableNodesLabel")}</span>
                            </span>
                            {assignedHosts.length > 0 ? (
                              assignedHosts.map((host) => (
                                <span
                                  key={host.id}
                                  className="inline-flex items-center space-x-1 px-2 py-0.5 bg-gray-100 dark:bg-gray-800 text-gray-700 dark:text-gray-300 border border-gray-200 dark:border-gray-700 rounded-md text-[11px]"
                                >
                                  <span>{host.name}</span>
                                  <button
                                    type="button"
                                    onClick={() => handleUnlinkHost(img, host.id)}
                                    className="text-gray-400 hover:text-red-500 rounded p-0.5 ml-0.5 transition"
                                    title={t("imagesUnlinkHostTitle", { host: host.name })}
                                  >
                                    <X className="w-2.5 h-2.5" />
                                  </button>
                                </span>
                              ))
                            ) : (
                              <span className="text-[11px] text-red-500 italic flex items-center space-x-1">
                                <AlertTriangle className="w-3 h-3 inline" />
                                <span>{t("imagesNoNodesAssigned")}</span>
                              </span>
                            )}
                          </div>
                        </td>
                      </tr>
                    </tbody>
                  );
                })}
              </table>
            </div>
          )}
        </div>

        {/* Pagination Bar */}
        {total > 0 && (
          <PaginationBar
            currentPage={page}
            lastPage={lastPage}
            perPage={perPage}
            total={total}
            onPageChange={setPage}
            onPerPageChange={(newPerPage) => {
              setPerPage(newPerPage);
              setPage(1);
            }}
          />
        )}
      </div>

      {/* Add / Edit Image Modal */}
      {isCreateOpen && (
        <CreateImageModal
          image={editingImage}
          hosts={hosts}
          onClose={() => setIsCreateOpen(false)}
          onSuccess={() => {
            pageCursorsRef.current = { 1: null };
            void fetchImagesList();
          }}
        />
      )}

      {/* Delete Image Confirmation Modal */}
      <ConfirmModal
        isOpen={!!deleteTarget}
        title={t("imagesDeleteModalTitle")}
        message={
          deleteTarget
            ? (deleteTarget.active_vms_count ?? 0) > 0
              ? t("imagesDeleteInUseMessage", {
                  name: deleteTarget.alias || deleteTarget.name,
                  count: deleteTarget.active_vms_count ?? 0,
                })
              : t("imagesDeleteConfirmMessage", {
                  name: deleteTarget.alias || deleteTarget.name,
                })
            : ""
        }
        variant={deleteTarget && (deleteTarget.active_vms_count ?? 0) > 0 ? "warning" : "danger"}
        isLoading={deleting}
        confirmDisabled={Boolean(deleteTarget && (deleteTarget.active_vms_count ?? 0) > 0)}
        onConfirm={handleConfirmDeleteImage}
        onClose={() => {
          if (!deleting) {
            setDeleteTarget(null);
          }
        }}
      />
    </div>
  );
}
