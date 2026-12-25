"use client";

import { useCallback, useEffect, useState } from "react";
import { volumesApi, type StorageVolume } from "@/lib/api";
import { useCachedFetch } from "@/lib/hooks/useCachedFetch";
import {
  mergeVolumeListUpdate,
  subscribeToVolumeRealtimeUpdates,
} from "./volumeRealtimeMerge";

export interface UseStorageVolumesOptions {
  isAdmin?: boolean;
  userId?: number;
  filterUserId?: number;
  hostId?: number;
  hostStoragePoolId?: number;
  virtualMachineId?: number;
  status?: string;
  contentType?: string;
  attachmentState?: "attached" | "unattached";
  search?: string;
  page?: number;
  perPage?: number;
  enabled?: boolean;
}

export function useStorageVolumes({
  isAdmin = false,
  userId,
  filterUserId,
  hostId,
  hostStoragePoolId,
  virtualMachineId,
  status,
  contentType,
  attachmentState,
  search,
  page: controlledPage,
  perPage = 25,
  enabled = true,
}: UseStorageVolumesOptions = {}) {
  const [internalPage, setInternalPage] = useState(1);
  const page = controlledPage ?? internalPage;
  const trimmedSearch = search?.trim() || undefined;

  const cacheKey = [
    "volumes",
    isAdmin ? "admin" : `u:${userId ?? "anon"}`,
    `fu:${filterUserId ?? "all"}`,
    `h:${hostId ?? "all"}`,
    `pId:${hostStoragePoolId ?? "all"}`,
    `vm:${virtualMachineId ?? "all"}`,
    `st:${status || "all"}`,
    `ct:${contentType || "all"}`,
    `at:${attachmentState || "all"}`,
    `q:${trimmedSearch ?? ""}`,
    `p:${page}`,
    `pp:${perPage}`,
  ].join(":");

  const fetcher = useCallback(async () => {
    const params = {
      user_id: isAdmin ? filterUserId : undefined,
      host_id: hostId,
      host_storage_pool_id: isAdmin ? hostStoragePoolId : undefined,
      virtual_machine_id: virtualMachineId,
      status: status || undefined,
      content_type: contentType || undefined,
      attachment_state: attachmentState,
      search: trimmedSearch,
      page,
      per_page: perPage,
    };

    return isAdmin
      ? volumesApi.listAdminVolumes(params)
      : volumesApi.listVolumes(params);
  }, [
    isAdmin,
    filterUserId,
    hostId,
    hostStoragePoolId,
    virtualMachineId,
    status,
    contentType,
    attachmentState,
    trimmedSearch,
    page,
    perPage,
  ]);

  const { data, loading, error, refetch } = useCachedFetch(
    enabled ? cacheKey : null,
    fetcher,
    { ttlMs: 15_000 }
  );

  const [prevData, setPrevData] = useState(data);
  const [localVolumes, setLocalVolumes] = useState<StorageVolume[]>(
    () => data?.data ?? []
  );

  // Keep local volumes state synchronized with fetched response
  if (prevData !== data) {
    setPrevData(data);
    if (data?.data) {
      setLocalVolumes(data.data);
    }
  }

  useEffect(() => {
    return subscribeToVolumeRealtimeUpdates((updatedVolume) => {
      setLocalVolumes((prev) =>
        mergeVolumeListUpdate(prev, updatedVolume, { page, perPage })
      );
    });
  }, [page, perPage]);

  const meta = data?.meta ?? null;

  return {
    volumes: localVolumes,
    meta,
    page,
    setPage: setInternalPage,
    loading,
    error,
    refetch,
  };
}
