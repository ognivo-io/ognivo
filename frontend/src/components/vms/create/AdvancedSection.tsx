"use client";

import React from "react";
import { AlertTriangle, FileCode2 } from "lucide-react";
import { useI18n } from "@/lib/i18n/I18nContext";
import { CollapsibleSection } from "./CollapsibleSection";
import { buildAdvancedSummary } from "./createVmHelpers";

export interface AdvancedSectionProps {
  visible: boolean;
  cloudInitUserData: string;
  onCloudInitChange: (val: string) => void;
  cloudInitFieldError: string | null;
  isOpen: boolean;
  onToggle: () => void;
  sectionRef?: React.RefObject<HTMLDivElement | null>;
}

/**
 * Collapsible Advanced section for custom cloud-init user-data, rendered only when allowed.
 */
export function AdvancedSection({
  visible,
  cloudInitUserData,
  onCloudInitChange,
  cloudInitFieldError,
  isOpen,
  onToggle,
  sectionRef,
}: AdvancedSectionProps) {
  const { t } = useI18n();

  if (!visible) {
    return null;
  }

  const summary = buildAdvancedSummary(cloudInitUserData, {
    none: t("advancedSummaryNone"),
    custom: t("advancedSummaryCustom"),
  });

  return (
    <CollapsibleSection
      title={t("advancedSectionTitle")}
      subtitle={t("advancedSectionSubtitle")}
      icon={<FileCode2 className="w-4 h-4 text-amber-500" />}
      summary={summary}
      isOpen={isOpen}
      onToggle={onToggle}
      hasError={Boolean(cloudInitFieldError)}
      testId="create-vm-advanced-section"
      sectionRef={sectionRef}
    >
      <div className="space-y-2.5">
        <div className="p-2.5 rounded-xl bg-amber-500/10 border border-amber-500/25 text-[11px] text-amber-700 dark:text-amber-300 flex items-start space-x-2">
          <AlertTriangle className="w-3.5 h-3.5 text-amber-500 flex-shrink-0 mt-0.5" />
          <span>{t("accessCloudInitUnreachableWarning")}</span>
        </div>

        <div className="space-y-1.5">
          <label className="block text-xs font-medium text-gray-700 dark:text-gray-300">
            {t("accessCloudInitLabel")}
          </label>
          <textarea
            rows={4}
            value={cloudInitUserData}
            onChange={(e) => onCloudInitChange(e.target.value)}
            aria-invalid={Boolean(cloudInitFieldError)}
            placeholder={t("accessCloudInitPlaceholder")}
            className={`w-full bg-white dark:bg-gray-900 border rounded-xl px-3.5 py-2 text-xs font-mono text-gray-900 dark:text-white focus:outline-none focus:ring-1 transition resize-y ${
              cloudInitFieldError
                ? "border-red-500 focus:border-red-500 focus:ring-red-500"
                : "border-gray-200 dark:border-gray-800 focus:border-blue-500 focus:ring-blue-500"
            }`}
          />
          {cloudInitFieldError ? (
            <p className="text-[11px] text-red-500 font-medium">
              {cloudInitFieldError}
            </p>
          ) : (
            <p className="text-[11px] text-gray-500 dark:text-gray-400">
              {t("accessCloudInitHint")}
            </p>
          )}
        </div>
      </div>
    </CollapsibleSection>
  );
}
