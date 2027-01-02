"use client";

import React, { useState } from "react";
import { Loader2, ShieldCheck, KeyRound, ArrowLeftRight, ShieldOff, Mail } from "lucide-react";
import { api, type TwoFactorMethod, type TwoFactorStatusResponse } from "@/lib/api";
import { useI18n } from "@/lib/i18n/I18nContext";
import { normalizeOtpCode, normalizeRecoveryCode } from "@/lib/auth/twoFactorHelpers";
import { Alert } from "@/components/ui/Alert";
import { PasswordInput } from "@/components/ui/PasswordInput";
import { TwoFactorFormFooter } from "./TwoFactorFormFooter";
import { TotpSetupFlow } from "./TotpSetupFlow";
import { EmailSetupFlow } from "./EmailSetupFlow";
import {
  TWO_FACTOR_BTN_ACTION_DANGER,
  TWO_FACTOR_BTN_ACTION_PRIMARY,
  TWO_FACTOR_BTN_SECONDARY,
  TWO_FACTOR_BTN_TERTIARY,
  TWO_FACTOR_INPUT,
} from "./twoFactorStyles";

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
        <div className="flex flex-wrap items-center justify-between gap-2 pt-1">
          <div className="flex flex-wrap items-center gap-2">
            <button
              type="button"
              onClick={() => setAction("regenerate")}
              className={`${TWO_FACTOR_BTN_SECONDARY} px-3.5`}
            >
              <KeyRound className="w-3.5 h-3.5" />
              <span>{t("twoFactorRegenerateCodesButton")}</span>
            </button>

            {canSwitchToEmail && (
              <button
                type="button"
                onClick={() => setAction("switch")}
                className={TWO_FACTOR_BTN_ACTION_PRIMARY}
              >
                <ArrowLeftRight className="w-3.5 h-3.5" />
                <span>
                  {t("twoFactorSwitchMethodButton")} (
                  {targetMethod === "totp" ? t("twoFactorMethodTotpShort") : t("twoFactorMethodEmailShort")}
                  )
                </span>
              </button>
            )}
          </div>

          <button
            type="button"
            onClick={() => setAction("disable")}
            className={TWO_FACTOR_BTN_ACTION_DANGER}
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

          <Alert variant="error">{error}</Alert>

          <div>
            <label className="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1">
              {t("twoFactorCurrentPasswordLabel")}
            </label>
            <PasswordInput
              required
              iconSize="sm"
              value={currentPassword}
              onChange={(e) => setCurrentPassword(e.target.value)}
              className="py-2 text-xs bg-white dark:bg-gray-800"
            />
          </div>

          <div>
            <div className="flex items-center justify-between gap-2 mb-1.5">
              <label className="text-xs font-medium text-gray-700 dark:text-gray-300">
                {useRecovery ? t("twoFactorRecoveryCodeLabel") : t("twoFactorCodeLabel")}
              </label>
              <button
                type="button"
                onClick={() => {
                  setUseRecovery((prev) => !prev);
                  setCode("");
                }}
                className={TWO_FACTOR_BTN_TERTIARY}
              >
                <KeyRound className="w-3 h-3" />
                <span>{useRecovery ? t("twoFactorUseVerificationCode") : t("twoFactorUseRecoveryCode")}</span>
              </button>
            </div>
            <input
              type="text"
              required
              autoComplete="one-time-code"
              value={code}
              onChange={(e) => setCode(e.target.value)}
              placeholder={useRecovery ? "XXXX-XXXX-XXXX" : "000000"}
              className={`${TWO_FACTOR_INPUT} py-2 text-xs font-mono bg-white dark:bg-gray-800`}
            />
            {activeMethod === "email" && !useRecovery && (
              <button
                type="button"
                disabled={sendingEmail}
                onClick={handleSendEmailCode}
                className={`${TWO_FACTOR_BTN_TERTIARY} mt-2`}
              >
                {sendingEmail ? <Loader2 className="w-3 h-3 animate-spin" /> : <Mail className="w-3 h-3" />}
                <span>{t("twoFactorSendEmailCodeButton")}</span>
              </button>
            )}
          </div>

          <TwoFactorFormFooter
            cancelLabel={t("twoFactorCancelSetupButton")}
            submitLabel={t("twoFactorConfirmActionButton")}
            onCancel={resetForm}
            loading={loading}
            submitVariant={action === "disable" ? "danger" : "primary"}
            className="border-gray-200/70 dark:border-gray-800"
          />
        </form>
      )}
    </div>
  );
}
