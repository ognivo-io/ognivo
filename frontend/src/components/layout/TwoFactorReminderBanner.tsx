"use client";

import React, { useSyncExternalStore } from "react";
import { ShieldAlert, X } from "lucide-react";
import { useAuth } from "@/lib/auth/AuthContext";
import { useI18n } from "@/lib/i18n/I18nContext";

const STORAGE_KEY_PREFIX = "ognivo.two_factor_reminder_dismissed.";
const dismissListeners = new Set<() => void>();

function getStorageKey(userId: number): string {
  return `${STORAGE_KEY_PREFIX}${userId}`;
}

function subscribeDismiss(listener: () => void): () => void {
  dismissListeners.add(listener);
  if (typeof window === "undefined") {
    return () => {
      dismissListeners.delete(listener);
    };
  }
  const handleStorage = (event: StorageEvent) => {
    if (event.key && event.key.startsWith(STORAGE_KEY_PREFIX)) {
      listener();
    }
  };
  window.addEventListener("storage", handleStorage);
  return () => {
    dismissListeners.delete(listener);
    window.removeEventListener("storage", handleStorage);
  };
}

function readDismissed(userId: number | null): boolean {
  if (userId === null || typeof window === "undefined") {
    return true;
  }
  try {
    return window.localStorage.getItem(getStorageKey(userId)) === "1";
  } catch {
    return false;
  }
}

function markDismissed(userId: number): void {
  try {
    window.localStorage.setItem(getStorageKey(userId), "1");
  } catch {
    // Ignore storage errors (e.g., private mode quota restrictions)
  }
  dismissListeners.forEach((listener) => listener());
}

export interface TwoFactorReminderBannerProps {
  onEnableTwoFactor: () => void;
}

export function TwoFactorReminderBanner({
  onEnableTwoFactor,
}: TwoFactorReminderBannerProps) {
  const { user, isAdmin, impersonating } = useAuth();
  const { t } = useI18n();

  const userId = user?.id ?? null;
  const dismissed = useSyncExternalStore(
    subscribeDismiss,
    () => readDismissed(userId),
    () => true
  );

  if (!user || impersonating || user.two_factor_enabled !== false) {
    return null;
  }

  if (!isAdmin && dismissed) {
    return null;
  }

  return (
    <div
      role="status"
      className={
        isAdmin
          ? "bg-amber-50 dark:bg-amber-950/60 border-b border-amber-200 dark:border-amber-800/70 text-amber-950 dark:text-amber-100 px-4 sm:px-6 py-2 flex items-center justify-between gap-3 transition-all"
          : "bg-blue-50 dark:bg-blue-950/50 border-b border-blue-200 dark:border-blue-800/60 text-blue-950 dark:text-blue-100 px-4 sm:px-6 py-2 flex items-center justify-between gap-3 transition-all"
      }
    >
      <div className="flex items-center gap-2 min-w-0">
        <ShieldAlert
          className={
            isAdmin
              ? "w-4 h-4 flex-shrink-0 text-amber-600 dark:text-amber-400"
              : "w-4 h-4 flex-shrink-0 text-blue-600 dark:text-blue-400"
          }
        />
        <span className="text-xs sm:text-sm font-medium">
          {isAdmin ? t("twoFactorReminderAdminMessage") : t("twoFactorReminderUserMessage")}
        </span>
      </div>

      <div className="flex items-center gap-2 flex-shrink-0">
        <button
          type="button"
          onClick={onEnableTwoFactor}
          className={
            isAdmin
              ? "px-3 py-1 bg-amber-600 hover:bg-amber-700 text-white rounded-lg text-xs font-semibold shadow-sm transition cursor-pointer whitespace-nowrap"
              : "px-3 py-1 bg-blue-600 hover:bg-blue-700 text-white rounded-lg text-xs font-semibold shadow-sm transition cursor-pointer whitespace-nowrap"
          }
        >
          {t("twoFactorReminderEnableAction")}
        </button>

        {!isAdmin && (
          <button
            type="button"
            onClick={() => markDismissed(user.id)}
            aria-label={t("twoFactorReminderDismissLabel")}
            title={t("twoFactorReminderDismissLabel")}
            className="p-1 rounded-md text-blue-700 dark:text-blue-300 hover:bg-blue-100 dark:hover:bg-blue-900/60 transition cursor-pointer"
          >
            <X className="w-4 h-4" />
          </button>
        )}
      </div>
    </div>
  );
}
