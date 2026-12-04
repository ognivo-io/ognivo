"use client";

import React, { useId, useState } from "react";
import { AlertCircle, KeyRound, Loader2 } from "lucide-react";
import { api, ApiError, type SshKeyItem } from "@/lib/api";
import { useI18n } from "@/lib/i18n/I18nContext";

export interface UseAddSshKeyFormOptions {
  onCreated: (sshKey: SshKeyItem, message?: string) => void | Promise<void>;
}

export interface UseAddSshKeyFormResult {
  name: string;
  publicKey: string;
  nameError: string | null;
  publicKeyError: string | null;
  serverError: string | null;
  loading: boolean;
  setNameValue: (value: string) => void;
  setPublicKeyValue: (value: string) => void;
  reset: () => void;
  submit: (e?: React.SyntheticEvent) => Promise<boolean>;
}

/**
 * Shared state and submission logic for registering a new OpenSSH public key.
 */
export function useAddSshKeyForm({
  onCreated,
}: UseAddSshKeyFormOptions): UseAddSshKeyFormResult {
  const { t } = useI18n();

  const [name, setName] = useState("");
  const [publicKey, setPublicKey] = useState("");
  const [nameError, setNameError] = useState<string | null>(null);
  const [publicKeyError, setPublicKeyError] = useState<string | null>(null);
  const [serverError, setServerError] = useState<string | null>(null);
  const [loading, setLoading] = useState(false);

  const setNameValue = (value: string) => {
    setName(value);
    setNameError(null);
    setServerError(null);
  };

  const setPublicKeyValue = (value: string) => {
    setPublicKey(value);
    setPublicKeyError(null);
    setServerError(null);
  };

  const reset = () => {
    setName("");
    setPublicKey("");
    setNameError(null);
    setPublicKeyError(null);
    setServerError(null);
  };

  const submit = async (e?: React.SyntheticEvent): Promise<boolean> => {
    e?.preventDefault();

    const trimmedName = name.trim();
    const trimmedKey = publicKey.trim();

    let hasClientError = false;
    if (!trimmedName) {
      setNameError(t("sshKeysNameRequired"));
      hasClientError = true;
    }
    if (!trimmedKey) {
      setPublicKeyError(t("sshKeysPublicKeyRequired"));
      hasClientError = true;
    }
    if (hasClientError) {
      return false;
    }

    setLoading(true);
    setNameError(null);
    setPublicKeyError(null);
    setServerError(null);

    try {
      const res = await api.createSshKey({
        name: trimmedName,
        public_key: trimmedKey,
      });

      await onCreated(res.ssh_key, res.message);
      reset();
      return true;
    } catch (err: unknown) {
      if (err instanceof ApiError) {
        const fieldNameError = err.errors?.name?.[0] ?? null;
        const fieldKeyError = err.errors?.public_key?.[0] ?? null;
        setNameError(fieldNameError);
        setPublicKeyError(fieldKeyError);
        if (!fieldNameError && !fieldKeyError) {
          const fallbackFieldError =
            Object.values(err.errors ?? {}).flat()[0] ?? null;
          setServerError(
            err.message || fallbackFieldError || t("sshKeysCreateError")
          );
        }
      } else if (err instanceof Error) {
        setServerError(err.message || t("sshKeysCreateError"));
      } else {
        setServerError(t("sshKeysCreateError"));
      }
      return false;
    } finally {
      setLoading(false);
    }
  };

  return {
    name,
    publicKey,
    nameError,
    publicKeyError,
    serverError,
    loading,
    setNameValue,
    setPublicKeyValue,
    reset,
    submit,
  };
}

export interface AddSshKeyFormFieldsProps {
  form: UseAddSshKeyFormResult;
  nameInputId: string;
  publicKeyInputId: string;
  autoFocusName?: boolean;
  nameInputRef?: React.RefObject<HTMLInputElement | null>;
  submitOnEnter?: boolean;
  compact?: boolean;
}

/**
 * Shared form fields (server error banner, key name input, public key textarea)
 * used by both AddSshKeyModal and inline SSH key creation.
 */
