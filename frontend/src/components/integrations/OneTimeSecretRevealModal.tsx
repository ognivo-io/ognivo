"use client";

import React, { useState } from "react";
import { AlertTriangle, Check, Copy, KeyRound, X } from "lucide-react";
import { useI18n } from "@/lib/i18n/I18nContext";

interface OneTimeSecretRevealModalProps {
  secret: string | null;
  label?: string;
  onClose: () => void;
}

export function OneTimeSecretRevealModal({
  secret,
  label,
  onClose,
}: OneTimeSecretRevealModalProps) {
  const { t } = useI18n();
  const [copied, setCopied] = useState(false);

  if (!secret) {
    return null;
  }

  const handleCopy = async () => {
    try {
      await navigator.clipboard.writeText(secret);
      setCopied(true);
      setTimeout(() => setCopied(false), 2000);
    } catch {
      setCopied(false);
    }
  };

  return (
    <div className="fixed inset-0 z-[100] flex items-center justify-center bg-black/60 backdrop-blur-sm p-4">
      <div className="w-full max-w-lg bg-white dark:bg-[#0e131f] border border-gray-200 dark:border-gray-800 rounded-2xl shadow-2xl overflow-hidden">
        <div className="flex items-center justify-between px-5 py-4 border-b border-gray-200 dark:border-gray-800">
          <div className="flex items-center gap-2.5">
            <div className="p-2 rounded-xl bg-amber-500/10 text-amber-500 border border-amber-500/20">
              <KeyRound className="w-4 h-4" />
            </div>
            <div>
              <h3 className="text-sm font-bold text-gray-900 dark:text-gray-100">
                {t("integrations.secret.title")}
              </h3>
              {label && (
                <p className="text-xs text-gray-500 dark:text-gray-400">{label}</p>
              )}
            </div>
          </div>
          <button
            type="button"
            onClick={onClose}
            className="p-1.5 rounded-lg text-gray-400 hover:text-gray-600 dark:hover:text-gray-200 hover:bg-gray-100 dark:hover:bg-gray-800 transition"
          >
            <X className="w-4 h-4" />
          </button>
        </div>

        <div className="p-5 space-y-4">
          <div className="flex items-start gap-2.5 p-3 rounded-xl bg-amber-500/10 border border-amber-500/20 text-xs text-amber-700 dark:text-amber-300">
            <AlertTriangle className="w-4 h-4 shrink-0 mt-0.5" />
            <span>{t("integrations.secret.warning")}</span>
          </div>

          <div className="p-3 rounded-xl bg-gray-50 dark:bg-gray-900/80 border border-gray-200 dark:border-gray-700 font-mono text-xs text-gray-900 dark:text-gray-100 break-all select-all">
            {secret}
          </div>

          <div className="flex items-center justify-end gap-2 pt-2">
            <button
              type="button"
              onClick={handleCopy}
              className="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl text-xs font-semibold bg-gray-100 dark:bg-gray-800 text-gray-700 dark:text-gray-200 hover:bg-gray-200 dark:hover:bg-gray-700 transition"
            >
              {copied ? <Check className="w-3.5 h-3.5 text-emerald-500" /> : <Copy className="w-3.5 h-3.5" />}
              <span>{copied ? t("integrations.secret.copied") : t("integrations.secret.copy")}</span>
            </button>
            <button
              type="button"
              onClick={onClose}
              className="px-4 py-2 rounded-xl text-xs font-semibold bg-purple-600 hover:bg-purple-500 text-white shadow-sm transition"
            >
              {t("integrations.secret.close")}
            </button>
          </div>
        </div>
      </div>
    </div>
  );
}
