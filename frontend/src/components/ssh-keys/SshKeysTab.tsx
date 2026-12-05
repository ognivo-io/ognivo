"use client";

import React, { useCallback, useState } from "react";
import {
  AlertCircle,
  Info,
  KeyRound,
  Loader2,
  Plus,
  RefreshCw,
  Trash2,
} from "lucide-react";
import { api, ApiError, type SshKeyItem } from "@/lib/api";
import { useAuth } from "@/lib/auth/AuthContext";
import { useConfirmDialog } from "@/lib/hooks/useConfirmDialog";
import { useI18n } from "@/lib/i18n/I18nContext";
import { useToast } from "@/lib/toast/ToastContext";
import { ConfirmModal } from "@/components/ui/ConfirmModal";
import { RowActions } from "@/components/ui/rowActions/RowActions";
import {
  StickyActionsTd,
  StickyActionsTh,
} from "@/components/ui/rowActions/StickyActionsCell";
import { type RowAction } from "@/components/ui/rowActions/types";
import { AddSshKeyModal } from "./AddSshKeyModal";
import { useSshKeys } from "./useSshKeys";

/**
 * Customer-facing SSH public keys management view.
 */
export function SshKeysTab() {
  const { t } = useI18n();
  const { toast } = useToast();
  const { user } = useAuth();

  const [addModalOpen, setAddModalOpen] = useState(false);
  const [refreshing, setRefreshing] = useState(false);

  const { sshKeys, loading, error, refetch, setData, clearCache } = useSshKeys({
    sessionUserId: user?.id ?? null,
    enabled: Boolean(user),
  });

  const { confirmDialog, requestConfirm, closeConfirmDialog } =
    useConfirmDialog((msg) => {
      toast.error(msg || t("sshKeysDeleteError"));
    });

  const handleRefresh = useCallback(async () => {
    setRefreshing(true);
    try {
      await refetch({ force: true });
    } finally {
      setRefreshing(false);
    }
  }, [refetch]);

  const handleCreated = useCallback(
    (createdKey: SshKeyItem) => {
      setData((prev) => ({
        data: [createdKey, ...(prev?.data ?? []).filter((k) => k.id !== createdKey.id)],
      }));
      clearCache();
    },
    [setData, clearCache]
  );

  const handleRequestDelete = useCallback(
    (sshKey: SshKeyItem) => {
      requestConfirm({
        title: t("sshKeysDeleteConfirmTitle"),
        message: t("sshKeysDeleteConfirmMessage", { name: sshKey.name }),
        confirmText: t("sshKeysDeleteConfirmBtn"),
        cancelText: t("cancel"),
        variant: "danger",
        onConfirm: async () => {
          const res = await api.deleteSshKey(sshKey.id);
          toast.success(res.message || t("sshKeysDeleteSuccess"));
          setData((prev) => ({
            data: (prev?.data ?? []).filter((k) => k.id !== sshKey.id),
          }));
          clearCache();
        },
      });
    },
    [requestConfirm, t, toast, setData, clearCache]
  );

  return (
    <div className="space-y-6">
      {/* Header & Controls */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4 p-5 rounded-3xl bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-800 shadow-sm">
        <div>
          <h2 className="text-lg font-bold text-gray-900 dark:text-white tracking-tight flex items-center space-x-2">
            <KeyRound className="w-5 h-5 text-blue-600 dark:text-blue-400" />
            <span>{t("sshKeysTitle")}</span>
          </h2>
          <p className="text-xs text-gray-500 dark:text-gray-400 mt-0.5">
            {t("sshKeysSubtitle")}
          </p>
        </div>

        <div className="flex flex-wrap items-center gap-2.5">
          <div className="flex items-center space-x-1.5 px-3 py-1.5 rounded-xl bg-gray-50 dark:bg-gray-800/60 border border-gray-200 dark:border-gray-700 text-xs text-gray-600 dark:text-gray-300 font-mono">
            <span className="font-semibold text-gray-900 dark:text-white">
              {sshKeys.length}
            </span>
            <span className="text-gray-400">{t("sshKeysCountUnit")}</span>
          </div>

          <button
            type="button"
            onClick={() => void handleRefresh()}
            disabled={loading || refreshing}
            title={t("sshKeysRefreshBtn")}
            aria-label={t("sshKeysRefreshBtn")}
            className="p-2 rounded-xl text-gray-500 hover:text-gray-900 dark:text-gray-400 dark:hover:text-white hover:bg-gray-100 dark:hover:bg-gray-800 border border-gray-200 dark:border-gray-700 transition disabled:opacity-50"
          >
            <RefreshCw
              className={`w-4 h-4 ${refreshing ? "animate-spin text-blue-500" : ""}`}
            />
          </button>

          <button
            type="button"
            onClick={() => setAddModalOpen(true)}
            className="inline-flex items-center space-x-2 px-4 py-2 rounded-xl bg-blue-600 hover:bg-blue-500 text-white text-xs font-semibold shadow-md shadow-blue-600/25 transition"
          >
            <Plus className="w-4 h-4" />
            <span>{t("sshKeysAddBtn")}</span>
          </button>
        </div>
      </div>

      {/* Spec 6.2 Behavioral Info Note */}
      <div className="p-4 rounded-2xl bg-blue-500/5 border border-blue-500/20 flex items-start space-x-3">
        <Info className="w-4 h-4 text-blue-600 dark:text-blue-400 shrink-0 mt-0.5" />
        <div className="text-xs text-gray-700 dark:text-gray-300 leading-relaxed">
          <span className="font-semibold text-gray-900 dark:text-white">
            {t("sshKeysInfoBannerTitle")}:{" "}
          </span>
          <span>{t("sshKeysInfoBannerDesc")}</span>
        </div>
      </div>

      {/* Error State */}
      {error && sshKeys.length === 0 && !loading && (
        <div className="p-5 rounded-3xl bg-red-500/10 border border-red-500/20 flex flex-col sm:flex-row sm:items-center justify-between gap-4">
          <div className="flex items-center space-x-3 text-red-600 dark:text-red-400">
            <AlertCircle className="w-5 h-5 shrink-0" />
            <span className="text-xs sm:text-sm font-medium">
              {error instanceof ApiError || error instanceof Error
                ? error.message || t("sshKeysLoadError")
                : t("sshKeysLoadError")}
            </span>
          </div>
          <button
            type="button"
            onClick={() => void handleRefresh()}
            className="px-4 py-2 rounded-xl bg-red-600 hover:bg-red-500 text-white text-xs font-semibold transition self-start sm:self-auto"
          >
            {t("sshKeysRetry")}
          </button>
        </div>
      )}

      {/* Keys Table / Empty State */}
      {(!error || sshKeys.length > 0 || loading) && (
        <div className="rounded-3xl bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-800 shadow-sm overflow-hidden">
          {loading && sshKeys.length === 0 ? (
            <div className="p-12 text-center text-gray-400">
              <Loader2 className="w-8 h-8 animate-spin mx-auto mb-3 text-blue-500" />
              <p className="text-xs">{t("sshKeysLoading")}</p>
            </div>
          ) : sshKeys.length === 0 ? (
            <div className="p-12 text-center">
              <div className="w-12 h-12 rounded-2xl bg-gray-100 dark:bg-gray-800 flex items-center justify-center mx-auto mb-3 text-gray-400">
                <KeyRound className="w-6 h-6" />
              </div>
              <h3 className="text-sm font-semibold text-gray-900 dark:text-white">
                {t("sshKeysEmptyTitle")}
              </h3>
              <p className="text-xs text-gray-500 dark:text-gray-400 mt-1 max-w-sm mx-auto">
                {t("sshKeysEmptyDesc")}
              </p>
              <button
                type="button"
                onClick={() => setAddModalOpen(true)}
                className="mt-4 inline-flex items-center space-x-2 px-4 py-2 rounded-xl bg-blue-600 hover:bg-blue-500 text-white text-xs font-semibold shadow-md shadow-blue-600/25 transition"
              >
                <Plus className="w-4 h-4" />
                <span>{t("sshKeysAddBtn")}</span>
              </button>
            </div>
          ) : (
            <div className="overflow-x-auto relative">
              <table className="w-full text-left text-xs">
                <thead className="bg-gray-50 dark:bg-gray-800/50 text-[11px] uppercase tracking-wider text-gray-400 border-b border-gray-200 dark:border-gray-800">
                  <tr>
                    <th className="px-4 sm:px-6 py-3.5 font-semibold">
                      {t("sshKeysColName")}
                    </th>
                    <th className="px-4 sm:px-6 py-3.5 font-semibold">
                      {t("sshKeysColFingerprint")}
                    </th>
                    <th className="px-4 sm:px-6 py-3.5 font-semibold">
                      {t("sshKeysColAdded")}
                    </th>
                    <StickyActionsTh className="dark:bg-gray-800">
                      {t("sshKeysColActions")}
                    </StickyActionsTh>
                  </tr>
                </thead>
                <tbody className="divide-y divide-gray-100 dark:divide-gray-800">
                  {sshKeys.map((sshKey) => {
                    const actions: RowAction[] = [
                      {
                        id: "delete",
                        icon: Trash2,
                        label: t("sshKeysDeleteAction"),
                        severity: "critical",
                        disabled: Boolean(confirmDialog.isLoading),
                        onSelect: () => handleRequestDelete(sshKey),
                      },
                    ];

                    return (
                      <tr
                        key={sshKey.id}
                        className="hover:bg-gray-50 dark:hover:bg-gray-800/40 transition-colors group"
                      >
                        <td className="px-4 sm:px-6 py-3.5 font-semibold text-gray-900 dark:text-white whitespace-nowrap">
                          <div className="flex items-center space-x-2.5">
                            <KeyRound className="w-3.5 h-3.5 text-blue-500 shrink-0" />
                            <span>{sshKey.name}</span>
                          </div>
                        </td>
                        <td className="px-4 sm:px-6 py-3.5 font-mono text-gray-600 dark:text-gray-300 whitespace-nowrap">
                          {sshKey.fingerprint}
                        </td>
                        <td className="px-4 sm:px-6 py-3.5 text-gray-500 dark:text-gray-400 whitespace-nowrap">
                          {sshKey.created_at
                            ? new Date(sshKey.created_at).toLocaleString()
                            : "—"}
                        </td>
                        <StickyActionsTd className="dark:bg-gray-900 dark:group-hover:bg-[color-mix(in_oklab,var(--color-gray-800)_40%,var(--color-gray-900))]">
                          <RowActions actions={actions} />
                        </StickyActionsTd>
                      </tr>
                    );
                  })}
                </tbody>
              </table>
            </div>
          )}
        </div>
      )}

      {/* Delete Confirmation Modal */}
      <ConfirmModal
        isOpen={confirmDialog.isOpen}
        title={confirmDialog.title}
        message={confirmDialog.message}
        confirmText={confirmDialog.confirmText}
        cancelText={confirmDialog.cancelText}
        variant={confirmDialog.variant}
        isLoading={confirmDialog.isLoading}
        onConfirm={confirmDialog.onConfirm}
        onClose={closeConfirmDialog}
      />

      {/* Add SSH Key Modal */}
      {addModalOpen && (
        <AddSshKeyModal
          onClose={() => setAddModalOpen(false)}
          onCreated={handleCreated}
        />
      )}
    </div>
  );
}
