"use client";

import React, { useState } from "react";
import { Copy, Check } from "lucide-react";
import { api } from "@/lib/api";
import { useI18n } from "@/lib/i18n/I18nContext";
import { useCopyFeedback } from "@/lib/hooks/useCopyFeedback";
import { normalizeOtpCode } from "@/lib/auth/twoFactorHelpers";
import { Alert } from "@/components/ui/Alert";
import { PasswordInput } from "@/components/ui/PasswordInput";
import { TwoFactorFormFooter } from "./TwoFactorFormFooter";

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
  const { copied: copiedKey, copy } = useCopyFeedback();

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
    await copy(setup.manual_key);
  };

  if (!setup) {
    return (
      <form onSubmit={handleStart} className="space-y-4">
        <Alert variant="error">{error}</Alert>
        <div>
          <label className="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1.5">
            {t("twoFactorCurrentPasswordLabel")}
          </label>
          <PasswordInput
            required
            autoFocus
            value={currentPassword}
            onChange={(e) => setCurrentPassword(e.target.value)}
          />
        </div>
        <TwoFactorFormFooter
          cancelLabel={t("twoFactorCancelSetupButton")}
          submitLabel={t("twoFactorContinueButton")}
          onCancel={onCancel}
          loading={loading}
        />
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
            title={copiedKey ? t("copied") : t("twoFactorCopyKey")}
            aria-label={copiedKey ? t("copied") : t("twoFactorCopyKey")}
            className="inline-flex items-center gap-1.5 px-3 py-2 rounded-xl border border-gray-200 dark:border-gray-700 bg-gray-100 dark:bg-gray-800 hover:bg-gray-200 dark:hover:bg-gray-700 text-xs font-semibold text-gray-800 dark:text-gray-200 transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-500/40 shrink-0 cursor-pointer"
          >
            {copiedKey ? <Check className="w-3.5 h-3.5 text-emerald-500" /> : <Copy className="w-3.5 h-3.5" />}
            <span>{copiedKey ? t("copied") : t("twoFactorCopyKey")}</span>
          </button>
        </div>
      </div>

      <Alert variant="error">{error}</Alert>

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

      <TwoFactorFormFooter
        cancelLabel={t("twoFactorCancelSetupButton")}
        submitLabel={t("twoFactorConfirmEnableButton")}
        onCancel={onCancel}
        loading={loading}
      />
    </form>
  );
}
