"use client";

import React from "react";
import { Copy, Download, Check, CheckCircle2 } from "lucide-react";
import { useI18n } from "@/lib/i18n/I18nContext";
import { useCopyFeedback } from "@/lib/hooks/useCopyFeedback";
import { Alert } from "@/components/ui/Alert";
import { TWO_FACTOR_BTN_PRIMARY, TWO_FACTOR_BTN_SECONDARY } from "./twoFactorStyles";

interface RecoveryCodesPanelProps {
  codes: string[];
  onDone: () => void;
}

export function RecoveryCodesPanel({ codes, onDone }: RecoveryCodesPanelProps) {
  const { t } = useI18n();
  const { copied, copy } = useCopyFeedback();

  const handleCopy = async () => {
    await copy(codes.join("\n"));
  };

  const handleDownload = () => {
    const content = `Ognivo Two-Factor Recovery Codes\n\n${codes.join("\n")}\n\nEach code can only be used once.\n`;
    const blob = new Blob([content], { type: "text/plain;charset=utf-8" });
    const url = URL.createObjectURL(blob);
    const link = document.createElement("a");
    link.href = url;
    link.download = "ognivo-recovery-codes.txt";
    document.body.appendChild(link);
    link.click();
    link.remove();
    URL.revokeObjectURL(url);
  };

  return (
    <div className="space-y-4" data-testid="recovery-codes-panel">
      <Alert variant="warning" size="md" title={t("twoFactorRecoveryCodesTitle")}>
        {t("twoFactorRecoveryCodesWarning")}
      </Alert>

      <div className="grid grid-cols-2 gap-2 p-4 rounded-2xl bg-gray-50 dark:bg-gray-950/60 border border-gray-200 dark:border-gray-800 font-mono text-xs text-center text-gray-900 dark:text-gray-100">
        {codes.map((code) => (
          <div key={code} className="py-1.5 px-2 rounded-lg bg-white dark:bg-gray-900 border border-gray-200/80 dark:border-gray-800">
            {code}
          </div>
        ))}
      </div>

      <div className="grid grid-cols-2 gap-2">
        <button
          type="button"
          onClick={handleCopy}
          className={`${TWO_FACTOR_BTN_SECONDARY} shadow-sm`}
        >
          {copied ? <Check className="w-3.5 h-3.5 text-emerald-500" /> : <Copy className="w-3.5 h-3.5" />}
          <span>{copied ? t("twoFactorCodesCopied") : t("twoFactorCopyCodes")}</span>
        </button>

        <button
          type="button"
          onClick={handleDownload}
          className={`${TWO_FACTOR_BTN_SECONDARY} shadow-sm`}
        >
          <Download className="w-3.5 h-3.5" />
          <span>{t("twoFactorDownloadCodes")}</span>
        </button>
      </div>

      <div className="pt-2 border-t border-gray-100 dark:border-gray-800">
        <button
          type="button"
          onClick={onDone}
          className={`${TWO_FACTOR_BTN_PRIMARY} w-full py-2.5`}
        >
          <CheckCircle2 className="w-4 h-4" />
          <span>{t("twoFactorSavedCodesButton")}</span>
        </button>
      </div>
    </div>
  );
}
