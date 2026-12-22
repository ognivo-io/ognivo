"use client";

import React, { useState } from "react";
import { Loader2, ShieldCheck, KeyRound, ArrowLeftRight, ShieldOff, Mail } from "lucide-react";
import { api, type TwoFactorMethod, type TwoFactorStatusResponse } from "@/lib/api";
import { useI18n } from "@/lib/i18n/I18nContext";
import { normalizeOtpCode, normalizeRecoveryCode } from "@/lib/auth/twoFactorHelpers";
import { TotpSetupFlow } from "./TotpSetupFlow";
import { EmailSetupFlow } from "./EmailSetupFlow";

type ManageAction = "none" | "regenerate" | "switch" | "disable";

interface TwoFactorManagePanelProps {
  status: TwoFactorStatusResponse;
  onRefresh: () => Promise<void>;
  onRecoveryCodesGenerated: (codes: string[]) => void;
  onNotify: (message: string) => void;
}

export function TwoFactorManagePanel({
  status,
  onRefresh,
  onRecoveryCodesGenerated,
  onNotify,
}: TwoFactorManagePanelProps) {
  const { t } = useI18n();
  const [action, setAction] = useState<ManageAction>("none");
  const [currentPassword, setCurrentPassword] = useState("");
  const [code, setCode] = useState("");
  const [useRecovery, setUseRecovery] = useState(false);
  const [loading, setLoading] = useState(false);
  const [sendingEmail, setSendingEmail] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [switchTotpSetup, setSwitchTotpSetup] = useState<{
    manual_key: string;
    otpauth_uri: string;
    qr_svg_data_uri: string;
  } | null>(null);
  const [switchEmailMeta, setSwitchEmailMeta] = useState<{
    masked_email?: string | null;
    resend_available_at?: string | null;
  } | null>(null);

  const activeMethod: TwoFactorMethod = status.method ?? "totp";
  const targetMethod: TwoFactorMethod = activeMethod === "totp" ? "email" : "totp";
  const canSwitchToEmail = targetMethod !== "email" || status.smtp_configured;

  const resetForm = () => {
    setAction("none");
    setCurrentPassword("");
    setCode("");
    setUseRecovery(false);
    setError(null);
    setSwitchTotpSetup(null);
    setSwitchEmailMeta(null);
  };

  const handleSendEmailCode = async () => {
    setError(null);
    setSendingEmail(true);
    try {
      await api.requestSensitiveActionEmailCode();
      onNotify(t("twoFactorCodeSent"));
    } catch (err: unknown) {
      setError(err instanceof Error ? err.message : t("twoFactorUnknownError"));
    } finally {
      setSendingEmail(false);
    }
  };

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    setError(null);
    setLoading(true);
    const payload = {
      current_password: currentPassword,
      ...(useRecovery
        ? { recovery_code: normalizeRecoveryCode(code) }
        : { code: normalizeOtpCode(code) }),
    };

    try {
      if (action === "regenerate") {
        const res = await api.regenerateRecoveryCodes(payload);
        resetForm();
        onRecoveryCodesGenerated(res.recovery_codes);
        onNotify(t("twoFactorRegeneratedSuccess"));
      } else if (action === "disable") {
        await api.disableTwoFactor(payload);
        resetForm();
        await onRefresh();
        onNotify(t("twoFactorDisabledSuccess"));
      } else if (action === "switch") {
        const res = await api.startTwoFactorSwitch({
          ...payload,
          target_method: targetMethod,
        });
        if (targetMethod === "totp" && res.manual_key && res.otpauth_uri && res.qr_svg_data_uri) {
          setSwitchTotpSetup({
            manual_key: res.manual_key,
            otpauth_uri: res.otpauth_uri,
            qr_svg_data_uri: res.qr_svg_data_uri,
          });
        } else {
          setSwitchEmailMeta({
            masked_email: res.masked_email,
            resend_available_at: res.resend_available_at,
          });
        }
      }
    } catch (err: unknown) {
      setError(err instanceof Error ? err.message : t("twoFactorUnknownError"));
    } finally {
      setLoading(false);
    }
  };

  if (switchTotpSetup) {
    return (
      <TotpSetupFlow
        initialSetup={switchTotpSetup}
        isSwitch
        onConfirmed={async () => {
          resetForm();
          await onRefresh();
          onNotify(t("twoFactorSwitchedSuccess"));
        }}
        onCancel={async () => {
          await api.cancelPendingTwoFactor().catch(() => undefined);
          resetForm();
        }}
      />
    );
  }

  if (switchEmailMeta) {
    return (
      <EmailSetupFlow
        initialMeta={switchEmailMeta}
        isSwitch
        onConfirmed={async () => {
          resetForm();
          await onRefresh();
          onNotify(t("twoFactorSwitchedSuccess"));
        }}
        onCancel={async () => {
          await api.cancelPendingTwoFactor().catch(() => undefined);
          resetForm();
        }}
      />
    );
  }

  return (
    <div className="space-y-4">
      <div className="p-4 rounded-2xl bg-emerald-500/10 border border-emerald-500/20 flex items-center justify-between">
        <div className="flex items-center space-x-3">
          <ShieldCheck className="w-5 h-5 text-emerald-600 dark:text-emerald-400" />
          <div>
            <p className="text-xs font-semibold text-gray-900 dark:text-white">
              {t("twoFactorActiveMethodLabel")}:{" "}
              {activeMethod === "totp" ? t("twoFactorMethodTotp") : t("twoFactorMethodEmail")}
            </p>
            <p className="text-[11px] text-gray-600 dark:text-gray-400">
              {t("twoFactorRemainingCodesLabel")}: {status.recovery_codes_remaining}
            </p>
          </div>
        </div>
      </div>

      {action === "none" ? (
        <div className="flex flex-wrap gap-2">
          <button
            type="button"
            onClick={() => setAction("regenerate")}
            className="inline-flex items-center space-x-1.5 px-3.5 py-2 rounded-xl bg-gray-100 hover:bg-gray-200 dark:bg-gray-800 dark:hover:bg-gray-700 text-gray-700 dark:text-gray-200 text-xs font-medium transition cursor-pointer"
          >
            <KeyRound className="w-3.5 h-3.5" />
            <span>{t("twoFactorRegenerateCodesButton")}</span>
          </button>

          {canSwitchToEmail && (
            <button
              type="button"
              onClick={() => setAction("switch")}
              className="inline-flex items-center space-x-1.5 px-3.5 py-2 rounded-xl bg-blue-500/10 hover:bg-blue-500/20 text-blue-600 dark:text-blue-400 text-xs font-medium transition cursor-pointer"
            >
              <ArrowLeftRight className="w-3.5 h-3.5" />
              <span>
                {t("twoFactorSwitchMethodButton")} (
                {targetMethod === "totp" ? t("twoFactorMethodTotpShort") : t("twoFactorMethodEmailShort")}
                )
              </span>
            </button>
          )}

          <button
            type="button"
            onClick={() => setAction("disable")}
            className="inline-flex items-center space-x-1.5 px-3.5 py-2 rounded-xl bg-red-500/10 hover:bg-red-500/20 text-red-600 dark:text-red-400 text-xs font-medium transition cursor-pointer"
          >
            <ShieldOff className="w-3.5 h-3.5" />
            <span>{t("twoFactorDisableButton")}</span>
          </button>
        </div>
      ) : (
        <form onSubmit={handleSubmit} className="space-y-3 p-4 rounded-2xl border border-gray-200 dark:border-gray-800 bg-gray-50/50 dark:bg-gray-900/40">
          <div className="space-y-1">
            <h3 className="text-xs font-bold text-gray-900 dark:text-white">
              {action === "regenerate"
                ? t("twoFactorRegenerateCodesTitle")
                : action === "switch"
                  ? t("twoFactorSwitchMethodTitle")
                  : t("twoFactorDisableTitle")}
            </h3>
            <p className="text-[11px] text-gray-600 dark:text-gray-400">
              {action === "regenerate"
                ? t("twoFactorRegenerateCodesDesc")
                : action === "switch"
                  ? t("twoFactorSwitchKeepsCodesNote")
                  : t("twoFactorDisableWarning")}
            </p>
          </div>

          {error && (
            <div className="p-2.5 rounded-xl bg-red-500/10 border border-red-500/20 text-xs text-red-600 dark:text-red-400">
              {error}
            </div>
          )}

          <div>
            <label className="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1">
              {t("twoFactorCurrentPasswordLabel")}
            </label>
            <input
              type="password"
              required
              value={currentPassword}
              onChange={(e) => setCurrentPassword(e.target.value)}
              className="w-full px-3 py-2 rounded-xl bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 text-xs text-gray-900 dark:text-white"
            />
          </div>

          <div>
            <div className="flex items-center justify-between mb-1">
              <label className="text-xs font-medium text-gray-700 dark:text-gray-300">
                {useRecovery ? t("twoFactorRecoveryCodeLabel") : t("twoFactorCodeLabel")}
              </label>
              <button
                type="button"
                onClick={() => {
                  setUseRecovery((prev) => !prev);
                  setCode("");
                }}
                className="text-[11px] text-blue-600 dark:text-blue-400 hover:underline cursor-pointer"
              >
                {useRecovery ? t("twoFactorUseVerificationCode") : t("twoFactorUseRecoveryCode")}
              </button>
            </div>
            <input
              type="text"
              required
              autoComplete="one-time-code"
              value={code}
              onChange={(e) => setCode(e.target.value)}
              placeholder={useRecovery ? "XXXX-XXXX-XXXX" : "000000"}
              className="w-full px-3 py-2 rounded-xl bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 text-xs font-mono text-gray-900 dark:text-white"
            />
            {activeMethod === "email" && !useRecovery && (
              <button
                type="button"
                disabled={sendingEmail}
                onClick={handleSendEmailCode}
                className="mt-1.5 inline-flex items-center space-x-1 text-[11px] text-blue-600 dark:text-blue-400 hover:underline cursor-pointer"
              >
                <Mail className="w-3 h-3" />
                <span>{t("twoFactorSendEmailCodeButton")}</span>
              </button>
            )}
          </div>

          <div className="flex justify-end gap-2 pt-1">
            <button
              type="button"
              onClick={resetForm}
              className="px-3.5 py-2 rounded-xl text-xs font-medium text-gray-600 dark:text-gray-400 hover:bg-gray-100 dark:hover:bg-gray-800 cursor-pointer"
            >
              {t("twoFactorCancelSetupButton")}
            </button>
            <button
              type="submit"
              disabled={loading}
              className={`inline-flex items-center space-x-1.5 px-4 py-2 rounded-xl text-white text-xs font-semibold disabled:opacity-50 cursor-pointer ${
                action === "disable"
                  ? "bg-red-600 hover:bg-red-500"
                  : "bg-blue-600 hover:bg-blue-500"
              }`}
            >
              {loading && <Loader2 className="w-3.5 h-3.5 animate-spin" />}
              <span>{t("twoFactorConfirmActionButton")}</span>
            </button>
          </div>
        </form>
      )}
    </div>
  );
}
