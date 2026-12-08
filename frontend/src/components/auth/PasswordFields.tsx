"use client";

import React from "react";
import { Lock, Eye, EyeOff } from "lucide-react";
import { useI18n } from "@/lib/i18n/I18nContext";

interface PasswordFieldsProps {
  password: string;
  onPasswordChange: (value: string) => void;
  passwordLabel: string;
  passwordLabelRight?: React.ReactNode;
  showPassword: boolean;
  onToggleShowPassword: () => void;
  autoComplete?: string;
  autoFocus?: boolean;
  showConfirm?: boolean;
  passwordConfirmation?: string;
  onPasswordConfirmationChange?: (value: string) => void;
  confirmPasswordLabel?: string;
}

/**
 * Shared password input with visibility toggle and optional confirmation field
 * with inline mismatch validation, used across registration and password reset.
 */
export function PasswordFields({
  password,
  onPasswordChange,
  passwordLabel,
  passwordLabelRight,
  showPassword,
  onToggleShowPassword,
  autoComplete,
  autoFocus = false,
  showConfirm = true,
  passwordConfirmation = "",
  onPasswordConfirmationChange,
  confirmPasswordLabel,
}: PasswordFieldsProps) {
  const { t } = useI18n();
  const mismatch = showConfirm && passwordConfirmation.length > 0 && password !== passwordConfirmation;

  const inputClass =
    "w-full bg-gray-50 dark:bg-gray-950 border border-gray-200 dark:border-gray-800 rounded-xl px-3.5 py-2.5 text-sm text-gray-900 dark:text-white focus:outline-none focus:border-blue-500 pl-9 pr-10 transition";

  return (
    <>
      <div>
        <div className="flex items-center justify-between mb-1.5">
          <label className="block text-xs font-medium text-gray-700 dark:text-gray-300">
            {passwordLabel}
          </label>
          {passwordLabelRight}
        </div>
        <div className="relative">
          <input
            type={showPassword ? "text" : "password"}
            required
            autoFocus={autoFocus}
            autoComplete={autoComplete}
            value={password}
            onChange={(e) => onPasswordChange(e.target.value)}
            placeholder="••••••••"
            className={inputClass}
          />
          <Lock className="w-4 h-4 text-gray-400 dark:text-gray-500 absolute left-3 top-3" />
          <button
            type="button"
            onClick={onToggleShowPassword}
            title={showPassword ? t("hidePassword") : t("showPassword")}
            className="p-1 rounded-lg text-gray-400 hover:text-gray-600 dark:hover:text-gray-200 absolute right-2.5 top-2.5 transition"
          >
            {showPassword ? <EyeOff className="w-4 h-4" /> : <Eye className="w-4 h-4" />}
          </button>
        </div>
      </div>

      {showConfirm && (
        <div>
          <label className="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1.5">
            {confirmPasswordLabel}
          </label>
          <div className="relative">
            <input
              type={showPassword ? "text" : "password"}
              required
              autoComplete={autoComplete}
              value={passwordConfirmation}
              onChange={(e) => onPasswordConfirmationChange?.(e.target.value)}
              placeholder="••••••••"
              className={`${inputClass} ${mismatch ? "border-red-500 focus:border-red-500" : ""}`}
            />
            <Lock className="w-4 h-4 text-gray-400 dark:text-gray-500 absolute left-3 top-3" />
          </div>
          {mismatch && (
            <p className="text-[11px] text-red-500 font-medium mt-1">{t("passwordsDoNotMatch")}</p>
          )}
        </div>
      )}
    </>
  );
}
