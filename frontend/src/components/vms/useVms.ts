"use client";

import { useState, useCallback, useMemo } from "react";
import { api, VirtualMachine } from "@/lib/api";
import { useCachedFetch } from "@/lib/hooks/useCachedFetch";
import { mergeVmListUpdate, type VmRealtimeUpdate } from "./vmRealtimeMerge";

export interface UseVmsParams {
  sessionUserId?: number | null;
  userId?: number | null;
  hostId?: number | null;
  status?: string | null;
  search?: string | null;
  perPage?: number;
  enabled?: boolean;
}

export function useVms({
  sessionUserId = null,
  userId = null,
  hostId = null,
  status = null,
  search = null,
  perPage = 10,
  enabled = true,
}: UseVmsParams = {}) {
  const filterKey = JSON.stringify([sessionUserId, userId, hostId, status, search]);
  const [prevFilterKey, setPrevFilterKey] = useState<string>(filterKey);
  const [page, setPage] = useState<number>(1);

  // Reset to page 1 whenever search or filters change
  if (prevFilterKey !== filterKey) {
    setPrevFilterKey(filterKey);
    setPage(1);
  }

  const cacheKey = useMemo(() => {
    if (!enabled) return null;
    return `uSession:${sessionUserId ?? "anon"}:vms:u${userId ?? ""}:h${hostId ?? ""}:s${status ?? ""}:q${search ?? ""}:p${page}:pp${perPage}`;
  }, [enabled, sessionUserId, userId, hostId, status, search, page, perPage]);

  const fetcher = useCallback(
    (signal: AbortSignal) =>
      api.getVms(
        {
          user_id: userId,
          host_id: hostId,
          status: status || null,
          search: search?.trim() || null,
          page,
          per_page: perPage,
        },
        { signal }
      ),
    [userId, hostId, status, search, page, perPage]
  );

  const {
    data: vmsRes,
    loading,
    refetch,
    clearCache,
  } = useCachedFetch(cacheKey, fetcher, {
    enabled,
    ttlMs: 10000,
  });

  const [prevVmsRes, setPrevVmsRes] = useState(vmsRes);
  const [localVms, setLocalVms] = useState<VirtualMachine[]>(() => vmsRes?.data ?? []);

  // Keep local VMs state synchronized with fetched response
  if (prevVmsRes !== vmsRes) {
    setPrevVmsRes(vmsRes);
    if (vmsRes?.data) {
      setLocalVms(vmsRes.data);
    }
  }

  const meta = useMemo(() => {
    return {
      current_page: vmsRes?.meta?.current_page ?? vmsRes?.current_page ?? page,
      last_page: vmsRes?.meta?.last_page ?? vmsRes?.last_page ?? 1,
      total: vmsRes?.meta?.total ?? vmsRes?.total ?? localVms.length,
    };
  }, [vmsRes, page, localVms.length]);

  /**
   * Merges real-time WebSocket VM state changes or compact deltas into local collection.
   */
  const mergeVmUpdate = useCallback(
    (updatedVm: VmRealtimeUpdate) => {
      setLocalVms((prev) => mergeVmListUpdate(prev, updatedVm, { page, perPage }));
    },
    [page, perPage]
  );

  return {
    vms: localVms,
    loading,
    page,
    setPage,
    meta,
    refetch,
    clearCache,
    mergeVmUpdate,
    setVms: setLocalVms,
  };
}
