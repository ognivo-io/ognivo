"use client";

import React, { useState } from "react";
import { AlertTriangle, X, Loader2 } from "lucide-react";
import { useI18n } from "@/lib/i18n/I18nContext";
import { useModalEscape } from "@/lib/hooks/useModalEscape";
import { isValidDriftReason } from "./driftHelpers";

interface ConfirmVolumeDeletionModalProps {
  isOpen: boolean;
  volumeName: string;
  volumeId: number;
  onClose: () => void;
  onConfirm: (volumeId: number, reason: string) => Promise<void>;
}

export function ConfirmVolumeDeletionModal({
  isOpen,
  volumeName,
  volumeId,
  onClose,
  onConfirm,
}: ConfirmVolumeDeletionModalProps) {
  const { t } = useI18n();
  const [confirmed, setConfirmed] = useState(false);
  const [reason, setReason] = useState("");
  const [submitting, setSubmitting] = useState(false);

  useModalEscape(onClose, isOpen && !submitting);

  if (!isOpen) return null;

  const canSubmit = confirmed && isValidDriftReason(reason) && !submitting;

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (!canSubmit) return;
    setSubmitting(true);
    try {
      await onConfirm(volumeId, reason.trim());
      setConfirmed(false);
      setReason("");
      onClose();
    } finally {
      setSubmitting(false);
    }
  };

  return (
    <div className="fixed inset-0 z-[100] flex items-center justify-center p-4 bg-black/60 backdrop-blur-sm">
      <div className="w-full max-w-lg rounded-2xl bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-800 shadow-2xl overflow-hidden">
        <div className="px-5 py-4 border-b border-gray-200 dark:border-gray-800 flex items-center justify-between bg-red-50/70 dark:bg-red-950/20">
          <div className="flex items-center space-x-2.5 text-red-700 dark:text-red-400">
            <AlertTriangle className="w-5 h-5 shrink-0" />
            <h3 className="text-sm font-bold">{t("drift.modal.confirmVolumeDeletion.title")}</h3>
          </div>
          <button
            type="button"
            onClick={onClose}
            disabled={submitting}
            className="p-1 rounded-lg text-gray-400 hover:text-gray-600 dark:hover:text-gray-200 transition"
          >
            <X className="w-4 h-4" />
          </button>
        </div>

        <form onSubmit={handleSubmit} className="p-5 space-y-4">
          <div className="text-xs font-mono px-3 py-2 rounded-xl bg-gray-100 dark:bg-gray-800 text-gray-800 dark:text-gray-200">
            {volumeName} (Volume #{volumeId})
          </div>

          <p className="text-xs leading-relaxed text-amber-800 dark:text-amber-200 bg-amber-50 dark:bg-amber-500/10 border border-amber-200 dark:border-amber-500/20 rounded-xl p-3">
            {t("drift.modal.confirmVolumeDeletion.warning")}
          </p>

          <label className="flex items-start space-x-2.5 cursor-pointer select-none">
            <input
              type="checkbox"
              checked={confirmed}
              onChange={(e) => setConfirmed(e.target.checked)}
              className="mt-0.5 rounded border-gray-300 dark:border-gray-700 text-red-600 focus:ring-red-500"
            />
            <span className="text-xs font-medium text-gray-700 dark:text-gray-300">
              {t("drift.modal.confirmVolumeDeletion.checkbox")}
            </span>
          </label>

          <div className="space-y-1.5">
            <label className="block text-xs font-semibold text-gray-700 dark:text-gray-300">
              {t("drift.modal.confirmVolumeDeletion.reasonLabel")}
            </label>
            <textarea
              value={reason}
              onChange={(e) => setReason(e.target.value)}
              rows={3}
              maxLength={500}
              placeholder={t("drift.modal.confirmVolumeDeletion.reasonPlaceholder")}
              className="w-full rounded-xl border border-gray-300 dark:border-gray-700 bg-white dark:bg-gray-950 px-3 py-2 text-xs text-gray-900 dark:text-gray-100 focus:outline-none focus:ring-2 focus:ring-red-500"
            />
          </div>

          <div className="flex items-center justify-end space-x-2 pt-2">
            <button
              type="button"
              onClick={onClose}
              disabled={submitting}
              className="px-3.5 py-2 rounded-xl text-xs font-semibold text-gray-700 dark:text-gray-300 bg-gray-100 dark:bg-gray-800 hover:bg-gray-200 dark:hover:bg-gray-700 transition"
            >
              {t("drift.modal.cancel")}
            </button>
            <button
              type="submit"
              disabled={!canSubmit}
              className="inline-flex items-center space-x-1.5 px-3.5 py-2 rounded-xl text-xs font-semibold text-white bg-red-600 hover:bg-red-700 disabled:opacity-50 disabled:cursor-not-allowed transition"
            >
              {submitting && <Loader2 className="w-3.5 h-3.5 animate-spin" />}
              <span>{t("drift.modal.confirmVolumeDeletion.submit")}</span>
            </button>
          </div>
        </form>
      </div>
    </div>
  );
}
