"use client";

import React, { useState } from "react";
import { HardDrive, Link2, Maximize2, Plus, Trash2, Unlink } from "lucide-react";
import { volumesApi, type StorageVolume, type TenantHost, type VirtualMachine } from "@/lib/api";
import { useI18n } from "@/lib/i18n/I18nContext";
import { useToast } from "@/lib/toast/ToastContext";
import { useConfirmDialog } from "@/lib/hooks/useConfirmDialog";
import { ConfirmModal } from "@/components/ui/ConfirmModal";
import { RowActions } from "@/components/ui/rowActions/RowActions";
import { StickyActionsTd, StickyActionsTh } from "@/components/ui/rowActions/StickyActionsCell";
import { CreateVolumeModal } from "./CreateVolumeModal";
import { AttachVolumeModal } from "./AttachVolumeModal";
import { ResizeVolumeModal } from "./ResizeVolumeModal";
import { useStorageVolumes } from "./useStorageVolumes";

interface StorageVolumesTabProps {
  userId?: number;
  hosts: TenantHost[];
  vms: VirtualMachine[];
}

export function StorageVolumesTab({ userId, hosts, vms }: StorageVolumesTabProps) {
  const { t } = useI18n();
  const { toast } = useToast();
  const { confirmDialog, requestConfirm, closeConfirmDialog } = useConfirmDialog();
  const { volumes, loading, refetch } = useStorageVolumes({ userId });

  const [createOpen, setCreateOpen] = useState(false);
  const [attachTarget, setAttachTarget] = useState<StorageVolume | null>(null);
  const [resizeTarget, setResizeTarget] = useState<StorageVolume | null>(null);

  const vmStatusMap = new Map(vms.map((vm) => [vm.id, vm.status]));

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

  const handleDelete = (volume: StorageVolume) => {
    requestConfirm({
      title: t("storage.volumes.confirm.deleteTitle"),
      message: t("storage.volumes.confirm.deleteMessage").replace("{label}", volume.label),
      variant: "danger",
      onConfirm: async () => {
        try {
          await volumesApi.deleteVolume(volume.id);
          toast.success(t("storage.volumes.toast.deleted"));
          void refetch();
        } catch (err: unknown) {
          toast.error(err instanceof Error ? err.message : t("storage.volumes.toast.error"));
        }
      },
    });
  };

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <h2 className="text-xl font-bold text-gray-900 dark:text-white flex items-center gap-2">
            <HardDrive className="w-5 h-5 text-blue-500" />
            {t("storage.volumes.title")}
          </h2>
          <p className="text-xs text-gray-500 dark:text-gray-400">{t("storage.volumes.subtitle")}</p>
        </div>
        <button
          type="button"
          onClick={() => setCreateOpen(true)}
          className="inline-flex items-center gap-2 rounded-xl bg-blue-600 hover:bg-blue-700 px-4 py-2 text-sm font-semibold text-white"
        >
          <Plus className="w-4 h-4" />
          {t("storage.volumes.create")}
        </button>
      </div>

      <div className="rounded-2xl border border-gray-200 dark:border-gray-800 bg-white dark:bg-[#0f1623] overflow-x-auto">
        <table className="min-w-full text-sm">
          <thead className="bg-gray-50 dark:bg-gray-900/50 text-xs uppercase text-gray-500 dark:text-gray-400">
            <tr>
              <th className="px-4 py-3 text-left">{t("storage.volumes.col.label")}</th>
              <th className="px-4 py-3 text-left">{t("storage.volumes.col.type")}</th>
              <th className="px-4 py-3 text-left">{t("storage.volumes.col.size")}</th>
              <th className="px-4 py-3 text-left">{t("storage.volumes.col.status")}</th>
              <th className="px-4 py-3 text-left">{t("storage.volumes.col.attachedTo")}</th>
              <StickyActionsTh>{t("storage.volumes.col.actions")}</StickyActionsTh>
            </tr>
          </thead>
          <tbody className="divide-y divide-gray-100 dark:divide-gray-800">
            {loading && volumes.length === 0 && (
              <tr>
                <td colSpan={6} className="px-4 py-8 text-center text-gray-500">
                  {t("storage.volumes.loading")}
                </td>
              </tr>
            )}
            {!loading && volumes.length === 0 && (
              <tr>
                <td colSpan={6} className="px-4 py-8 text-center text-gray-500">
                  {t("storage.volumes.empty")}
                </td>
              </tr>
            )}
            {volumes.map((volume) => (
              <tr key={volume.id}>
                <td className="px-4 py-3 font-medium text-gray-900 dark:text-white">
                  <div>{volume.label}</div>
                  {volume.host_name && <div className="text-xs text-gray-500">{volume.host_name}</div>}
                </td>
                <td className="px-4 py-3 text-gray-700 dark:text-gray-300">{volume.content_type}</td>
                <td className="px-4 py-3 text-gray-700 dark:text-gray-300">{volume.size_gb} GiB</td>
                <td className="px-4 py-3">
                  <span className="inline-flex rounded-full px-2 py-0.5 text-xs font-semibold bg-blue-500/10 text-blue-600 dark:text-blue-400">
                    {volume.status}
                  </span>
                  {volume.error && <div className="text-xs text-red-500 mt-1 max-w-xs">{volume.error}</div>}
                </td>
                <td className="px-4 py-3 text-xs text-gray-600 dark:text-gray-400">
                  {volume.attachment ? (
                    <div>
                      <div className="font-medium text-gray-900 dark:text-white">
                        {volume.attachment.virtual_machine_name ?? `#${volume.attachment.virtual_machine_id}`}
                      </div>
                      <div>{volume.attachment.mount_path ?? volume.attachment.device_name}</div>
                    </div>
                  ) : (
                    <span>—</span>
                  )}
                </td>
                <StickyActionsTd>
                  <RowActions
                    actions={[
                      ...(!volume.attachment
                        ? [
                            {
                              id: "attach",
                              label: t("storage.volumes.action.attach"),
                              icon: Link2,
                              severity: "safe" as const,
                              disabled: volume.status !== "available",
                              disabledReason: volume.status !== "available" ? volume.status : undefined,
                              onSelect: () => setAttachTarget(volume),
                            },
                          ]
                        : [
                            {
                              id: "detach",
                              label: t("storage.volumes.action.detach"),
                              icon: Unlink,
                              severity: "caution" as const,
                              onSelect: () => handleDetach(volume),
                            },
                          ]),
                      {
                        id: "resize",
                        label: t("storage.volumes.action.resize"),
                        icon: Maximize2,
                        severity: "caution",
                        disabled: volume.status !== "available",
                        disabledReason: volume.status !== "available" ? volume.status : undefined,
                        onSelect: () => setResizeTarget(volume),
                      },
                      {
                        id: "delete",
                        label: t("storage.volumes.action.delete"),
                        icon: Trash2,
                        severity: "critical",
                        disabled: Boolean(volume.attachment) || volume.status === "deleting",
                        disabledReason: volume.attachment ? t("storage.volumes.validation.detachFirst") : undefined,
                        onSelect: () => handleDelete(volume),
                      },
                    ]}
                  />
                </StickyActionsTd>
              </tr>
            ))}
          </tbody>
        </table>
      </div>

      <CreateVolumeModal isOpen={createOpen} onClose={() => setCreateOpen(false)} onCreated={() => void refetch()} hosts={hosts} />
      <AttachVolumeModal volume={attachTarget} vms={vms} onClose={() => setAttachTarget(null)} onAttached={() => void refetch()} />
      <ResizeVolumeModal
        volume={resizeTarget}
        attachedVmStatus={resizeTarget?.attachment ? vmStatusMap.get(resizeTarget.attachment.virtual_machine_id) ?? null : null}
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
