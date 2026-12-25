"use client";

import React, { useRef, useState } from "react";
import {
  AlertTriangle,
  Eye,
  EyeOff,
  Info,
  KeyRound,
  Loader2,
  Lock,
  Plus,
} from "lucide-react";
import type { SshKeyItem } from "@/lib/api";
import { useI18n } from "@/lib/i18n/I18nContext";
import { InlineAddSshKeyForm } from "../../ssh-keys/AddSshKeyForm";
import type { AccessMethod, PasswordSubMode } from "./createVmHelpers";

const SSH_KEYS_PREVIEW_LIMIT = 4;

export interface AccessCredentialsControlProps {
  testIdPrefix?: string;
  effectiveInstanceType: "virtual-machine" | "container";
  effectiveDefaultUser: string | null;
  showDefaultUserRow?: boolean;
  isSshServerAbsent: boolean;
  effectiveAccessMethod: AccessMethod;
  onSelectAccessMethod: (method: AccessMethod) => void;
  passwordSubMode: PasswordSubMode;
  onToggleCustomPasswordMode: (useCustom: boolean) => void;
  customPassword: string;
  onCustomPasswordChange: (val: string) => void;
  showCustomPassword: boolean;
  onToggleShowCustomPassword: () => void;
  passwordFieldError: string | null;
  showRootPasswordWarning: boolean;
  sshKeys: SshKeyItem[];
  sshKeysLoading: boolean;
  sshKeysLoadError: string | null;
  activeSshKeyIds: number[];
  onToggleSshKey: (keyId: number) => void;
  onSshKeyCreated: (sshKey: SshKeyItem) => void;
  sshKeyFieldError: string | null;
}

function focusElement(el: HTMLElement | null): void {
  if (!el) return;
  const run = () => {
    if (typeof el.focus === "function") {
      el.focus();
    }
  };
  if (typeof globalThis.requestAnimationFrame === "function") {
    globalThis.requestAnimationFrame(run);
  } else {
    run();
  }
}

/**
 * Shared two-card login-method selector (Password vs SSH key) with inline SSH key creation.
 */
