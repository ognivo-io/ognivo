"use client";

import React, { useEffect, useState } from "react";
import { ShieldCheck, Mail, KeyRound, Loader2, AlertCircle, RefreshCw, ArrowLeft } from "lucide-react";
import { api, ApiError, type TwoFactorMethod } from "@/lib/api";
import { useI18n } from "@/lib/i18n/I18nContext";
import {
  computeCooldownSeconds,
  isChallengeExpiredCode,
  isEmailSendFailedCode,
  normalizeOtpCode,
  normalizeRecoveryCode,
} from "@/lib/auth/twoFactorHelpers";

export interface PendingTwoFactorChallenge {
  method: TwoFactorMethod;
  maskedEmail?: string | null;
  expiresAt?: string | null;
  resendAvailableAt?: string | null;
  emailSendFailed?: boolean;
}

interface TwoFactorChallengeStepProps {
  challenge: PendingTwoFactorChallenge;
  onSuccess: () => Promise<void>;
  onCancel: () => void;
}

export function TwoFactorChallengeStep({
  challenge,
  onSuccess,
  onCancel,
}: TwoFactorChallengeStepProps) {
  const { t } = useI18n();
  const [useRecovery, setUseRecovery] = useState(false);
  const [code, setCode] = useState("");
  const [recoveryCode, setRecoveryCode] = useState("");
  const [submitting, setSubmitting] = useState(false);
  const [resending, setResending] = useState(false);
  const [error, setError] = useState<string | null>(
    challenge.emailSendFailed ? t("twoFactorEmailSendFailedNotice") : null
  );
  const [infoMessage, setInfoMessage] = useState<string | null>(null);
  const [cooldown, setCooldown] = useState(() =>
    computeCooldownSeconds(challenge.resendAvailableAt)
  );

  useEffect(() => {
    if (cooldown <= 0) {
      return;
    }

    const timer = window.setInterval(() => {
      setCooldown((prev) => (prev > 1 ? prev - 1 : 0));
    }, 1000);

    return () => window.clearInterval(timer);
  }, [cooldown]);

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    setError(null);
    setInfoMessage(null);
    setSubmitting(true);

    try {
      if (useRecovery) {
        await api.verifyTwoFactorLogin({ recovery_code: normalizeRecoveryCode(recoveryCode) });
      } else {
        await api.verifyTwoFactorLogin({ code: normalizeOtpCode(code) });
      }

      await onSuccess();
    } catch (err: unknown) {
      if (err instanceof ApiError && isChallengeExpiredCode(err.code)) {
        setError(t("twoFactorChallengeExpiredNotice"));
      } else if (err instanceof Error) {
        setError(err.message);
      } else {
        setError(t("twoFactorUnknownError"));
      }
    } finally {
      setSubmitting(false);
    }
  };

  const handleResend = async () => {
    if (resending || cooldown > 0) {
      return;
    }

    setError(null);
    setInfoMessage(null);
    setResending(true);

    try {
      const res = await api.resendTwoFactorLoginEmail();
      setCooldown(computeCooldownSeconds(res.resend_available_at) || 60);
      setInfoMessage(t("twoFactorCodeSent"));
    } catch (err: unknown) {
      if (err instanceof ApiError && err.status === 429 && err.retryAfter) {
        setCooldown(err.retryAfter);
      }
      if (err instanceof ApiError && isEmailSendFailedCode(err.code)) {
        setError(t("twoFactorEmailSendFailedNotice"));
      } else if (err instanceof ApiError && isChallengeExpiredCode(err.code)) {
        setError(t("twoFactorChallengeExpiredNotice"));
      } else if (err instanceof Error) {
        setError(err.message);
      } else {
        setError(t("twoFactorUnknownError"));
      }
    } finally {
      setResending(false);
    }
  };

  const handleCancel = async () => {
    try {
      await api.cancelTwoFactorLogin();
    } catch {
      // Ignore network errors when clearing pending challenge
    }
    onCancel();
  };

  const isEmail = challenge.method === "email";

  return (
    <div className="space-y-5" data-testid="two-factor-challenge-step">
      <div className="text-center space-y-1.5">
        <div className="inline-flex items-center justify-center w-11 h-11 rounded-2xl bg-blue-500/10 text-blue-600 dark:text-blue-400 mx-auto">
          {useRecovery ? (
            <KeyRound className="w-5 h-5" />
          ) : isEmail ? (
            <Mail className="w-5 h-5" />
          ) : (
            <ShieldCheck className="w-5 h-5" />
          )}
        </div>
        <h2 className="text-lg font-bold text-gray-900 dark:text-white">
          {t("twoFactorChallengeTitle")}
        </h2>
        <p className="text-xs text-gray-500 dark:text-gray-400">
          {useRecovery
            ? t("twoFactorChallengeRecoveryHint")
            : isEmail
              ? `${t("twoFactorChallengeEmailHint")} ${challenge.maskedEmail || ""}`.trim()
              : t("twoFactorChallengeTotpHint")}
        </p>
      </div>

      {error && (
        <div
          role="alert"
          className="flex items-start space-x-2.5 p-3 rounded-xl bg-red-50 dark:bg-red-500/10 border border-red-200 dark:border-red-500/20 text-xs text-red-700 dark:text-red-300"
        >
          <AlertCircle className="w-4 h-4 shrink-0 mt-0.5" />
          <span>{error}</span>
        </div>
      )}

      {infoMessage && (
        <div className="p-3 rounded-xl bg-emerald-50 dark:bg-emerald-500/10 border border-emerald-200 dark:border-emerald-500/20 text-xs text-emerald-700 dark:text-emerald-300">
          {infoMessage}
        </div>
      )}

      <form onSubmit={handleSubmit} className="space-y-4">
        {useRecovery ? (
          <div>
            <label className="block text-xs font-semibold text-gray-700 dark:text-gray-300 mb-1.5">
              {t("twoFactorRecoveryCodeLabel")}
            </label>
            <input
              type="text"
              required
              autoFocus
              autoComplete="one-time-code"
              value={recoveryCode}
              onChange={(e) => setRecoveryCode(e.target.value)}
              placeholder="XXXX-XXXX-XXXX"
              className="w-full px-3.5 py-2.5 rounded-xl bg-gray-50 dark:bg-gray-950/60 border border-gray-200 dark:border-gray-700 text-sm font-mono tracking-wider text-center text-gray-900 dark:text-white focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none transition"
            />
          </div>
        ) : (
          <div>
            <label className="block text-xs font-semibold text-gray-700 dark:text-gray-300 mb-1.5">
              {t("twoFactorCodeLabel")}
            </label>
            <input
              type="text"
              inputMode="numeric"
              required
              autoFocus
              autoComplete="one-time-code"
              maxLength={8}
              value={code}
              onChange={(e) => setCode(normalizeOtpCode(e.target.value))}
              placeholder="000000"
              className="w-full px-3.5 py-2.5 rounded-xl bg-gray-50 dark:bg-gray-950/60 border border-gray-200 dark:border-gray-700 text-lg font-mono tracking-[0.35em] text-center text-gray-900 dark:text-white focus:ring-2 focus:ring-blue-500 focus:border-blue-500 outline-none transition"
            />
          </div>
        )}

        <button
          type="submit"
          disabled={submitting}
          className="w-full flex items-center justify-center space-x-2 py-2.5 rounded-xl bg-blue-600 hover:bg-blue-500 disabled:opacity-60 text-white text-sm font-semibold shadow-md shadow-blue-500/20 transition"
        >
          {submitting && <Loader2 className="w-4 h-4 animate-spin" />}
          <span>{t("twoFactorVerifyButton")}</span>
        </button>
      </form>

      <div className="flex flex-col items-center gap-2 pt-1 text-xs">
        {isEmail && !useRecovery && (
          <button
            type="button"
            disabled={resending || cooldown > 0}
            onClick={handleResend}
            className="inline-flex items-center space-x-1.5 text-blue-600 dark:text-blue-400 hover:underline disabled:opacity-50 disabled:no-underline cursor-pointer"
          >
            <RefreshCw className={`w-3.5 h-3.5 ${resending ? "animate-spin" : ""}`} />
            <span>
              {cooldown > 0
                ? `${t("twoFactorResendIn")} ${cooldown}${t("twoFactorSecondsSuffix")}`
                : t("twoFactorResendCode")}
            </span>
          </button>
        )}

        <button
          type="button"
          onClick={() => {
            setUseRecovery((prev) => !prev);
            setError(null);
            setInfoMessage(null);
          }}
          className="text-gray-600 dark:text-gray-400 hover:text-gray-900 dark:hover:text-white hover:underline cursor-pointer"
        >
          {useRecovery ? t("twoFactorUseVerificationCode") : t("twoFactorUseRecoveryCode")}
        </button>

        <button
          type="button"
          onClick={handleCancel}
          className="inline-flex items-center space-x-1 text-gray-500 dark:text-gray-400 hover:text-gray-800 dark:hover:text-gray-200 pt-1 cursor-pointer"
        >
          <ArrowLeft className="w-3.5 h-3.5" />
          <span>{t("twoFactorCancelLogin")}</span>
        </button>
      </div>
    </div>
  );
}
