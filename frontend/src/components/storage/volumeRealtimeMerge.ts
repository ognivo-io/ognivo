import type { StorageVolume, StorageVolumeAttachment } from "../../lib/api/types.ts";
import { mergePaginatedListUpdate } from "../../lib/realtime/mergePaginatedListUpdate.ts";

export type StorageVolumeRealtimeUpdate = Partial<
  Omit<StorageVolume, "status" | "attachment">
> & {
  id: number;
  status?: StorageVolume["status"] | "deleted";
  deleted?: boolean;
  attachment?: StorageVolumeAttachment | null;
};

type VolumeRealtimeListener = (update: StorageVolumeRealtimeUpdate) => void;

const listeners = new Set<VolumeRealtimeListener>();

export function subscribeToVolumeRealtimeUpdates(
  listener: VolumeRealtimeListener
): () => void {
  listeners.add(listener);
  return () => {
    listeners.delete(listener);
  };
}

export function notifyVolumeRealtimeUpdate(
  update: StorageVolumeRealtimeUpdate
): void {
  for (const listener of listeners) {
    listener(update);
  }
}

export function mergeVolumeUpdateRecord(
  prevVolume: StorageVolume,
  updatedVolume: StorageVolumeRealtimeUpdate
): StorageVolume {
  const nextStatus =
    updatedVolume.status && updatedVolume.status !== "deleted"
      ? updatedVolume.status
      : prevVolume.status;

  return {
    ...prevVolume,
    ...updatedVolume,
    status: nextStatus,
    attachment:
      updatedVolume.attachment !== undefined
        ? updatedVolume.attachment
        : prevVolume.attachment,
  };
}

/**
 * Merges a real-time WebSocket volume payload into a paginated volume list.
 */
export function mergeVolumeListUpdate(
  prev: StorageVolume[],
  updatedVolume: StorageVolumeRealtimeUpdate,
  options: { page: number; perPage: number }
): StorageVolume[] {
  return mergePaginatedListUpdate(prev, updatedVolume, {
    page: options.page,
    perPage: options.perPage,
    isDeleted: (update) =>
      Boolean(update.deleted) || update.status?.toLowerCase() === "deleted",
    mergeRecord: mergeVolumeUpdateRecord,
    canPrepend: (update) =>
      Boolean(update.label && update.content_type && update.size_gb !== undefined),
  });
}
