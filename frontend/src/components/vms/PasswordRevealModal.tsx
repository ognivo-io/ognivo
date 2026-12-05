"use client";

import React, { useEffect, useState } from "react";
import {
  AlertTriangle,
  Check,
  Copy,
  Eye,
  EyeOff,
  Info,
  KeyRound,
  ShieldAlert,
  X,
} from "lucide-react";
import { useI18n } from "@/lib/i18n/I18nContext";
import { useModalEscape } from "@/lib/hooks/useModalEscape";
import { shouldShowPendingPasswordNotice } from "./accessHelpers";

export interface PasswordRevealData {
  instanceName: string;
  defaultUser: string | null;
  generatedPassword: string | null;
  passwordAlreadyRevealed?: boolean;
  accessStatus?: string | null;
  warnings?: string[];
}

export interface PasswordRevealModalProps {
  data: PasswordRevealData | null;
  onClose: () => void;
}

/**
 * One-time credential reveal modal (`z-[100]`) displaying a generated guest password once
 * or an idempotent-replay notice when the secret was already revealed.
 */
export function PasswordRevealModal({ data, onClose }: PasswordRevealModalProps) {
  const { t } = useI18n();
  const [showPassword, setShowPassword] = useState(false);
  const [copied, setCopied] = useState(false);

  const isReplayOnly = Boolean(
    data && !data.generatedPassword && data.passwordAlreadyRevealed
  );

  // Only allow Escape dismissal for replay notices; active one-time passwords require explicit acknowledgment.
  useModalEscape(
    () => {
      setShowPassword(false);
      setCopied(false);
      onClose();
    },
    Boolean(data && isReplayOnly)
  );

  useEffect(() => {
    if (!copied) return;
    const timer = setTimeout(() => setCopied(false), 2000);
    return () => clearTimeout(timer);
  }, [copied]);

  if (!data) return null;

  const password = data.generatedPassword;
  const showPendingNotice = shouldShowPendingPasswordNotice(data);
  const hasRootCaveat = Boolean(
    password &&
      (data.warnings?.includes("root_ssh_password_may_be_refused") ||
        data.defaultUser === "root")
  );

  const handleClose = () => {
    setShowPassword(false);
    setCopied(false);
    onClose();
  };

  const handleCopy = () => {
    if (!password) return;
    if (typeof navigator !== "undefined" && navigator.clipboard) {
      void navigator.clipboard.writeText(password);
    }
    setCopied(true);
  };

  return (
    <div
      data-testid="password-reveal-modal"
      className="fixed inset-0 z-[100] flex items-center justify-center p-4 bg-black/70 backdrop-blur-sm animate-in fade-in duration-200"
      onClick={(e) => {
        if (e.target === e.currentTarget && isReplayOnly) {
          handleClose();
        }
      }}
    >
      <div className="relative w-full max-w-lg bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-800 rounded-3xl shadow-2xl overflow-hidden">
        {/* Header */}
        <div className="flex items-start justify-between gap-3 px-6 py-5 border-b border-gray-200 dark:border-gray-800 bg-gray-50/70 dark:bg-gray-800/40">
          <div className="flex items-center space-x-3 min-w-0">
            <div
              className={`p-2.5 rounded-xl border flex-shrink-0 ${
                isReplayOnly
                  ? "bg-blue-500/10 border-blue-500/20 text-blue-600 dark:text-blue-400"
                  : "bg-amber-500/10 border-amber-500/20 text-amber-600 dark:text-amber-400"
              }`}
            >
              <KeyRound className="w-5 h-5" />
            </div>
            <div className="min-w-0">
              <h3 className="text-base font-bold text-gray-900 dark:text-white tracking-tight">
                {isReplayOnly ? t("passwordRevealReplayTitle") : t("passwordRevealTitle")}
              </h3>
              <p className="text-xs text-gray-500 dark:text-gray-400 mt-0.5">
                {isReplayOnly
                  ? t("passwordRevealReplaySubtitle")
                  : t("passwordRevealSubtitle")}
              </p>
            </div>
          </div>

          {isReplayOnly && (
            <button
              type="button"
              onClick={handleClose}
              aria-label={t("passwordRevealCloseBtn")}
              className="p-1.5 rounded-xl text-gray-400 hover:text-gray-700 dark:hover:text-gray-200 hover:bg-gray-100 dark:hover:bg-gray-800 transition flex-shrink-0"
            >
              <X className="w-4 h-4" />
            </button>
          )}
        </div>

        {/* Body */}
        <div className="p-6 space-y-4">
          {/* Instance & User Metadata */}
          <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 p-3.5 rounded-2xl bg-gray-50 dark:bg-gray-950/60 border border-gray-200 dark:border-gray-800 text-xs">
            <div className="min-w-0">
              <div className="text-[11px] font-medium text-gray-500 dark:text-gray-400">
                {t("passwordRevealInstanceLabel")}
              </div>
              <div className="font-mono font-semibold text-gray-900 dark:text-white truncate mt-0.5">
                {data.instanceName}
              </div>
            </div>
            <div className="min-w-0">
              <div className="text-[11px] font-medium text-gray-500 dark:text-gray-400">
                {t("passwordRevealDefaultUserLabel")}
              </div>
              <div className="font-mono font-semibold text-gray-900 dark:text-white truncate mt-0.5">
                {data.defaultUser || "—"}
              </div>
            </div>
          </div>

          {isReplayOnly ? (
            <div
              data-testid="password-reveal-replay-notice"
              className="p-4 rounded-2xl bg-blue-500/10 border border-blue-500/25 text-xs text-blue-800 dark:text-blue-200 flex items-start space-x-3 leading-relaxed"
            >
              <Info className="w-4 h-4 text-blue-500 flex-shrink-0 mt-0.5" />
              <span>{t("passwordRevealReplayNotice")}</span>
            </div>
          ) : (
            <>
              {/* One-Time Password Field */}
              <div>
                <label className="block text-xs font-semibold text-gray-700 dark:text-gray-300 mb-1.5">
                  {t("passwordRevealPasswordLabel")}
                </label>
                <div className="flex items-center gap-2">
                  <div className="relative flex-1 min-w-0">
                    <input
                      type={showPassword ? "text" : "password"}
                      readOnly
                      value={password ?? ""}
                      data-testid="password-reveal-value"
                      aria-label={t("passwordRevealPasswordLabel")}
                      className="w-full bg-gray-50 dark:bg-gray-950 border border-gray-300 dark:border-gray-700 rounded-xl pl-3.5 pr-10 py-2.5 text-sm font-mono text-gray-900 dark:text-white focus:outline-none select-all"
                    />
                    <button
                      type="button"
                      onClick={() => setShowPassword((prev) => !prev)}
                      aria-label={
                        showPassword
                          ? t("accessHidePassword")
                          : t("accessShowPassword")
                      }
                      title={
                        showPassword
                          ? t("accessHidePassword")
                          : t("accessShowPassword")
                      }
                      className="absolute right-2.5 top-1/2 -translate-y-1/2 p-1 rounded-lg text-gray-400 hover:text-gray-700 dark:hover:text-gray-200 transition"
                    >
                      {showPassword ? (
                        <EyeOff className="w-4 h-4" />
                      ) : (
                        <Eye className="w-4 h-4" />
                      )}
                    </button>
                  </div>
                  <button
                    type="button"
                    onClick={handleCopy}
                    data-testid="password-reveal-copy-btn"
                    className="inline-flex items-center space-x-1.5 px-3.5 py-2.5 rounded-xl border border-gray-200 dark:border-gray-700 bg-gray-100 dark:bg-gray-800 hover:bg-gray-200 dark:hover:bg-gray-700 text-xs font-semibold text-gray-800 dark:text-gray-200 transition flex-shrink-0"
                  >
                    {copied ? (
                      <>
                        <Check className="w-3.5 h-3.5 text-emerald-500" />
                        <span>{t("passwordRevealCopied")}</span>
                      </>
                    ) : (
                      <>
                        <Copy className="w-3.5 h-3.5" />
                        <span>{t("passwordRevealCopy")}</span>
                      </>
                    )}
                  </button>
                </div>
              </div>

              {/* Permanent-Loss Warning */}
              <div className="p-3.5 rounded-2xl bg-amber-500/10 border border-amber-500/30 text-xs text-amber-800 dark:text-amber-200 flex items-start space-x-2.5 leading-relaxed">
                <AlertTriangle className="w-4 h-4 text-amber-500 flex-shrink-0 mt-0.5" />
                <span>{t("passwordRevealPermanentWarning")}</span>
              </div>

              {/* Pending Activation Notice */}
              {showPendingNotice && (
                <div
                  data-testid="password-reveal-pending-notice"
                  className="p-3.5 rounded-2xl bg-blue-500/10 border border-blue-500/25 text-xs text-blue-800 dark:text-blue-200 flex items-start space-x-2.5 leading-relaxed"
                >
                  <Info className="w-4 h-4 text-blue-500 flex-shrink-0 mt-0.5" />
                  <span>{t("passwordRevealPendingNotice")}</span>
                </div>
              )}

              {/* Root SSH Caveat */}
              {hasRootCaveat && (
                <div
                  data-testid="password-reveal-root-caveat"
                  className="p-3.5 rounded-2xl bg-red-500/10 border border-red-500/25 text-xs text-red-700 dark:text-red-300 flex items-start space-x-2.5 leading-relaxed"
                >
                  <ShieldAlert className="w-4 h-4 text-red-500 flex-shrink-0 mt-0.5" />
                  <span>{t("passwordRevealRootCaveat")}</span>
                </div>
              )}
            </>
          )}
        </div>

        {/* Footer */}
        <div className="px-6 py-4 border-t border-gray-200 dark:border-gray-800 bg-gray-50/50 dark:bg-gray-800/30 flex items-center justify-end">
          <button
            type="button"
            onClick={handleClose}
            data-testid="password-reveal-confirm-btn"
            className="px-5 py-2.5 rounded-xl text-xs font-semibold bg-blue-600 hover:bg-blue-500 text-white shadow-lg shadow-blue-600/25 transition"
          >
            {isReplayOnly
              ? t("passwordRevealCloseBtn")
              : t("passwordRevealConfirmSavedBtn")}
          </button>
        </div>
      </div>
    </div>
  );
}