export function AccessCredentialsControl({
  testIdPrefix = "create-vm",
  effectiveInstanceType,
  effectiveDefaultUser,
  showDefaultUserRow = true,
  isSshServerAbsent,
  effectiveAccessMethod,
  onSelectAccessMethod,
  passwordSubMode,
  onToggleCustomPasswordMode,
  customPassword,
  onCustomPasswordChange,
  showCustomPassword,
  onToggleShowCustomPassword,
  passwordFieldError,
  showRootPasswordWarning,
  sshKeys,
  sshKeysLoading,
  sshKeysLoadError,
  activeSshKeyIds,
  onToggleSshKey,
  onSshKeyCreated,
  sshKeyFieldError,
}: AccessCredentialsControlProps) {
  const { t } = useI18n();
  const [showAllSshKeys, setShowAllSshKeys] = useState(false);
  const [inlineAddKeyOpenOverride, setInlineAddKeyOpenOverride] = useState<
    boolean | null
  >(null);
  const [autoFocusInlineName, setAutoFocusInlineName] = useState(false);
  const addKeyToggleRef = useRef<HTMLButtonElement | null>(null);
  const inlineNameInputRef = useRef<HTMLInputElement | null>(null);

  const isVaultEmpty =
    !sshKeysLoading && !sshKeysLoadError && sshKeys.length === 0;
  const isInlineAddKeyOpen =
    inlineAddKeyOpenOverride !== null
      ? inlineAddKeyOpenOverride
      : isVaultEmpty;

  const visibleSshKeys =
    showAllSshKeys || sshKeys.length <= SSH_KEYS_PREVIEW_LIMIT
      ? sshKeys
      : sshKeys.slice(0, SSH_KEYS_PREVIEW_LIMIT);

  const handleToggleInlineForm = () => {
    const nextOpen = !isInlineAddKeyOpen;
    setInlineAddKeyOpenOverride(nextOpen);
    setAutoFocusInlineName(nextOpen);
    if (nextOpen) {
      focusElement(inlineNameInputRef.current);
    }
  };

  const handleInlineCreated = (createdKey: SshKeyItem) => {
    onSshKeyCreated(createdKey);
    setAutoFocusInlineName(false);
    setInlineAddKeyOpenOverride(false);
    focusElement(addKeyToggleRef.current);
  };

  const handleInlineCancel = () => {
    setAutoFocusInlineName(false);
    setInlineAddKeyOpenOverride(false);
    focusElement(addKeyToggleRef.current);
  };

  return (
    <div className="space-y-4">
      {showDefaultUserRow && effectiveDefaultUser && (
        <div className="flex items-center justify-between text-[11px] text-gray-500 dark:text-gray-400">
          <span>{t("accessDefaultUserLabel")}</span>
          <span className="px-2 py-0.5 rounded-lg bg-gray-200/70 dark:bg-gray-800 text-gray-700 dark:text-gray-300 font-mono">
            {effectiveDefaultUser}
          </span>
        </div>
      )}

      {/* Login Method Cards */}
      <div className="space-y-2">
        <label className="block text-xs font-medium text-gray-700 dark:text-gray-300">
          {t("accessLoginMethodLabel")}
        </label>
        <div
          className="grid grid-cols-1 sm:grid-cols-2 gap-2.5"
          role="radiogroup"
          aria-label={t("accessLoginMethodLabel")}
        >
          <button
            type="button"
            role="radio"
            aria-checked={effectiveAccessMethod === "password"}
            data-testid={`${testIdPrefix}-access-method-password`}
            onClick={() => onSelectAccessMethod("password")}
            className={`cursor-pointer p-3 rounded-xl border text-left transition ${
              effectiveAccessMethod === "password"
                ? "border-blue-500 bg-blue-500/10 ring-1 ring-blue-500/40 text-gray-900 dark:text-white"
                : "bg-white dark:bg-gray-900/60 border-gray-200 dark:border-gray-700 text-gray-700 dark:text-gray-300 hover:border-gray-300 dark:hover:border-gray-600 hover:bg-gray-50 dark:hover:bg-gray-800/60"
            }`}
          >
            <div className="flex items-center gap-2 text-xs font-semibold">
              <span
                aria-hidden="true"
                className={`flex h-4 w-4 shrink-0 items-center justify-center rounded-full border transition ${
                  effectiveAccessMethod === "password"
                    ? "border-blue-600 bg-blue-600"
                    : "border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900"
                }`}
              >
                {effectiveAccessMethod === "password" && (
                  <span className="h-1.5 w-1.5 rounded-full bg-white" />
                )}
              </span>
              <Lock className="w-3.5 h-3.5 text-blue-500 flex-shrink-0" />
              <span>{t("accessMethodPasswordTitle")}</span>
            </div>
            <div className="pl-6 text-[11px] text-gray-500 dark:text-gray-400 mt-1 leading-snug">
              {t("accessMethodPasswordDesc")}
            </div>
          </button>

          <button
            type="button"
            role="radio"
            aria-checked={effectiveAccessMethod === "ssh"}
            data-testid={`${testIdPrefix}-access-method-ssh`}
            disabled={isSshServerAbsent}
            title={
              isSshServerAbsent ? t("accessMethodSshDisabledHint") : undefined
            }
            onClick={() => onSelectAccessMethod("ssh")}
            className={`p-3 rounded-xl border text-left transition ${
              isSshServerAbsent
                ? "opacity-50 cursor-not-allowed bg-gray-100 dark:bg-gray-900/40 border-gray-200 dark:border-gray-800 text-gray-500 dark:text-gray-500"
                : effectiveAccessMethod === "ssh"
                  ? "cursor-pointer border-blue-500 bg-blue-500/10 ring-1 ring-blue-500/40 text-gray-900 dark:text-white"
                  : "cursor-pointer bg-white dark:bg-gray-900/60 border-gray-200 dark:border-gray-700 text-gray-700 dark:text-gray-300 hover:border-gray-300 dark:hover:border-gray-600 hover:bg-gray-50 dark:hover:bg-gray-800/60"
            }`}
          >
            <div className="flex items-center gap-2 text-xs font-semibold">
              <span
                aria-hidden="true"
                className={`flex h-4 w-4 shrink-0 items-center justify-center rounded-full border transition ${
                  isSshServerAbsent
                    ? "border-gray-300 dark:border-gray-700 bg-gray-200 dark:bg-gray-800"
                    : effectiveAccessMethod === "ssh"
                      ? "border-blue-600 bg-blue-600"
                      : "border-gray-300 dark:border-gray-600 bg-white dark:bg-gray-900"
                }`}
              >
                {!isSshServerAbsent && effectiveAccessMethod === "ssh" && (
                  <span className="h-1.5 w-1.5 rounded-full bg-white" />
                )}
              </span>
              <KeyRound className="w-3.5 h-3.5 text-blue-500 flex-shrink-0" />
              <span>{t("accessMethodSshTitle")}</span>
            </div>
            <div className="pl-6 text-[11px] text-gray-500 dark:text-gray-400 mt-1 leading-snug">
              {isSshServerAbsent
                ? t("accessMethodSshDisabledHint")
                : t("accessMethodSshDesc")}
            </div>
          </button>
        </div>
      </div>

      {/* SSH Server Absent Notice */}
      {isSshServerAbsent && (
        <div
          data-testid={`${testIdPrefix}-ssh-absent-notice`}
          className="p-3 rounded-xl bg-amber-500/10 border border-amber-500/25 text-xs text-amber-700 dark:text-amber-300 flex items-start space-x-2"
        >
          <AlertTriangle className="w-4 h-4 text-amber-500 flex-shrink-0 mt-0.5" />
          <div className="space-y-1">
            <div className="font-semibold">{t("accessSshServerAbsentTitle")}</div>
            <div>
              {effectiveInstanceType === "container"
                ? t("accessSshServerAbsentContainerWarning")
                : t("accessSshServerAbsentDesc")}
            </div>
          </div>
        </div>
      )}

      {/* Active Method Details */}
      {effectiveAccessMethod === "password" ? (
        <div className="space-y-3">
          {passwordSubMode === "generate" && (
            <div className="p-2.5 rounded-xl bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-800 text-[11px] text-gray-600 dark:text-gray-300 flex items-start space-x-2">
              <Info className="w-3.5 h-3.5 text-blue-500 flex-shrink-0 mt-0.5" />
              <span>{t("accessGeneratePasswordNote")}</span>
            </div>
          )}

          <label className="inline-flex items-center space-x-2 cursor-pointer text-xs font-medium text-gray-700 dark:text-gray-300 select-none">
            <input
              type="checkbox"
              checked={passwordSubMode === "custom"}
              onChange={(e) => onToggleCustomPasswordMode(e.target.checked)}
              className="rounded border-gray-300 dark:border-gray-700 text-blue-600 focus:ring-blue-500"
            />
            <span>{t("accessSetCustomPasswordToggle")}</span>
          </label>

          {passwordSubMode === "custom" && (
            <div className="space-y-1">
              <label className="block text-xs font-medium text-gray-700 dark:text-gray-300">
                {t("accessCustomPasswordLabel")}
              </label>
              <div className="relative">
                <input
                  type={showCustomPassword ? "text" : "password"}
                  value={customPassword}
                  onChange={(e) => onCustomPasswordChange(e.target.value)}
                  minLength={12}
                  maxLength={128}
                  required
                  aria-invalid={Boolean(passwordFieldError)}
                  placeholder={t("accessCustomPasswordPlaceholder")}
                  className={`w-full bg-white dark:bg-gray-900 border rounded-xl pl-3.5 pr-10 py-2 text-xs font-mono text-gray-900 dark:text-white focus:outline-none focus:ring-1 transition ${
                    passwordFieldError
                      ? "border-red-500 focus:border-red-500 focus:ring-red-500"
                      : "border-gray-200 dark:border-gray-800 focus:border-blue-500 focus:ring-blue-500"
                  }`}
                />
                <button
                  type="button"
                  onClick={onToggleShowCustomPassword}
                  aria-label={
                    showCustomPassword
                      ? t("accessHidePassword")
                      : t("accessShowPassword")
                  }
                  className="absolute right-2.5 top-1/2 -translate-y-1/2 p-1 text-gray-400 hover:text-gray-700 dark:hover:text-gray-200"
                >
                  {showCustomPassword ? (
                    <EyeOff className="w-3.5 h-3.5" />
                  ) : (
                    <Eye className="w-3.5 h-3.5" />
                  )}
                </button>
              </div>
              {passwordFieldError ? (
                <p className="text-[11px] text-red-500 font-medium">
                  {passwordFieldError}
                </p>
              ) : (
                <p className="text-[11px] text-gray-500 dark:text-gray-400">
                  {t("accessCustomPasswordHint")}
                </p>
              )}
            </div>
          )}

          {passwordSubMode !== "custom" && passwordFieldError && (
            <p className="text-[11px] text-red-500 font-medium">
              {passwordFieldError}
            </p>
          )}

          {showRootPasswordWarning && (
            <div
              data-testid={`${testIdPrefix}-root-password-warning`}
              className="p-2.5 rounded-xl bg-amber-500/10 border border-amber-500/25 text-[11px] text-amber-700 dark:text-amber-300 flex items-start space-x-2"
            >
              <AlertTriangle className="w-3.5 h-3.5 text-amber-500 flex-shrink-0 mt-0.5" />
              <span>{t("accessRootPasswordWarning")}</span>
            </div>
          )}
        </div>
      ) : (
        <div className="space-y-3">
          <div className="p-2.5 rounded-xl bg-blue-500/5 border border-blue-500/20 text-[11px] text-gray-600 dark:text-gray-300 flex items-start space-x-2">
            <Info className="w-3.5 h-3.5 text-blue-500 flex-shrink-0 mt-0.5" />
            <span>{t("accessSshPasswordDisabledHint")}</span>
          </div>

          <div className="space-y-2">
            <div className="flex items-center justify-between gap-2">
              <div className="flex items-center space-x-2">
                <label className="text-xs font-medium text-gray-700 dark:text-gray-300">
                  {t("accessSshKeysLabel")}
                </label>
                {activeSshKeyIds.length > 0 && (
                  <span className="text-[11px] font-medium text-blue-600 dark:text-blue-400">
                    {t("accessSshKeysSelectedCount", {
                      count: activeSshKeyIds.length,
                    })}
                  </span>
                )}
              </div>

              <button
                ref={addKeyToggleRef}
                type="button"
                data-testid={`${testIdPrefix}-add-ssh-key-toggle`}
                aria-expanded={isInlineAddKeyOpen}
                onClick={handleToggleInlineForm}
                className="inline-flex items-center space-x-1 text-[11px] font-semibold text-blue-600 dark:text-blue-400 hover:underline"
              >
                {!isInlineAddKeyOpen && <Plus className="w-3.5 h-3.5" />}
                <span>
                  {isInlineAddKeyOpen
                    ? t("accessAddSshKeyHide")
                    : t("accessAddSshKeyToggle")}
                </span>
              </button>
            </div>

            {isInlineAddKeyOpen && (
              <InlineAddSshKeyForm
                testId={`${testIdPrefix}-add-ssh-key-form`}
                autoFocusName={autoFocusInlineName}
                nameInputRef={inlineNameInputRef}
                onCreated={handleInlineCreated}
                onCancel={handleInlineCancel}
              />
            )}

            {sshKeysLoading && sshKeys.length === 0 ? (
              <div className="flex items-center space-x-2 py-2 text-xs text-gray-400">
                <Loader2 className="w-3.5 h-3.5 animate-spin text-blue-500" />
                <span>{t("accessSshKeysLoading")}</span>
              </div>
            ) : sshKeysLoadError && sshKeys.length === 0 ? (
              <div className="p-2.5 rounded-xl bg-red-500/10 border border-red-500/20 text-xs text-red-600 dark:text-red-400">
                {sshKeysLoadError}
              </div>
            ) : sshKeys.length === 0 ? (
              !isInlineAddKeyOpen && (
                <div className="p-2.5 rounded-xl bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-800 text-[11px] text-gray-500 dark:text-gray-400 flex items-start space-x-2">
                  <Info className="w-3.5 h-3.5 text-blue-500 flex-shrink-0 mt-0.5" />
                  <span>{t("accessSshKeysEmpty")}</span>
                </div>
              )
            ) : (
              <div className="space-y-1.5">
                {visibleSshKeys.map((sshKey) => {
                  const checked = activeSshKeyIds.includes(sshKey.id);
                  return (
                    <label
                      key={sshKey.id}
                      className={`flex items-center justify-between p-2.5 rounded-xl border cursor-pointer transition text-xs ${
                        checked
                          ? "bg-blue-50 dark:bg-blue-600/10 border-blue-500/60 text-gray-900 dark:text-white"
                          : "bg-white dark:bg-gray-900 border-gray-200 dark:border-gray-800 text-gray-700 dark:text-gray-300 hover:border-gray-300 dark:hover:border-gray-700"
                      }`}
                    >
                      <div className="flex items-center space-x-2.5 min-w-0">
                        <input
                          type="checkbox"
                          checked={checked}
                          onChange={() => onToggleSshKey(sshKey.id)}
                          className="rounded border-gray-300 dark:border-gray-700 text-blue-600 focus:ring-blue-500"
                        />
                        <span className="font-medium truncate">
                          {sshKey.name}
                        </span>
                      </div>
                      <span className="font-mono text-[10px] text-gray-400 ml-2 truncate max-w-[180px]">
                        {sshKey.fingerprint}
                      </span>
                    </label>
                  );
                })}

                {sshKeys.length > SSH_KEYS_PREVIEW_LIMIT && (
                  <button
                    type="button"
                    onClick={() => setShowAllSshKeys((prev) => !prev)}
                    className="text-[11px] font-semibold text-blue-600 dark:text-blue-400 hover:underline pt-0.5"
                  >
                    {showAllSshKeys
                      ? t("accessSshKeysShowLess")
                      : t("accessSshKeysShowAll", { count: sshKeys.length })}
                  </button>
                )}
              </div>
            )}

            {sshKeyFieldError ? (
              <p className="text-[11px] text-red-500 font-medium">
                {sshKeyFieldError}
              </p>
            ) : (
              !sshKeysLoading &&
              !sshKeysLoadError &&
              activeSshKeyIds.length === 0 && (
                <p className="text-[11px] text-amber-600 dark:text-amber-400 font-medium">
                  {t("accessSshKeysSelectRequiredHint")}
                </p>
              )
            )}
          </div>
        </div>
      )}
    </div>
  );
}
