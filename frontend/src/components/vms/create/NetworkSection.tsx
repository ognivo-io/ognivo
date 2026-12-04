"use client";

import React from "react";
import { Network } from "lucide-react";
import { useI18n } from "@/lib/i18n/I18nContext";
import { CollapsibleSection } from "./CollapsibleSection";
import { buildNetworkSummary } from "./createVmHelpers";

export interface NetworkSectionProps {
  canAssignIpv6: boolean;
  effectiveAssignIpv6: boolean;
  onAssignIpv6Change: (checked: boolean) => void;
  hasEnoughDualStackIpQuota: boolean;
  availableIps?: number;
  isOpen: boolean;
  onToggle: () => void;
  hasError?: boolean;
  sectionRef?: React.RefObject<HTMLDivElement | null>;
}

/**
 * Collapsible Network (IPv6 dual-stack) section rendered only when the selected node supports IPv6.
 */
export function NetworkSection({
  canAssignIpv6,
  effectiveAssignIpv6,
  onAssignIpv6Change,
  hasEnoughDualStackIpQuota,
  availableIps,
  isOpen,
  onToggle,
  hasError = false,
  sectionRef,
}: NetworkSectionProps) {
  const { t } = useI18n();

  if (!canAssignIpv6) {
    return null;
  }

  const summary = buildNetworkSummary(effectiveAssignIpv6, {
    ipv4Only: t("networkSummaryIpv4Only"),
    dualStack: t("networkSummaryDualStack"),
  });

  return (
    <CollapsibleSection
      title={t("networkSectionTitle")}
      subtitle={t("networkSectionSubtitle")}
      icon={<Network className="w-4 h-4 text-purple-500" />}
      summary={summary}
      isOpen={isOpen}
      onToggle={onToggle}
      hasError={hasError || !hasEnoughDualStackIpQuota}
      testId="create-vm-ipv6-option"
      sectionRef={sectionRef}
    >
      <div className="space-y-1.5">
        <label className="flex items-center space-x-2.5 cursor-pointer select-none">
          <input
            type="checkbox"
            data-testid="create-vm-assign-ipv6"
            checked={effectiveAssignIpv6}
            onChange={(e) => onAssignIpv6Change(e.target.checked)}
            className="rounded border-gray-300 dark:border-gray-700 text-blue-600 focus:ring-blue-500"
          />
          <span className="text-xs font-medium text-gray-800 dark:text-gray-200">
            {t("assignIpv6Label")}
          </span>
        </label>
        {effectiveAssignIpv6 && (
          <div className="pl-6 space-y-1">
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
    </CollapsibleSection>
  );
}
