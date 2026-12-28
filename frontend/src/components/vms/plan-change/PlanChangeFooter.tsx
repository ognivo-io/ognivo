"use client";

import React from "react";
import { Loader2 } from "lucide-react";
import type { VpsPlanChange, VpsPlanChangePreview } from "@/lib/api";
import type { TranslateFn } from "./planChangeI18n";
import {
  ChangePlanStep,
  isPlanChangeCancellableStatus,
} from "./planChangeStatus";

interface PlanChangeFooterProps {
  step: ChangePlanStep;
  canProceedFromSelect: boolean;
  preview: VpsPlanChangePreview | null;
  previewLoading: boolean;
  targetsLoading: boolean;
  submitting: boolean;
  cancelling: boolean;
  activeChange: VpsPlanChange | null;
  onClose: () => void;
  onBackToSelect: () => void;
  onBackToPreview: () => void;
  onNextFromSelect: () => void;
  onNextFromPreview: () => void;
  onSubmit: () => void;
  onCancelActive: () => void;
  t: TranslateFn;
}

/**
 * Step-aware modal footer with navigation, submission, and cancel actions.
 */
export function PlanChangeFooter({
  step,
  canProceedFromSelect,
  preview,
  previewLoading,
  targetsLoading,
  submitting,
  cancelling,
  activeChange,
  onClose,
  onBackToSelect,
  onBackToPreview,
  onNextFromSelect,
  onNextFromPreview,
  onSubmit,
  onCancelActive,
  t,
}: PlanChangeFooterProps) {
  return (
    <div className="px-6 py-4 border-t border-zinc-200 dark:border-zinc-800 bg-zinc-50/70 dark:bg-zinc-900 flex items-center justify-between gap-3">
      {step === "select" && (
        <>
          <button
            type="button"
            onClick={onClose}
            className="px-4 py-2 rounded-xl border border-zinc-200 dark:border-zinc-700 text-xs font-semibold text-zinc-700 dark:text-zinc-300 hover:bg-zinc-100 dark:hover:bg-zinc-800 transition"
          >
            {t("vpsPlanCancel")}
          </button>
          <button
            type="button"
            disabled={!canProceedFromSelect || previewLoading || targetsLoading}
            onClick={onNextFromSelect}
            className="inline-flex items-center gap-2 px-5 py-2 rounded-xl bg-blue-600 hover:bg-blue-500 text-white text-xs font-semibold shadow-sm shadow-blue-600/20 transition disabled:opacity-50"
          >
            {previewLoading && <Loader2 className="w-3.5 h-3.5 animate-spin" />}
            <span>{t("vpsPlanChangeNextButton")}</span>
          </button>
        </>
      )}

      {step === "preview" && (
        <>
          <button
            type="button"
            onClick={onBackToSelect}
            className="px-4 py-2 rounded-xl border border-zinc-200 dark:border-zinc-700 text-xs font-semibold text-zinc-700 dark:text-zinc-300 hover:bg-zinc-100 dark:hover:bg-zinc-800 transition"
          >
            {t("vpsPlanChangeBackButton")}
          </button>
          <button
            type="button"
            disabled={!preview?.can_submit}
            onClick={onNextFromPreview}
            className="inline-flex items-center gap-2 px-5 py-2 rounded-xl bg-blue-600 hover:bg-blue-500 text-white text-xs font-semibold shadow-sm shadow-blue-600/20 transition disabled:opacity-50"
          >
            <span>{t("vpsPlanChangeNextButton")}</span>
          </button>
        </>
      )}

      {step === "confirm" && (
        <>
          <button
            type="button"
            disabled={submitting}
            onClick={onBackToPreview}
            className="px-4 py-2 rounded-xl border border-zinc-200 dark:border-zinc-700 text-xs font-semibold text-zinc-700 dark:text-zinc-300 hover:bg-zinc-100 dark:hover:bg-zinc-800 transition disabled:opacity-50"
          >
            {t("vpsPlanChangeBackButton")}
          </button>
          <button
            type="button"
            disabled={submitting || !preview?.can_submit}
            onClick={onSubmit}
            className="inline-flex items-center gap-2 px-5 py-2 rounded-xl bg-blue-600 hover:bg-blue-500 text-white text-xs font-semibold shadow-sm shadow-blue-600/20 transition disabled:opacity-50"
          >
            {submitting && <Loader2 className="w-3.5 h-3.5 animate-spin" />}
            <span>
              {submitting
                ? t("vpsPlanChangeSubmittingButton")
                : t("vpsPlanChangeConfirmSubmitButton")}
            </span>
          </button>
        </>
      )}

      {step === "progress" && (
        <>
          <div>
            {activeChange && isPlanChangeCancellableStatus(activeChange.status) && (
              <button
                type="button"
                disabled={cancelling}
                onClick={onCancelActive}
                className="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl border border-red-500/30 bg-red-500/10 text-red-600 dark:text-red-400 hover:bg-red-500/20 text-xs font-semibold transition disabled:opacity-50"
              >
                {cancelling && <Loader2 className="w-3.5 h-3.5 animate-spin" />}
                <span>{t("vpsPlanChangeCancelButton")}</span>
              </button>
            )}
          </div>
          <button
            type="button"
            onClick={onClose}
            className="px-5 py-2 rounded-xl bg-zinc-900 dark:bg-zinc-100 text-white dark:text-zinc-900 hover:opacity-90 text-xs font-semibold transition"
          >
            {t("vpsPlanChangeDoneButton")}
          </button>
        </>
      )}
    </div>
  );
}
