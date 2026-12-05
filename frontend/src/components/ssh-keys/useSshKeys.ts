"use client";

import { useCallback, useMemo } from "react";
import { api, type SshKeyItem } from "@/lib/api";
import { useCachedFetch } from "@/lib/hooks/useCachedFetch";

export interface UseSshKeysParams {
  sessionUserId?: number | null;
  enabled?: boolean;
}

/**
 * Fetches and caches the authenticated customer's stored SSH public keys.
 */
export function useSshKeys({
  sessionUserId = null,
  enabled = true,
}: UseSshKeysParams = {}) {
  const cacheKey = useMemo(() => {
    if (!enabled) return null;
    return `uSession:${sessionUserId ?? "anon"}:ssh-keys`;
  }, [enabled, sessionUserId]);

  const fetcher = useCallback(
    (signal: AbortSignal) => api.getSshKeys({ signal }),
    []
  );

  const {
    data,
    loading,
    error,
    refetch,
    setData,
    clearCache,
  } = useCachedFetch(cacheKey, fetcher, {
    enabled,
    ttlMs: 15000,
  });

  const sshKeys = useMemo<SshKeyItem[]>(() => data?.data ?? [], [data]);

  return {
    sshKeys,
    loading,
    hasLoaded: data !== null,
    error,
    refetch,
    setData,
    clearCache,
  };
}
