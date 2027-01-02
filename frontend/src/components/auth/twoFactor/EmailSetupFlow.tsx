"use client";

import React, { useEffect, useState } from "react";
import { RefreshCw } from "lucide-react";
import { api, ApiError } from "@/lib/api";
import { useI18n } from "@/lib/i18n/I18nContext";
import { computeCooldownSeconds, normalizeOtpCode } from "@/lib/auth/twoFactorHelpers";
import { Alert } from "@/components/ui/Alert";
import { PasswordInput } from "@/components/ui/PasswordInput";
import { TwoFactorFormFooter } from "./TwoFactorFormFooter";
import { TWO_FACTOR_BTN_TERTIARY } from "./twoFactorStyles";

interface EmailSetupFlowProps {
  initialMeta?: {
    masked_email?: string | null;
    resend_available_at?: string | null;
  } | null;
  isSwitch?: boolean;
  onConfirmed: (recoveryCodes: string[] | null) => void;
  onCancel: () => void;
}

export function EmailSetupFlow({
  initialMeta = null,
  isSwitch = false,
  onConfirmed,
  onCancel,
}: EmailSetupFlowProps) {
  const { t } = useI18n();
  const [meta, setMeta] = useState(initialMeta);
  const [currentPassword, setCurrentPassword] = useState("");
  const [code, setCode] = useState("");
  const [loading, setLoading] = useState(false);
  const [resending, setResending] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [cooldown, setCooldown] = useState(() =>
    computeCooldownSeconds(initialMeta?.resend_available_at)
  );

  useEffect(() => {
    if (cooldown <= 0) return;
    const timer = window.setInterval(() => {
      setCooldown((prev) => (prev > 1 ? prev - 1 : 0));
    }, 1000);
    return () => window.clearInterval(timer);
  }, [cooldown]);

  const handleStart = async (e: React.FormEvent) => {
    e.preventDefault();
    setError(null);
    setLoading(true);
    try {
      const res = await api.startEmailTwoFactorSetup(currentPassword);
      setMeta({ masked_email: res.masked_email, resend_available_at: res.resend_available_at });
      setCooldown(computeCooldownSeconds(res.resend_available_at) || 60);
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
        onConfirmed(null);
      } else {
        const res = await api.confirmEmailTwoFactorSetup(normalized);
        onConfirmed(res.recovery_codes);
      }
    } catch (err: unknown) {
      setError(err instanceof Error ? err.message : t("twoFactorUnknownError"));
    } finally {
      setLoading(false);
    }
  };

  const handleResend = async () => {
    if (resending || cooldown > 0) return;
    setError(null);
    setResending(true);
    try {
      const res = await api.resendEmailTwoFactorSetup();
      setCooldown(computeCooldownSeconds(res.resend_available_at) || 60);
    } catch (err: unknown) {
      if (err instanceof ApiError && err.status === 429 && err.retryAfter) {
        setCooldown(err.retryAfter);
      }
      setError(err instanceof Error ? err.message : t("twoFactorUnknownError"));
    } finally {
      setResending(false);
    }
  };

  if (!meta) {
    return (
      <form onSubmit={handleStart} className="space-y-4">
        <Alert variant="warning">{t("twoFactorEmailWeakerWarning")}</Alert>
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
      <p className="text-xs text-gray-600 dark:text-gray-300">
        {`${t("twoFactorChallengeEmailHint")} ${meta.masked_email || ""}`.trim()}
      </p>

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
        leftSlot={
          <button
            type="button"
            disabled={resending || cooldown > 0}
            onClick={handleResend}
            className={TWO_FACTOR_BTN_TERTIARY}
          >
            <RefreshCw className={`w-3.5 h-3.5 ${resending ? "animate-spin" : ""}`} />
            <span>
              {cooldown > 0
                ? `${t("twoFactorResendIn")} ${cooldown}${t("twoFactorSecondsSuffix")}`
                : t("twoFactorResendCode")}
            </span>
          </button>
        }
      />
    </form>
  );
}
