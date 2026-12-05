"use client";

import React from "react";
import { KeyRound, Loader2, X } from "lucide-react";
import { type SshKeyItem } from "@/lib/api";
import { useI18n } from "@/lib/i18n/I18nContext";
import { useToast } from "@/lib/toast/ToastContext";
import { useModalEscape } from "@/lib/hooks/useModalEscape";
import { AddSshKeyFormFields, useAddSshKeyForm } from "./AddSshKeyForm";

export interface AddSshKeyModalProps {
  onClose: () => void;
  onCreated: (sshKey: SshKeyItem) => void;
}

/**
 * Modal form for registering a validated OpenSSH public key.
 */
export function AddSshKeyModal({ onClose, onCreated }: AddSshKeyModalProps) {
  const { t } = useI18n();
  const { toast } = useToast();

  const form = useAddSshKeyForm({
    onCreated: (sshKey, message) => {
      toast.success(message || t("sshKeysCreateSuccess"));
      onCreated(sshKey);
      onClose();
    },
  });

  useModalEscape(onClose, !form.loading);

  return (
    <div
      className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/60 dark:bg-black/80 backdrop-blur-sm animate-fadeIn"
      onClick={(e) => {
        if (e.target === e.currentTarget && !form.loading) {
          onClose();
        }
      }}
    >
      <div className="bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-800 rounded-3xl w-full max-w-lg overflow-hidden shadow-2xl flex flex-col">
        {/* Header */}
        <div className="flex items-center justify-between px-6 py-4 border-b border-gray-200 dark:border-gray-800">
          <div className="flex items-center space-x-3">
            <div className="p-2 rounded-xl bg-blue-500/10 text-blue-600 dark:text-blue-400">
              <KeyRound className="w-5 h-5" />
            </div>
            <div>
              <h3 className="text-base font-bold text-gray-900 dark:text-white tracking-tight">
                {t("sshKeysAddModalTitle")}
              </h3>
              <p className="text-xs text-gray-500 dark:text-gray-400">
                {t("sshKeysAddModalSubtitle")}
              </p>
            </div>
          </div>
          <button
            type="button"
            onClick={onClose}
            disabled={form.loading}
            aria-label={t("close")}
            className="p-1.5 rounded-xl text-gray-400 hover:text-gray-700 dark:hover:text-gray-200 hover:bg-gray-100 dark:hover:bg-gray-800 transition disabled:opacity-40"
          >
            <X className="w-5 h-5" />
          </button>
        </div>

        {/* Form */}
        <form onSubmit={(e) => void form.submit(e)} className="p-6 space-y-4">
          <AddSshKeyFormFields
            form={form}
            nameInputId="ssh-key-name"
            publicKeyInputId="ssh-key-public-key"
            autoFocusName={true}
          />

          {/* Actions */}
          <div className="flex items-center justify-end space-x-3 pt-4 border-t border-gray-100 dark:border-gray-800">
            <button
              type="button"
              onClick={onClose}
              disabled={form.loading}
              className="px-4 py-2 rounded-xl border border-gray-200 dark:border-gray-700 text-xs font-semibold text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-800 transition disabled:opacity-40"
            >
              {t("cancel")}
            </button>
            <button
              type="submit"
              disabled={
                form.loading || !form.name.trim() || !form.publicKey.trim()
              }
              className="flex items-center space-x-2 px-5 py-2 rounded-xl text-xs font-semibold bg-blue-600 hover:bg-blue-500 text-white shadow-lg shadow-blue-600/25 transition disabled:opacity-50 disabled:cursor-not-allowed"
            >
              {form.loading ? (
                <>
                  <Loader2 className="w-3.5 h-3.5 animate-spin" />
                  <span>{t("sshKeysCreateSubmitting")}</span>
                </>
              ) : (
                <>
                  <KeyRound className="w-3.5 h-3.5" />
                  <span>{t("sshKeysCreateSubmit")}</span>
                </>
              )}
            </button>
          </div>
        </form>
      </div>
    </div>
  );
}
