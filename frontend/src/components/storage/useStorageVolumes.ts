"use client";

import { useCallback, useState } from "react";
import { volumesApi, type StorageVolume } from "@/lib/api";
import { useCachedFetch } from "@/lib/hooks/useCachedFetch";

export interface UseStorageVolumesOptions {
  userId?: number;
  virtualMachineId?: number;
  enabled?: boolean;
}

export function useStorageVolumes({ userId, virtualMachineId, enabled = true }: UseStorageVolumesOptions = {}) {
  const [page, setPage] = useState(1);
  const cacheKey = `volumes:${userId ?? "anon"}:vm:${virtualMachineId ?? "all"}:p:${page}`;

  const fetcher = useCallback(async () => {
    const res = await volumesApi.listVolumes({
      virtual_machine_id: virtualMachineId,
      page,
      per_page: 25,
    });
    return res;
  }, [virtualMachineId, page]);

  const { data, loading, error, refetch } = useCachedFetch(
    enabled ? cacheKey : null,
    fetcher,
    { ttlMs: 15_000 }
  );

  const volumes: StorageVolume[] = data?.data ?? [];
  const meta = data?.meta ?? null;

  return {
    volumes,
    meta,
    page,
    setPage,
    loading,
    error,
    refetch,
  };
}