export function AddSshKeyFormFields({
  form,
  nameInputId,
  publicKeyInputId,
  autoFocusName = false,
  nameInputRef,
  submitOnEnter = false,
  compact = false,
}: AddSshKeyFormFieldsProps) {
  const { t } = useI18n();

  return (
    <>
      {form.serverError && (
        <div className="p-3 rounded-xl bg-red-500/10 border border-red-500/20 text-red-600 dark:text-red-400 text-xs flex items-start space-x-2">
          <AlertCircle className="w-4 h-4 shrink-0 mt-0.5" />
          <span>{form.serverError}</span>
        </div>
      )}

      {/* Key Name */}
      <div>
        <label
          htmlFor={nameInputId}
          className="block text-xs font-semibold text-gray-700 dark:text-gray-300 mb-1.5"
        >
          {t("sshKeysNameLabel")} <span className="text-red-500">*</span>
        </label>
        <input
          ref={nameInputRef}
          id={nameInputId}
          type="text"
          value={form.name}
          onChange={(e) => form.setNameValue(e.target.value)}
          onKeyDown={
            submitOnEnter
              ? (e) => {
                  if (e.key === "Enter") {
                    e.preventDefault();
                    void form.submit();
                  }
                }
              : undefined
          }
          placeholder={t("sshKeysNamePlaceholder")}
          maxLength={100}
          autoFocus={autoFocusName}
          disabled={form.loading}
          aria-invalid={Boolean(form.nameError)}
          className={`w-full px-3.5 ${compact ? "py-2" : "py-2.5"} rounded-xl border bg-gray-50 dark:bg-gray-800/80 text-gray-900 dark:text-gray-100 text-xs focus:outline-none focus:ring-2 transition ${
            form.nameError
              ? "border-red-500/50 focus:ring-red-500/20"
              : "border-gray-300 dark:border-gray-700 focus:ring-blue-500/20 focus:border-blue-500"
          } disabled:opacity-50`}
        />
        {form.nameError && (
          <p className="mt-1.5 text-xs text-red-500 flex items-center space-x-1">
            <AlertCircle className="w-3.5 h-3.5 shrink-0" />
            <span>{form.nameError}</span>
          </p>
        )}
      </div>

      {/* Public Key */}
      <div>
        <label
          htmlFor={publicKeyInputId}
          className="block text-xs font-semibold text-gray-700 dark:text-gray-300 mb-1.5"
        >
          {t("sshKeysPublicKeyLabel")} <span className="text-red-500">*</span>
        </label>
        <textarea
          id={publicKeyInputId}
          rows={compact ? 3 : 4}
          value={form.publicKey}
          onChange={(e) => form.setPublicKeyValue(e.target.value)}
          placeholder={t("sshKeysPublicKeyPlaceholder")}
          maxLength={16384}
          disabled={form.loading}
          aria-invalid={Boolean(form.publicKeyError)}
          className={`w-full px-3.5 ${compact ? "py-2" : "py-2.5"} rounded-xl border bg-gray-50 dark:bg-gray-800/80 text-gray-900 dark:text-gray-100 text-xs font-mono focus:outline-none focus:ring-2 transition resize-y ${
            form.publicKeyError
              ? "border-red-500/50 focus:ring-red-500/20"
              : "border-gray-300 dark:border-gray-700 focus:ring-blue-500/20 focus:border-blue-500"
          } disabled:opacity-50`}
        />
        {form.publicKeyError ? (
          <p className="mt-1.5 text-xs text-red-500 flex items-start space-x-1">
            <AlertCircle className="w-3.5 h-3.5 shrink-0 mt-0.5" />
            <span>{form.publicKeyError}</span>
          </p>
        ) : (
          <p className="mt-1.5 text-[11px] text-gray-500 dark:text-gray-400 leading-relaxed">
            {t("sshKeysPublicKeyHint")}
          </p>
        )}
      </div>
    </>
  );
}

export interface InlineAddSshKeyFormProps {
  onCreated: (sshKey: SshKeyItem) => void | Promise<void>;
  onCancel: () => void;
  autoFocusName?: boolean;
  nameInputRef?: React.RefObject<HTMLInputElement | null>;
  testId?: string;
}

/**
 * Inline SSH key creation form safe for embedding inside an outer <form>.
 */
export function InlineAddSshKeyForm({
  onCreated,
  onCancel,
  autoFocusName = false,
  nameInputRef,
  testId = "create-vm-add-ssh-key-form",
}: InlineAddSshKeyFormProps) {
  const { t } = useI18n();
  const uid = useId();
  const form = useAddSshKeyForm({
    onCreated: async (sshKey) => {
      await onCreated(sshKey);
    },
  });

  const handleCancel = () => {
    form.reset();
    onCancel();
  };

  return (
    <div
      data-testid={testId}
      className="p-3 rounded-xl bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-800 space-y-3"
    >
      <AddSshKeyFormFields
        form={form}
        nameInputId={`${uid}-ssh-key-name`}
        publicKeyInputId={`${uid}-ssh-key-public-key`}
        autoFocusName={autoFocusName}
        nameInputRef={nameInputRef}
        submitOnEnter={true}
        compact={true}
      />

      <div className="flex items-center justify-end space-x-2 pt-2 border-t border-gray-100 dark:border-gray-800">
        <button
          type="button"
          onClick={handleCancel}
          disabled={form.loading}
          className="px-3 py-1.5 rounded-xl border border-gray-200 dark:border-gray-700 text-xs font-semibold text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-800 transition disabled:opacity-40"
        >
          {t("cancel")}
        </button>
        <button
          type="button"
          onClick={() => void form.submit()}
          disabled={form.loading || !form.name.trim() || !form.publicKey.trim()}
          className="flex items-center space-x-1.5 px-3.5 py-1.5 rounded-xl text-xs font-semibold bg-blue-600 hover:bg-blue-500 text-white shadow-sm shadow-blue-600/20 transition disabled:opacity-50 disabled:cursor-not-allowed"
        >
          {form.loading ? (
            <>
              <Loader2 className="w-3.5 h-3.5 animate-spin" />
              <span>{t("accessSshKeyInlineSaving")}</span>
            </>
          ) : (
            <>
              <KeyRound className="w-3.5 h-3.5" />
              <span>{t("accessSshKeyInlineSave")}</span>
            </>
          )}
        </button>
      </div>
    </div>
  );
}
