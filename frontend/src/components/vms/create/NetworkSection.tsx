"use client";

import React from "react";
import { Network } from "lucide-react";
import { useI18n } from "@/lib/i18n/I18nContext";

export interface NetworkSectionProps {
  canAssignIpv6: boolean;
  effectiveAssignIpv6: boolean;
  onAssignIpv6Change: (checked: boolean) => void;
  hasEnoughDualStackIpQuota: boolean;
  availableIps?: number;
  hasError?: boolean;
  sectionRef?: React.RefObject<HTMLDivElement | null>;
}

/**
 * Compact non-collapsible Network (IPv4 / IPv4 + IPv6 dual-stack) selector rendered
 * when the selected node supports IPv6 so switching modes takes a single click.
 */
export function NetworkSection({
  canAssignIpv6,
  effectiveAssignIpv6,
  onAssignIpv6Change,
  hasEnoughDualStackIpQuota,
  availableIps,
  hasError = false,
  sectionRef,
}: NetworkSectionProps) {
  const { t } = useI18n();

  if (!canAssignIpv6) {
    return null;
  }

  const showErrorBorder = hasError || !hasEnoughDualStackIpQuota;

  return (
    <div
      ref={sectionRef}
      data-testid="create-vm-ipv6-option"
      className={`rounded-xl border px-4 py-3 transition-colors ${
        showErrorBorder
          ? "border-red-300 dark:border-red-800/80 bg-red-50/40 dark:bg-red-950/20"
          : "border-gray-200 dark:border-gray-800 bg-gray-50/60 dark:bg-gray-900/40"
      }`}
    >
      <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2.5">
        <div className="flex items-center space-x-2.5 min-w-0">
          <Network className="w-4 h-4 text-purple-500 flex-shrink-0" />
          <div className="min-w-0">
            <div className="text-xs font-semibold text-gray-900 dark:text-gray-100">
              {t("networkSectionTitle")}
            </div>
            <div className="text-[11px] text-gray-500 dark:text-gray-400 truncate">
              {t("networkSectionSubtitle")}
            </div>
          </div>
        </div>

        <div
          role="group"
          aria-label={t("networkSectionTitle")}
          className="inline-flex rounded-lg border border-gray-200 dark:border-gray-700 bg-white dark:bg-gray-950 p-0.5 flex-shrink-0"
        >
          <button
            type="button"
            data-testid="create-vm-ipv4-only"
            aria-pressed={!effectiveAssignIpv6}
            onClick={() => onAssignIpv6Change(false)}
            className={`px-2.5 py-1 rounded-md text-[11px] font-medium transition cursor-pointer ${
              !effectiveAssignIpv6
                ? "bg-blue-600 text-white shadow-sm"
                : "text-gray-600 dark:text-gray-400 hover:text-gray-900 dark:hover:text-gray-200"
            }`}
          >
            {t("networkSummaryIpv4Only")}
          </button>
          <button
            type="button"
            data-testid="create-vm-assign-ipv6"
            aria-pressed={effectiveAssignIpv6}
            onClick={() => onAssignIpv6Change(true)}
            className={`px-2.5 py-1 rounded-md text-[11px] font-medium transition cursor-pointer ${
              effectiveAssignIpv6
                ? "bg-blue-600 text-white shadow-sm"
                : "text-gray-600 dark:text-gray-400 hover:text-gray-900 dark:hover:text-gray-200"
            }`}
          >
            {t("networkSummaryDualStack")}
          </button>
        </div>
      </div>

      {effectiveAssignIpv6 && (
        <div className="mt-2 pl-6 space-y-1">
          <p
            data-testid="create-vm-ipv6-quota-hint"
            className="text-[11px] text-blue-600 dark:text-blue-400 font-medium"
          >
            {t("assignIpv6QuotaHint")}
          </p>
          {!hasEnoughDualStackIpQuota && (
            <p
              data-testid="create-vm-ipv6-quota-error"
              className="text-[11px] text-red-600 dark:text-red-400 font-medium"
            >
              {t("assignIpv6QuotaInsufficient", {
                available: Math.max(0, availableIps ?? 0),
              })}
            </p>
          )}
        </div>
      )}
    </div>
  );
}
