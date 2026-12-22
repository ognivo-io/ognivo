"use client";

import React, { useState } from "react";
import { Copy, Download, Check, AlertTriangle } from "lucide-react";
import { useI18n } from "@/lib/i18n/I18nContext";

interface RecoveryCodesPanelProps {
  codes: string[];
  onDone: () => void;
}

export function RecoveryCodesPanel({ codes, onDone }: RecoveryCodesPanelProps) {
  const { t } = useI18n();
  const [copied, setCopied] = useState(false);

  const handleCopy = async () => {
    try {
      await navigator.clipboard.writeText(codes.join("\n"));
      setCopied(true);
      window.setTimeout(() => setCopied(false), 2000);
    } catch {
      // Clipboard API may be unavailable in insecure contexts
    }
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
      <div className="p-3.5 rounded-2xl bg-amber-500/10 border border-amber-500/30 text-amber-800 dark:text-amber-200 text-xs flex items-start space-x-2.5">
        <AlertTriangle className="w-4 h-4 shrink-0 mt-0.5" />
        <div>
          <p className="font-semibold">{t("twoFactorRecoveryCodesTitle")}</p>
          <p className="mt-0.5 opacity-90">{t("twoFactorRecoveryCodesWarning")}</p>
        </div>
      </div>

      <div className="grid grid-cols-2 gap-2 p-4 rounded-2xl bg-gray-50 dark:bg-gray-950/60 border border-gray-200 dark:border-gray-800 font-mono text-xs text-center text-gray-900 dark:text-gray-100">
        {codes.map((code) => (
          <div key={code} className="py-1.5 px-2 rounded-lg bg-white dark:bg-gray-900 border border-gray-200/80 dark:border-gray-800">
            {code}
          </div>
        ))}
      </div>

      <div className="flex flex-wrap items-center gap-2">
        <button
          type="button"
          onClick={handleCopy}
          className="inline-flex items-center space-x-1.5 px-3.5 py-2 rounded-xl bg-gray-100 hover:bg-gray-200 dark:bg-gray-800 dark:hover:bg-gray-700 text-gray-700 dark:text-gray-200 text-xs font-medium transition cursor-pointer"
        >
          {copied ? <Check className="w-3.5 h-3.5 text-emerald-500" /> : <Copy className="w-3.5 h-3.5" />}
          <span>{copied ? t("twoFactorCodesCopied") : t("twoFactorCopyCodes")}</span>
        </button>

        <button
          type="button"
          onClick={handleDownload}
          className="inline-flex items-center space-x-1.5 px-3.5 py-2 rounded-xl bg-gray-100 hover:bg-gray-200 dark:bg-gray-800 dark:hover:bg-gray-700 text-gray-700 dark:text-gray-200 text-xs font-medium transition cursor-pointer"
        >
          <Download className="w-3.5 h-3.5" />
          <span>{t("twoFactorDownloadCodes")}</span>
        </button>
      </div>

      <button
        type="button"
        onClick={onDone}
        className="w-full py-2.5 rounded-xl bg-blue-600 hover:bg-blue-500 text-white text-xs font-semibold transition cursor-pointer"
      >
        {t("twoFactorSavedCodesButton")}
      </button>
    </div>
  );
}
