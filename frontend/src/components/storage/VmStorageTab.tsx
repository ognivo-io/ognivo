"use client";

import React, { useState } from "react";
import { AlertTriangle, Plus, Trash2, Unlink, Maximize2 } from "lucide-react";
import { volumesApi, type StorageVolume } from "@/lib/api";
import { type VmTabContext } from "@/lib/registry/vmRegistry";
import { useI18n } from "@/lib/i18n/I18nContext";
import { useToast } from "@/lib/toast/ToastContext";
import { useConfirmDialog } from "@/lib/hooks/useConfirmDialog";
import { ConfirmModal } from "@/components/ui/ConfirmModal";
import { useAuth } from "@/lib/auth/AuthContext";
import { useDashboard } from "@/components/layout/DashboardContext";
import { isVolumeQuotaEnabled } from "@/components/quotas/quotaLimitsForm";
import { isExperimentalLxdHost } from "@/lib/storage/volumeHelpers";
import { CreateVolumeModal } from "./CreateVolumeModal";
import { ResizeVolumeModal } from "./ResizeVolumeModal";
import { useStorageVolumes } from "./useStorageVolumes";

export function VmStorageTab({ vm }: VmTabContext) {
  const { t } = useI18n();
  const { toast } = useToast();
  const { isAdmin } = useAuth();
  const { quotaData } = useDashboard();
  const { confirmDialog, requestConfirm, closeConfirmDialog } = useConfirmDialog();
  const { volumes, loading, refetch } = useStorageVolumes({
    userId: vm.user_id,
    virtualMachineId: vm.id,
  });
  const canAddVolume = isAdmin || quotaData === null || isVolumeQuotaEnabled(quotaData.quota);
  const isPolicyLocked = Boolean(vm.is_suspended);
  const tenantLocked = !isAdmin && isPolicyLocked;

  const [createOpen, setCreateOpen] = useState(false);
  const [resizeTarget, setResizeTarget] = useState<StorageVolume | null>(null);

  const syntheticHosts = vm.host_id
    ? [
        {
          id: vm.host_id,
          name: vm.host?.name ?? `Host #${vm.host_id}`,
          driver: vm.host?.driver ?? "incus",
          is_active: true,
          status: "ok" as const,
          volumes_supported: true,
        },
      ]
    : [];

  const handleDetach = (volume: StorageVolume) => {
    requestConfirm({
      title: t("storage.volumes.confirm.detachTitle"),
      message: t("storage.volumes.confirm.detachMessage").replace("{label}", volume.label),
      variant: "warning",
      onConfirm: async () => {
        try {
          await volumesApi.detachVolume(volume.id);
          toast.success(t("storage.volumes.toast.detached"));
          void refetch();
        } catch (err: unknown) {
          toast.error(err instanceof Error ? err.message : t("storage.volumes.toast.error"));
        }
      },
    });
  };

  return (
    <div className="space-y-4">
      {isExperimentalLxdHost(vm.host?.driver) && (
        <div className="flex items-start gap-2 rounded-xl border border-amber-500/30 bg-amber-500/10 px-3 py-2.5 text-xs text-amber-800 dark:text-amber-200">
          <AlertTriangle className="w-4 h-4 shrink-0 mt-0.5" />
          <span>{t("storage.pools.warning.lxdExperimental")}</span>
        </div>
      )}

      <div className="flex items-center justify-between">
        <div>
          <h4 className="text-sm font-bold text-gray-900 dark:text-white">{t("storage.volumes.vmTabTitle")}</h4>
          <p className="text-xs text-gray-500 dark:text-gray-400">{t("storage.volumes.notice.snapshotRootOnly")}</p>
        </div>
        {canAddVolume && (
          <button
            type="button"
            disabled={isPolicyLocked}
            title={isPolicyLocked ? t("suspensionVolumeAttachBlocked") : undefined}
            onClick={() => setCreateOpen(true)}
            className="inline-flex items-center gap-1.5 rounded-xl bg-blue-600 hover:bg-blue-700 px-3 py-1.5 text-xs font-semibold text-white disabled:opacity-50 disabled:cursor-not-allowed"
          >
            <Plus className="w-3.5 h-3.5" />
            {t("storage.volumes.addInline")}
          </button>
        )}
      </div>

      {loading && volumes.length === 0 ? (
        <p className="text-xs text-gray-500">{t("storage.volumes.loading")}</p>
      ) : volumes.length === 0 ? (
        <p className="text-xs text-gray-500">
          {canAddVolume
            ? t("storage.volumes.vmEmpty")
            : t("storage.volumes.quotaDisabledNotice")}
        </p>
      ) : (
        <div className="space-y-2">
          {volumes.map((volume) => (
            <div
              key={volume.id}
              className="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-gray-200 dark:border-gray-800 px-3.5 py-2.5"
            >
              <div>
                <div className="text-sm font-semibold text-gray-900 dark:text-white">
                  {volume.label} · {volume.size_gb} GiB
                </div>
                <div className="text-xs text-gray-500">
                  {volume.content_type} · {volume.attachment?.mount_path ?? volume.attachment?.device_name} · {volume.status}
                </div>
              </div>
              <div className="flex items-center gap-1.5">
                <button
                  type="button"
                  disabled={tenantLocked}
                  title={tenantLocked ? t("suspensionLockedReadOnlyReason") : undefined}
                  onClick={() => setResizeTarget(volume)}
                  className="inline-flex items-center gap-1 rounded-lg border border-gray-300 dark:border-gray-700 px-2.5 py-1 text-xs disabled:opacity-50 disabled:cursor-not-allowed"
                >
                  <Maximize2 className="w-3 h-3" />
                  {t("storage.volumes.action.resize")}
                </button>
                <button
                  type="button"
                  disabled={tenantLocked}
                  title={tenantLocked ? t("suspensionLockedReadOnlyReason") : undefined}
                  onClick={() => handleDetach(volume)}
                  className="inline-flex items-center gap-1 rounded-lg border border-amber-500/40 text-amber-600 dark:text-amber-400 px-2.5 py-1 text-xs disabled:opacity-50 disabled:cursor-not-allowed"
                >
                  <Unlink className="w-3 h-3" />
                  {t("storage.volumes.action.detach")}
                </button>
                {!volume.attachment && (
                  <button
                    type="button"
                    onClick={() => void volumesApi.deleteVolume(volume.id).then(() => refetch())}
                    className="inline-flex items-center gap-1 rounded-lg border border-red-500/40 text-red-600 px-2.5 py-1 text-xs"
                  >
                    <Trash2 className="w-3 h-3" />
                  </button>
                )}
              </div>
            </div>
          ))}
        </div>
      )}

      <CreateVolumeModal
        isOpen={createOpen}
        onClose={() => setCreateOpen(false)}
        onCreated={() => void refetch()}
        hosts={syntheticHosts}
        targetVm={vm}
      />
      <ResizeVolumeModal
        volume={resizeTarget}
        attachedVmStatus={vm.status}
        onClose={() => setResizeTarget(null)}
        onResized={() => void refetch()}
      />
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
