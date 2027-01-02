"use client";

import React, { useState } from "react";
import { Eye, EyeOff } from "lucide-react";
import { useI18n } from "@/lib/i18n/I18nContext";

export interface PasswordInputProps
  extends Omit<React.InputHTMLAttributes<HTMLInputElement>, "type"> {
  leftIcon?: React.ReactNode;
  iconSize?: "sm" | "md";
}

export function PasswordInput({
  leftIcon,
  iconSize = "md",
  className = "",
  ...rest
}: PasswordInputProps) {
  const { t } = useI18n();
  const [visible, setVisible] = useState(false);

  const paddingLeft = leftIcon ? "pl-10" : "pl-3.5";
  const toggleIconClass = iconSize === "sm" ? "w-3.5 h-3.5" : "w-4 h-4";
  const toggleTopClass = iconSize === "sm" ? "top-1.5 right-2" : "top-2.5 right-2.5";

  return (
    <div className="relative">
      <input
        {...rest}
        type={visible ? "text" : "password"}
        className={`w-full ${paddingLeft} pr-10 py-2.5 rounded-xl bg-gray-50 dark:bg-gray-800/60 border border-gray-200 dark:border-gray-700 text-sm text-gray-900 dark:text-white transition focus:outline-none focus:ring-2 focus:ring-blue-500/50 ${className}`.trim()}
      />
      {leftIcon && (
        <span className="pointer-events-none absolute left-3.5 top-3 text-gray-400">
          {leftIcon}
        </span>
      )}
      <button
        type="button"
        onClick={() => setVisible((prev) => !prev)}
        title={visible ? t("hidePassword") : t("showPassword")}
        aria-label={visible ? t("hidePassword") : t("showPassword")}
        className={`p-1 rounded-lg text-gray-400 hover:text-gray-600 dark:hover:text-gray-200 absolute transition cursor-pointer ${toggleTopClass}`}
      >
        {visible ? <EyeOff className={toggleIconClass} /> : <Eye className={toggleIconClass} />}
      </button>
    </div>
  );
}
