"use client";

import React, { useState } from "react";
import { Loader2, Copy, Check } from "lucide-react";
import { api } from "@/lib/api";
import { useI18n } from "@/lib/i18n/I18nContext";
import { normalizeOtpCode } from "@/lib/auth/twoFactorHelpers";

interface TotpSetupFlowProps {
  initialSetup?: {
    manual_key: string;
    otpauth_uri: string;
    qr_svg_data_uri: string;
  } | null;
  isSwitch?: boolean;
  onConfirmed: (recoveryCodes: string[] | null) => void;
  onCancel: () => void;
}

export function TotpSetupFlow({
  initialSetup = null,
  isSwitch = false,
  onConfirmed,
  onCancel,
}: TotpSetupFlowProps) {
  const { t } = useI18n();
  const [setup, setSetup] = useState(initialSetup);
  const [currentPassword, setCurrentPassword] = useState("");
  const [code, setCode] = useState("");
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [copiedKey, setCopiedKey] = useState(false);

  const handleStart = async (e: React.FormEvent) => {
    e.preventDefault();
    setError(null);
    setLoading(true);
    try {
      const res = await api.startTotpSetup(currentPassword);
      setSetup(res);
      setCurrentPassword("");
    } catch (err: unknown) {
      setError(err instanceof Error ? err.message : t("twoFactorUnknownError"));
    } finally {
      setLoading(false);
    }
  };

  const handleConfirm = async (e: React.FormEvent) => {
    e.preventDefault();
    setError(null);
    setLoading(true);
    try {
      const normalized = normalizeOtpCode(code);
      if (isSwitch) {
        await api.confirmTwoFactorSwitch(normalized);
        setSetup(null);
        onConfirmed(null);
      } else {
        const res = await api.confirmTotpSetup(normalized);
        setSetup(null);
        onConfirmed(res.recovery_codes);
      }
    } catch (err: unknown) {
      setError(err instanceof Error ? err.message : t("twoFactorUnknownError"));
    } finally {
      setLoading(false);
    }
  };

  const handleCopyKey = async () => {
    if (!setup?.manual_key) return;
    try {
      await navigator.clipboard.writeText(setup.manual_key);
      setCopiedKey(true);
      window.setTimeout(() => setCopiedKey(false), 2000);
    } catch {
      // Ignore clipboard failure
    }
  };

  if (!setup) {
    return (
      <form onSubmit={handleStart} className="space-y-4">
        {error && (
          <div className="p-3 rounded-xl bg-red-500/10 border border-red-500/20 text-xs text-red-600 dark:text-red-400">
            {error}
          </div>
        )}
        <div>
          <label className="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1.5">
            {t("twoFactorCurrentPasswordLabel")}
          </label>
          <input
            type="password"
            required
            autoFocus
            value={currentPassword}
            onChange={(e) => setCurrentPassword(e.target.value)}
            className="w-full px-3.5 py-2.5 rounded-xl bg-gray-50 dark:bg-gray-800/60 border border-gray-200 dark:border-gray-700 text-sm text-gray-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-blue-500/50"
          />
        </div>
        <div className="flex justify-end gap-2">
          <button
            type="button"
            onClick={onCancel}
            className="px-4 py-2 rounded-xl text-xs font-medium text-gray-600 dark:text-gray-400 hover:bg-gray-100 dark:hover:bg-gray-800 cursor-pointer"
          >
            {t("twoFactorCancelSetupButton")}
          </button>
          <button
            type="submit"
            disabled={loading}
            className="inline-flex items-center space-x-2 px-4 py-2 rounded-xl bg-blue-600 hover:bg-blue-500 text-white text-xs font-semibold disabled:opacity-50 cursor-pointer"
          >
            {loading && <Loader2 className="w-3.5 h-3.5 animate-spin" />}
            <span>{t("twoFactorContinueButton")}</span>
          </button>
        </div>
      </form>
    );
  }

  return (
    <form onSubmit={handleConfirm} className="space-y-4">
      <p className="text-xs text-gray-600 dark:text-gray-300">{t("twoFactorScanQrHint")}</p>

      <div className="flex justify-center p-4 rounded-2xl bg-white border border-gray-200 dark:border-gray-700">
        {/* eslint-disable-next-line @next/next/no-img-element */}
        <img
          src={setup.qr_svg_data_uri}
          alt={t("twoFactorMethodTotp")}
          width={180}
          height={180}
          className="rounded-lg"
        />
      </div>

      <div className="space-y-1">
        <span className="block text-[11px] font-medium text-gray-500 dark:text-gray-400">
          {t("twoFactorManualKeyLabel")}
        </span>
        <div className="flex items-center gap-2">
          <code className="flex-1 px-3 py-2 rounded-xl bg-gray-100 dark:bg-gray-800 text-xs font-mono text-gray-900 dark:text-gray-100 break-all">
            {setup.manual_key}
          </code>
          <button
            type="button"
            onClick={handleCopyKey}
            className="p-2 rounded-xl bg-gray-100 hover:bg-gray-200 dark:bg-gray-800 dark:hover:bg-gray-700 text-gray-600 dark:text-gray-300 cursor-pointer"
          >
            {copiedKey ? <Check className="w-4 h-4 text-emerald-500" /> : <Copy className="w-4 h-4" />}
          </button>
        </div>
      </div>

      {error && (
        <div className="p-3 rounded-xl bg-red-500/10 border border-red-500/20 text-xs text-red-600 dark:text-red-400">
          {error}
        </div>
      )}

      <div>
        <label className="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1.5">
          {t("twoFactorCodeLabel")}
        </label>
        <input
          type="text"
          inputMode="numeric"
          required
          autoComplete="one-time-code"
          value={code}
          onChange={(e) => setCode(normalizeOtpCode(e.target.value))}
          placeholder="000000"
          className="w-full px-3.5 py-2.5 rounded-xl bg-gray-50 dark:bg-gray-800/60 border border-gray-200 dark:border-gray-700 text-base font-mono tracking-[0.3em] text-center text-gray-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-blue-500/50"
        />
      </div>

      <div className="flex justify-end gap-2">
        <button
          type="button"
          onClick={onCancel}
          className="px-4 py-2 rounded-xl text-xs font-medium text-gray-600 dark:text-gray-400 hover:bg-gray-100 dark:hover:bg-gray-800 cursor-pointer"
        >
          {t("twoFactorCancelSetupButton")}
        </button>
        <button
          type="submit"
          disabled={loading}
          className="inline-flex items-center space-x-2 px-4 py-2 rounded-xl bg-blue-600 hover:bg-blue-500 text-white text-xs font-semibold disabled:opacity-50 cursor-pointer"
        >
          {loading && <Loader2 className="w-3.5 h-3.5 animate-spin" />}
          <span>{t("twoFactorConfirmEnableButton")}</span>
        </button>
      </div>
    </form>
  );
}
