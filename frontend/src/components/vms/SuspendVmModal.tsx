"use client";

import React, { useState } from "react";
import { ShieldBan, X, Loader2, AlertCircle } from "lucide-react";
import { ApiError, api, type VirtualMachine, type VmSuspensionReason } from "@/lib/api";
import { useI18n } from "@/lib/i18n/I18nContext";
import { useToast } from "@/lib/toast/ToastContext";
import { useModalEscape } from "@/lib/hooks/useModalEscape";

type AssignableReason = Exclude<VmSuspensionReason, "account_suspended">;

export interface SuspendVmModalProps {
  vm: VirtualMachine;
  onClose: () => void;
  onSuccess: (updatedVm: VirtualMachine) => void | Promise<void>;
}

export function SuspendVmModal({ vm, onClose, onSuccess }: SuspendVmModalProps) {
  const { t } = useI18n();
  const { toast } = useToast();

  const [reason, setReason] = useState<AssignableReason>("unpaid");
  const [note, setNote] = useState("");
  const [force, setForce] = useState(false);
  const [submitting, setSubmitting] = useState(false);
  const [error, setError] = useState<string | null>(null);

  useModalEscape(() => {
    if (!submitting) {
      onClose();
    }
  }, true);

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (submitting) return;

    setSubmitting(true);
    setError(null);

    try {
      const trimmedNote = note.trim();
      const res = await api.adminSuspendVm(vm.id, {
        reason,
        note: trimmedNote !== "" ? trimmedNote : null,
        force,
      });
      toast.success(res.message || t("suspensionSuspendSuccess"));
      await onSuccess(res.virtual_machine);
      onClose();
    } catch (err: unknown) {
      const message =
        err instanceof ApiError
          ? err.message
          : err instanceof Error
            ? err.message
            : t("suspensionSuspendError");
      setError(message || t("suspensionSuspendError"));
    } finally {
      setSubmitting(false);
    }
  };

  return (
    <div
      className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/60 backdrop-blur-sm"
      role="dialog"
      aria-modal="true"
      aria-labelledby="suspend-vm-modal-title"
      data-testid="suspend-vm-modal"
    >
      <div className="w-full max-w-md rounded-2xl bg-white dark:bg-zinc-900 border border-zinc-200 dark:border-zinc-800 shadow-2xl overflow-hidden">
        <div className="px-5 py-4 border-b border-zinc-200 dark:border-zinc-800 flex items-center justify-between bg-red-500/5">
          <div className="flex items-center space-x-2.5">
            <div className="p-2 rounded-xl bg-red-500/10 text-red-600 dark:text-red-400">
              <ShieldBan className="w-4 h-4" />
            </div>
            <div>
              <h3
                id="suspend-vm-modal-title"
                className="text-sm font-bold text-zinc-900 dark:text-white"
              >
                {t("suspensionModalTitle")}
              </h3>
              <p className="text-[11px] text-zinc-500 dark:text-zinc-400 font-mono">
                {vm.name}
              </p>
            </div>
          </div>
          <button
            type="button"
            onClick={onClose}
            disabled={submitting}
            className="p-1.5 rounded-lg text-zinc-400 hover:text-zinc-700 dark:hover:text-zinc-200 hover:bg-zinc-100 dark:hover:bg-zinc-800 transition disabled:opacity-50"
            aria-label={t("suspensionModalCancel")}
          >
            <X className="w-4 h-4" />
          </button>
        </div>

        <form onSubmit={handleSubmit} className="p-5 space-y-4">
          <p className="text-xs text-zinc-600 dark:text-zinc-300 leading-relaxed">
            {t("suspensionModalDesc")}
          </p>

          {error && (
            <div className="p-3 rounded-xl bg-red-500/10 border border-red-500/25 text-xs text-red-600 dark:text-red-400 flex items-start space-x-2">
              <AlertCircle className="w-4 h-4 shrink-0 mt-0.5" />
              <span>{error}</span>
            </div>
          )}

          <div className="space-y-1.5">
            <label
              htmlFor="suspend-vm-reason"
              className="block text-xs font-semibold text-zinc-700 dark:text-zinc-300"
            >
              {t("suspensionReasonLabel")}
            </label>
            <select
              id="suspend-vm-reason"
              data-testid="suspend-vm-reason"
              value={reason}
              onChange={(e) => setReason(e.target.value as AssignableReason)}
              className="w-full rounded-xl bg-zinc-50 dark:bg-zinc-950 border border-zinc-300 dark:border-zinc-700 px-3 py-2 text-xs text-zinc-900 dark:text-white focus:outline-none focus:border-red-500"
            >
              <option value="unpaid">{t("suspensionReasonUnpaid")}</option>
              <option value="abuse">{t("suspensionReasonAbuse")}</option>
              <option value="security">{t("suspensionReasonSecurity")}</option>
              <option value="manual">{t("suspensionReasonManual")}</option>
            </select>
          </div>

          <div className="space-y-1.5">
            <label
              htmlFor="suspend-vm-note"
              className="block text-xs font-semibold text-zinc-700 dark:text-zinc-300"
            >
              {t("suspensionNoteLabel")}
            </label>
            <textarea
              id="suspend-vm-note"
              data-testid="suspend-vm-note"
              value={note}
              onChange={(e) => setNote(e.target.value)}
              maxLength={1000}
              rows={3}
              placeholder={t("suspensionNotePlaceholder")}
              className="w-full rounded-xl bg-zinc-50 dark:bg-zinc-950 border border-zinc-300 dark:border-zinc-700 px-3 py-2 text-xs text-zinc-900 dark:text-white placeholder:text-zinc-400 focus:outline-none focus:border-red-500 resize-none"
            />
          </div>

          <label className="flex items-center space-x-2 text-xs text-zinc-700 dark:text-zinc-300 cursor-pointer select-none">
            <input
              type="checkbox"
              data-testid="suspend-vm-force"
              checked={force}
              onChange={(e) => setForce(e.target.checked)}
              className="rounded border-zinc-300 dark:border-zinc-700 text-red-600 focus:ring-red-500"
            />
            <span>{t("suspensionForceLabel")}</span>
          </label>

          <div className="flex items-center justify-end space-x-2 pt-2 border-t border-zinc-200 dark:border-zinc-800">
            <button
              type="button"
              onClick={onClose}
              disabled={submitting}
              className="px-3.5 py-2 rounded-xl text-xs font-medium text-zinc-600 dark:text-zinc-300 hover:bg-zinc-100 dark:hover:bg-zinc-800 transition disabled:opacity-50"
            >
              {t("suspensionModalCancel")}
            </button>
            <button
              type="submit"
              disabled={submitting}
              data-testid="suspend-vm-submit"
              className="px-4 py-2 rounded-xl text-xs font-semibold text-white bg-red-600 hover:bg-red-500 transition flex items-center space-x-1.5 disabled:opacity-50"
            >
              {submitting && <Loader2 className="w-3.5 h-3.5 animate-spin" />}
              <span>{t("suspensionModalConfirm")}</span>
            </button>
          </div>
        </form>
      </div>
    </div>
  );
}
