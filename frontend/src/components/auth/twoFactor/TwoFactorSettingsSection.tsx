"use client";

import React, { useCallback, useEffect, useState } from "react";
import { Loader2, ShieldCheck, Mail } from "lucide-react";
import { api, type TwoFactorStatusResponse } from "@/lib/api";
import { useI18n } from "@/lib/i18n/I18nContext";
import { Alert } from "@/components/ui/Alert";
import { TotpSetupFlow } from "./TotpSetupFlow";
import { EmailSetupFlow } from "./EmailSetupFlow";
import { RecoveryCodesPanel } from "./RecoveryCodesPanel";
import { TwoFactorManagePanel } from "./TwoFactorManagePanel";
import { TWO_FACTOR_BTN_PRIMARY, TWO_FACTOR_BTN_SECONDARY } from "./twoFactorStyles";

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
      <Alert variant="error" size="md">
        {error}
      </Alert>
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

      <Alert variant="success">{notice}</Alert>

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
          <div className="p-4 rounded-2xl border border-blue-500/30 bg-blue-500/5 hover:border-blue-500/45 transition space-y-3">
            <div className="flex items-start justify-between gap-3">
              <div className="flex items-start gap-3">
                <div className="p-2 rounded-xl bg-blue-500/10 border border-blue-500/20 text-blue-600 dark:text-blue-400 shrink-0">
                  <ShieldCheck className="w-4 h-4" />
                </div>
                <div className="space-y-0.5">
                  <div className="flex items-center gap-2 flex-wrap">
                    <span className="text-xs font-bold text-gray-900 dark:text-white">
                      {t("twoFactorMethodTotp")}
                    </span>
                    <span className="text-[10px] font-semibold px-2 py-0.5 rounded-full bg-blue-600 text-white shadow-sm shadow-blue-500/20">
                      {t("twoFactorRecommended")}
                    </span>
                  </div>
                  <p className="text-[11px] text-gray-600 dark:text-gray-400 leading-relaxed">
                    {t("twoFactorMethodTotpDesc")}
                  </p>
                </div>
              </div>
            </div>
            <div className="flex justify-end pt-2 border-t border-blue-500/15">
              <button
                type="button"
                onClick={() => setSetupMethod("totp")}
                className={TWO_FACTOR_BTN_PRIMARY}
              >
                <ShieldCheck className="w-3.5 h-3.5" />
                <span>{t("twoFactorSetupTotpButton")}</span>
              </button>
            </div>
          </div>

          <div className="p-4 rounded-2xl border border-gray-200 dark:border-gray-800 hover:border-gray-300 dark:hover:border-gray-700 transition space-y-3">
            <div className="flex items-start gap-3">
              <div className="p-2 rounded-xl bg-gray-100 dark:bg-gray-800 border border-gray-200 dark:border-gray-700 text-gray-600 dark:text-gray-300 shrink-0">
                <Mail className="w-4 h-4" />
              </div>
              <div className="space-y-0.5">
                <span className="text-xs font-bold text-gray-900 dark:text-white block">
                  {t("twoFactorMethodEmail")}
                </span>
                <p className="text-[11px] text-gray-600 dark:text-gray-400 leading-relaxed">
                  {t("twoFactorMethodEmailDesc")}
                </p>
              </div>
            </div>
            <div className="flex justify-end pt-2 border-t border-gray-100 dark:border-gray-800">
              {status.smtp_configured ? (
                <button
                  type="button"
                  onClick={() => setSetupMethod("email")}
                  className={TWO_FACTOR_BTN_SECONDARY}
                >
                  <Mail className="w-3.5 h-3.5" />
                  <span>{t("twoFactorSetupEmailButton")}</span>
                </button>
              ) : (
                <p className="text-[11px] font-medium text-amber-600 dark:text-amber-400">
                  {t("twoFactorMethodEmailUnavailable")}
                </p>
              )}
            </div>
          </div>
        </div>
      )}
    </div>
  );
}
