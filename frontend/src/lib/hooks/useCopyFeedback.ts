"use client";

import { useCallback, useEffect, useRef, useState } from "react";

export const DEFAULT_COPY_FEEDBACK_MS = 2000;
export const DEFAULT_COPY_KEY = "__default__";

export interface CopyFeedbackTimerScheduler {
  setTimeout: (callback: () => void, delayMs: number) => unknown;
  clearTimeout: (handle: unknown) => void;
}

export interface CopyFeedbackController {
  getCopiedKey: () => string | null;
  markCopied: (key?: string) => void;
  reset: () => void;
  dispose: () => void;
}

const defaultScheduler: CopyFeedbackTimerScheduler = {
  setTimeout: (callback, delayMs) => setTimeout(callback, delayMs),
  clearTimeout: (handle) => clearTimeout(handle as ReturnType<typeof setTimeout>),
};

/**
 * Pure controller for timed copy-feedback state.
 * Resets any previous timer when re-triggered or switched to a new key,
 * and cancels pending timers on reset or dispose.
 */
export function createCopyFeedbackController(options: {
  durationMs?: number;
  onChange: (copiedKey: string | null) => void;
  scheduler?: CopyFeedbackTimerScheduler;
}): CopyFeedbackController {
  const durationMs = options.durationMs ?? DEFAULT_COPY_FEEDBACK_MS;
  const scheduler = options.scheduler ?? defaultScheduler;

  let currentKey: string | null = null;
  let timerHandle: unknown = null;
  let disposed = false;

  const clearTimer = () => {
    if (timerHandle !== null) {
      scheduler.clearTimeout(timerHandle);
      timerHandle = null;
    }
  };

  const setKey = (nextKey: string | null) => {
    if (disposed || currentKey === nextKey) return;
    currentKey = nextKey;
    options.onChange(nextKey);
  };

  return {
    getCopiedKey: () => currentKey,

    markCopied: (key: string = DEFAULT_COPY_KEY) => {
      if (disposed) return;
      clearTimer();
      setKey(key);
      timerHandle = scheduler.setTimeout(() => {
        timerHandle = null;
        setKey(null);
      }, durationMs);
    },

    reset: () => {
      clearTimer();
      setKey(null);
    },

    dispose: () => {
      disposed = true;
      clearTimer();
      currentKey = null;
    },
  };
}

/**
 * Hook for timed copy-to-clipboard feedback supporting both boolean and keyed modes.
 * Automatically replaces prior timers on rapid clicks / key switches and clears on unmount.
 */
export function useCopyFeedback(durationMs: number = DEFAULT_COPY_FEEDBACK_MS) {
  const [copiedKey, setCopiedKey] = useState<string | null>(null);
  const controllerRef = useRef<CopyFeedbackController | null>(null);

  if (controllerRef.current === null) {
    controllerRef.current = createCopyFeedbackController({
      durationMs,
      onChange: setCopiedKey,
    });
  }

  useEffect(() => {
    const controller = createCopyFeedbackController({
      durationMs,
      onChange: setCopiedKey,
    });
    controllerRef.current = controller;

    return () => {
      controller.dispose();
      if (controllerRef.current === controller) {
        controllerRef.current = null;
      }
    };
  }, [durationMs]);

  const markCopied = useCallback((key?: string) => {
    controllerRef.current?.markCopied(key);
  }, []);

  const reset = useCallback(() => {
    controllerRef.current?.reset();
  }, []);

  const copy = useCallback(async (text: string, key?: string): Promise<boolean> => {
    try {
      if (typeof navigator === "undefined" || !navigator.clipboard?.writeText) {
        controllerRef.current?.reset();
        return false;
      }
      await navigator.clipboard.writeText(text);
      controllerRef.current?.markCopied(key);
      return true;
    } catch {
      controllerRef.current?.reset();
      return false;
    }
  }, []);

  return {
    copied: copiedKey !== null,
    copiedKey,
    markCopied,
    copy,
    reset,
  };
}
