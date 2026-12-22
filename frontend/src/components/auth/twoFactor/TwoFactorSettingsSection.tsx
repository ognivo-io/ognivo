"use client";

import React, { useCallback, useEffect, useState } from "react";
import { Loader2, ShieldCheck, Mail } from "lucide-react";
import { api, type TwoFactorStatusResponse } from "@/lib/api";
import { useI18n } from "@/lib/i18n/I18nContext";
import { TotpSetupFlow } from "./TotpSetupFlow";
import { EmailSetupFlow } from "./EmailSetupFlow";
import { RecoveryCodesPanel } from "./RecoveryCodesPanel";
import { TwoFactorManagePanel } from "./TwoFactorManagePanel";

interface TwoFactorSettingsSectionProps {
  onStatusChanged: () => void;
}

export function TwoFactorSettingsSection({ onStatusChanged }: TwoFactorSettingsSectionProps) {
  const { t } = useI18n();
  const [status, setStatus] = useState<TwoFactorStatusResponse | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [setupMethod, setSetupMethod] = useState<"totp" | "email" | null>(null);
  const [freshRecoveryCodes, setFreshRecoveryCodes] = useState<string[] | null>(null);

  const loadStatus = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const res = await api.getTwoFactorStatus();
      setStatus(res);
    } catch (err: unknown) {
      setError(err instanceof Error ? err.message : t("twoFactorUnknownError"));
    } finally {
      setLoading(false);
    }
  }, [t]);

  useEffect(() => {
    void loadStatus();
  }, [loadStatus]);

  if (loading) {
    return (
      <div className="flex items-center justify-center py-10">
        <Loader2 className="w-6 h-6 animate-spin text-blue-500" />
      </div>
    );
  }

  if (error) {
    return (
      <div className="p-3.5 rounded-xl bg-red-500/10 border border-red-500/20 text-xs text-red-600 dark:text-red-400">
        {error}
      </div>
    );
  }

  if (freshRecoveryCodes) {
    return (
      <RecoveryCodesPanel
        codes={freshRecoveryCodes}
        onDone={async () => {
          setFreshRecoveryCodes(null);
          await loadStatus();
          onStatusChanged();
        }}
      />
    );
  }

  if (!status) {
    return null;
  }

  if (setupMethod === "totp") {
    return (
      <TotpSetupFlow
        onConfirmed={async (codes) => {
          setSetupMethod(null);
          if (codes) {
            setFreshRecoveryCodes(codes);
          } else {
            await loadStatus();
            onStatusChanged();
          }
          setNotice(t("twoFactorEnabledSuccess"));
        }}
        onCancel={async () => {
          await api.cancelPendingTwoFactor().catch(() => undefined);
          setSetupMethod(null);
        }}
      />
    );
  }

  if (setupMethod === "email") {
    return (
      <EmailSetupFlow
        onConfirmed={async (codes) => {
          setSetupMethod(null);
          if (codes) {
            setFreshRecoveryCodes(codes);
          } else {
            await loadStatus();
            onStatusChanged();
          }
          setNotice(t("twoFactorEnabledSuccess"));
        }}
        onCancel={async () => {
          await api.cancelPendingTwoFactor().catch(() => undefined);
          setSetupMethod(null);
        }}
      />
    );
  }

  return (
    <div className="space-y-4">
      <p className="text-xs text-gray-500 dark:text-gray-400">{t("twoFactorSubtitle")}</p>

      {notice && (
        <div className="p-3 rounded-xl bg-emerald-500/10 border border-emerald-500/20 text-xs text-emerald-700 dark:text-emerald-300">
          {notice}
        </div>
      )}

      {status.enabled ? (
        <TwoFactorManagePanel
          status={status}
          onRefresh={async () => {
            await loadStatus();
            onStatusChanged();
          }}
          onRecoveryCodesGenerated={(codes) => setFreshRecoveryCodes(codes)}
          onNotify={(msg) => setNotice(msg)}
        />
      ) : (
        <div className="space-y-3">
          <div className="p-4 rounded-2xl border border-blue-500/30 bg-blue-500/5 space-y-2">
            <div className="flex items-center justify-between">
              <div className="flex items-center space-x-2">
                <ShieldCheck className="w-4 h-4 text-blue-600 dark:text-blue-400" />
                <span className="text-xs font-bold text-gray-900 dark:text-white">
                  {t("twoFactorMethodTotp")}
                </span>
              </div>
              <span className="text-[10px] font-semibold px-2 py-0.5 rounded-full bg-blue-600 text-white">
                {t("twoFactorRecommended")}
              </span>
            </div>
            <p className="text-[11px] text-gray-600 dark:text-gray-400">
              {t("twoFactorMethodTotpDesc")}
            </p>
            <button
              type="button"
              onClick={() => setSetupMethod("totp")}
              className="px-3.5 py-2 rounded-xl bg-blue-600 hover:bg-blue-500 text-white text-xs font-semibold transition cursor-pointer"
            >
              {t("twoFactorSetupTotpButton")}
            </button>
          </div>

          <div className="p-4 rounded-2xl border border-gray-200 dark:border-gray-800 space-y-2">
            <div className="flex items-center space-x-2">
              <Mail className="w-4 h-4 text-gray-500 dark:text-gray-400" />
              <span className="text-xs font-bold text-gray-900 dark:text-white">
                {t("twoFactorMethodEmail")}
              </span>
            </div>
            <p className="text-[11px] text-gray-600 dark:text-gray-400">
              {t("twoFactorMethodEmailDesc")}
            </p>
            {status.smtp_configured ? (
              <button
                type="button"
                onClick={() => setSetupMethod("email")}
                className="px-3.5 py-2 rounded-xl bg-gray-100 hover:bg-gray-200 dark:bg-gray-800 dark:hover:bg-gray-700 text-gray-800 dark:text-gray-200 text-xs font-semibold transition cursor-pointer"
              >
                {t("twoFactorSetupEmailButton")}
              </button>
            ) : (
              <p className="text-[11px] text-amber-600 dark:text-amber-400">
                {t("twoFactorMethodEmailUnavailable")}
              </p>
            )}
          </div>
        </div>
      )}
    </div>
  );
}
