"use client";

import React from "react";
import { Loader2 } from "lucide-react";
import {
  TWO_FACTOR_BTN_DANGER,
  TWO_FACTOR_BTN_PRIMARY,
  TWO_FACTOR_BTN_SECONDARY,
} from "./twoFactorStyles";

export interface TwoFactorFormFooterProps {
  cancelLabel: string;
  submitLabel: string;
  onCancel: () => void;
  loading?: boolean;
  submitVariant?: "primary" | "danger";
  leftSlot?: React.ReactNode;
  className?: string;
}

export function TwoFactorFormFooter({
  cancelLabel,
  submitLabel,
  onCancel,
  loading = false,
  submitVariant = "primary",
  leftSlot,
  className = "",
}: TwoFactorFormFooterProps) {
  return (
    <div
      className={`flex items-center ${leftSlot ? "justify-between" : "justify-end"} gap-2 pt-3 border-t border-gray-100 dark:border-gray-800 ${className}`.trim()}
    >
      {leftSlot}
      <div className="flex items-center gap-2">
        <button
          type="button"
          onClick={onCancel}
          className={TWO_FACTOR_BTN_SECONDARY}
        >
          {cancelLabel}
        </button>
        <button
          type="submit"
          disabled={loading}
          className={submitVariant === "danger" ? TWO_FACTOR_BTN_DANGER : TWO_FACTOR_BTN_PRIMARY}
        >
          {loading && <Loader2 className="w-3.5 h-3.5 animate-spin" />}
          <span>{submitLabel}</span>
        </button>
      </div>
    </div>
  );
}
