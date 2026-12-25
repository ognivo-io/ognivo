export interface MergePaginatedListOptions<
  T extends { id: number },
  U extends { id: number },
> {
  page: number;
  perPage: number;
  isDeleted: (update: U) => boolean;
  mergeRecord: (prevItem: T, update: U) => T;
  canPrepend?: (update: U) => boolean;
  toNewRecord?: (update: U) => T;
}

/**
 * Merges a real-time WebSocket update into a paginated list while avoiding
 * duplicate list/pagination logic across resources.
 */
export function mergePaginatedListUpdate<
  T extends { id: number },
  U extends { id: number },
>(
  prev: T[],
  update: U,
  options: MergePaginatedListOptions<T, U>
): T[] {
  const deleted = options.isDeleted(update);
  const index = prev.findIndex((item) => item.id === update.id);

  if (index !== -1) {
    if (deleted) {
      return prev.filter((item) => item.id !== update.id);
    }
    const next = [...prev];
    next[index] = options.mergeRecord(next[index], update);
    return next;
  }

  const canPrepend = options.canPrepend ? options.canPrepend(update) : true;
  if (!deleted && canPrepend && options.page === 1) {
    const newRecord = options.toNewRecord
      ? options.toNewRecord(update)
      : (update as unknown as T);
    return [newRecord, ...prev.slice(0, Math.max(0, options.perPage - 1))];
  }

  return prev;
}
