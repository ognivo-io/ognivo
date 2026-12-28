"use client";

import React, { useCallback } from "react";
import {
  Cpu,
  Layers,
  HardDrive,
  Globe,
  Server,
  Box,
  Clock,
  Shield,
  User as UserIcon,
  AlertCircle,
  Copy,
  Check,
  ShieldBan,
} from "lucide-react";
import { VirtualMachine, User } from "@/lib/api";
import { useI18n } from "@/lib/i18n/I18nContext";
import { useCopyFeedback } from "@/lib/hooks/useCopyFeedback";
import { formatPlanRam } from "@/components/plans/VpsPlanCard";
import { computeVmSummaryStatus } from "./vmRealtimeMerge";
import { formatMismatchTooltip, resolveObservedAddress } from "./networkMismatchHelpers";

interface VmOverviewTabProps {
  vm: VirtualMachine;
  user: User | null;
  isAdmin: boolean;
  onVmUpdated?: (vm: VirtualMachine) => void;
}

export function VmOverviewTab({ vm, isAdmin }: VmOverviewTabProps) {
  const { t } = useI18n();
  const { copiedKey: copiedAddress, markCopied } = useCopyFeedback();

  const handleCopyAddress = useCallback((address: string) => {
    if (typeof navigator !== "undefined" && navigator.clipboard) {
      void navigator.clipboard.writeText(address);
    }
    markCopied(address);
  }, [markCopied]);

  const primaryIp = vm.network?.primary?.address ?? vm.ipv4_address ?? "—";
  const macAddress = vm.network?.primary?.mac_address ?? vm.mac_address ?? "—";
  const netStatus =
    vm.network_status ??
    vm.network?.primary?.status ??
    (primaryIp === "—" ? "unassigned" : "unverified");
  const isManualNetwork = vm.network?.settings?.mode === "manual";
  const showOperatorManaged = isManualNetwork && netStatus.toLowerCase() !== "observed";
  const gateway = vm.network?.settings?.gateway ?? "—";
  const dnsServers = vm.network?.settings?.dns?.length
    ? vm.network.settings.dns.join(", ")
    : "—";
  const netMode = vm.network?.settings?.mode ?? "—";

  const v4Entry = vm.network?.addresses?.find((a) => a.family === 4);
  const v6Entry = vm.network?.addresses?.find((a) => a.family === 6);
  const v4Address = v4Entry?.address ?? vm.network?.primary?.address ?? vm.ipv4_address ?? null;
  const v6Address = v6Entry?.address ?? vm.ipv6_address ?? null;
  const v4Observed = resolveObservedAddress({
    entryObserved: v4Entry?.observed_address,
    primaryObserved: vm.network?.primary?.observed_address,
    topLevelObserved: vm.observed_ipv4_address,
  });
  const v6Observed = resolveObservedAddress({
    entryObserved: v6Entry?.observed_address,
    topLevelObserved: vm.observed_ipv6_address,
  });
  const isDualStack = Boolean(v6Address);

  const familySettings4 = vm.network?.settings_by_family?.["4"];
  const familySettings6 = vm.network?.settings_by_family?.["6"];

  const dualStackRows = isDualStack
    ? [
        ...(v4Address
          ? [
              {
                family: 4 as const,
                label: t("ipVersionIpv4"),
                address: v4Address,
                observedAddress: v4Observed,
                status:
                  vm.network_status ??
                  v4Entry?.status ??
                  vm.network?.primary?.status ??
                  "assigned",
                prefix: v4Entry?.prefix ?? familySettings4?.prefix ?? vm.network?.settings?.prefix ?? null,
                gateway: v4Entry?.gateway ?? familySettings4?.gateway ?? vm.network?.settings?.gateway ?? null,
                mode: familySettings4?.mode ?? vm.network?.settings?.mode ?? null,
              },
            ]
          : []),
        ...(v6Address
          ? [
              {
                family: 6 as const,
                label: t("ipVersionIpv6"),
                address: v6Address,
                observedAddress: v6Observed,
                status: vm.ipv6_network_status ?? v6Entry?.status ?? "assigned",
                prefix: v6Entry?.prefix ?? familySettings6?.prefix ?? null,
                gateway: v6Entry?.gateway ?? familySettings6?.gateway ?? null,
                mode: familySettings6?.mode ?? vm.network?.settings?.mode ?? null,
              },
            ]
          : []),
      ]
    : [];

  const summaryStatus = isDualStack
    ? (vm.network?.summary_status ?? computeVmSummaryStatus(dualStackRows))
    : netStatus;

  const mergedDnsList = Array.from(
    new Set([
      ...(familySettings4?.dns ?? []),
      ...(familySettings6?.dns ?? []),
      ...(vm.network?.settings?.dns ?? []),
    ])
  );
  const dualStackDnsDisplay = mergedDnsList.length > 0 ? mergedDnsList.join(", ") : "—";

  const getNetworkStatusLabel = (status: string): string => {
    switch (status.toLowerCase()) {
      case "assigned":
        return t("networkStatusAssigned");
      case "waiting":
        return t("networkStatusWaiting");
      case "observed":
        return t("networkStatusObserved");
      case "mismatch":
        return t("networkStatusMismatch");
      case "unassigned":
        return t("networkStatusUnassigned");
      case "unverified":
      default:
        return t("networkStatusUnverified");
    }
  };

  const getNetworkStatusBadge = (status: string, manualOverride?: boolean) => {
    const manual = manualOverride ?? isManualNetwork;
    if (manual && status.toLowerCase() !== "observed") {
      return (
        <span
          title={t("networkOperatorManagedHint")}
          className="inline-flex items-center px-2 py-0.5 rounded text-[11px] font-medium bg-amber-500/10 text-amber-600 dark:text-amber-400 border border-amber-500/20"
        >
          <span className="w-1.5 h-1.5 rounded-full bg-amber-500 mr-1.5" />
          {t("networkOperatorManaged")}
        </span>
      );
    }
    switch (status.toLowerCase()) {
      case "assigned":
        return (
          <span className="inline-flex items-center px-2 py-0.5 rounded text-[11px] font-medium bg-emerald-500/10 text-emerald-600 dark:text-emerald-400 border border-emerald-500/20">
            <span className="w-1.5 h-1.5 rounded-full bg-emerald-500 mr-1.5" />
            {t("networkStatusAssigned")}
          </span>
        );
      case "waiting":
        return (
          <span
            title={t("networkStatusWaitingHint")}
            className="inline-flex items-center px-2 py-0.5 rounded text-[11px] font-medium bg-amber-500/10 text-amber-600 dark:text-amber-400 border border-amber-500/20"
          >
            <span className="w-1.5 h-1.5 rounded-full bg-amber-500 animate-pulse mr-1.5" />
            {t("networkStatusWaiting")}
          </span>
        );
      case "observed":
        return (
          <span className="inline-flex items-center px-2 py-0.5 rounded text-[11px] font-medium bg-blue-500/10 text-blue-600 dark:text-blue-400 border border-blue-500/20">
            <span className="w-1.5 h-1.5 rounded-full bg-blue-500 mr-1.5" />
            {t("networkStatusObserved")}
          </span>
        );
      case "mismatch":
        return (
          <span className="inline-flex items-center px-2 py-0.5 rounded text-[11px] font-medium bg-red-500/10 text-red-600 dark:text-red-400 border border-red-500/20">
            <span className="w-1.5 h-1.5 rounded-full bg-red-500 mr-1.5" />
            {t("networkStatusMismatch")}
          </span>
        );
      case "unassigned":
        return (
          <span className="inline-flex items-center px-2 py-0.5 rounded text-[11px] font-medium bg-zinc-100 dark:bg-zinc-800/80 text-zinc-500 dark:text-zinc-400 border border-zinc-200 dark:border-zinc-700">
            <span className="w-1.5 h-1.5 rounded-full bg-zinc-400 mr-1.5" />
            {t("networkStatusUnassigned")}
          </span>
        );
      case "unverified":
      default:
        return (
          <span className="inline-flex items-center px-2 py-0.5 rounded text-[11px] font-medium bg-zinc-200 dark:bg-zinc-800 text-zinc-600 dark:text-zinc-400 border border-zinc-300 dark:border-zinc-700">
            <span className="w-1.5 h-1.5 rounded-full bg-zinc-400 mr-1.5" />
            {t("networkStatusUnverified")}
          </span>
        );
    }
  };

  return (
    <div className="space-y-6">
      {vm.is_suspended && (
        <div
          data-testid="vm-overview-locked-banner"
          className="p-4 rounded-xl bg-rose-500/10 border border-rose-500/25 flex items-start space-x-3 text-xs text-rose-700 dark:text-rose-300"
        >
          <ShieldBan className="w-5 h-5 text-rose-500 flex-shrink-0 mt-0.5" />
          <div className="space-y-1">
            <div className="font-semibold text-rose-800 dark:text-rose-200">
              {t("suspensionLockedBannerTitle")}
            </div>
            <div>{t("suspensionLockedBannerTenantDesc")}</div>
            {vm.locks && vm.locks.length > 0 ? (
              <ul className="space-y-1 text-[11px] pt-0.5">
                {vm.locks.map((lock) => (
                  <li key={lock.scope} className="flex flex-wrap gap-x-3 gap-y-0.5">
                    <span className="font-semibold uppercase tracking-wide">{lock.scope}</span>
                    <span>
                      {t("suspensionReasonLabel")}:{" "}
                      <span className="font-semibold">{lock.reason}</span>
                    </span>
                    {isAdmin && lock.note && (
                      <span>
                        {t("suspensionNoteDisplayLabel")}:{" "}
                        <span className="font-mono">{lock.note}</span>
                      </span>
                    )}
                  </li>
                ))}
              </ul>
            ) : (
              <div className="flex flex-wrap gap-x-4 gap-y-1 text-[11px] pt-0.5">
                {vm.suspension_reason && (
                  <span>
                    {t("suspensionReasonLabel")}:{" "}
                    <span className="font-semibold">{vm.suspension_reason}</span>
                  </span>
                )}
                {isAdmin && vm.suspended_by_source && (
                  <span>
                    {t("suspensionSourceLabel")}:{" "}
                    <span className="font-semibold">{vm.suspended_by_source}</span>
                  </span>
                )}
                {isAdmin && vm.suspension_note && (
                  <span>
                    {t("suspensionNoteDisplayLabel")}:{" "}
                    <span className="font-mono">{vm.suspension_note}</span>
                  </span>
                )}
              </div>
            )}
          </div>
        </div>
      )}

      {vm.status.toLowerCase() === "failed" && vm.failure_reason && (
        <div className="p-4 rounded-xl bg-red-500/10 border border-red-500/25 flex items-start space-x-3 text-xs text-red-700 dark:text-red-300">
          <AlertCircle className="w-5 h-5 text-red-500 flex-shrink-0 mt-0.5" />
          <div className="space-y-1">
            <div className="font-semibold text-red-800 dark:text-red-200">
              Provisioning Failure Reason
            </div>
            <div className="font-mono text-[11px] break-all leading-relaxed">
              {vm.failure_reason}
            </div>
          </div>
        </div>
      )}

      {/* Specifications Grid */}
      <div className="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-4 gap-4">
        {/* CPU */}
        <div className="p-4 rounded-xl bg-zinc-50 dark:bg-zinc-800/40 border border-zinc-200 dark:border-zinc-800 flex items-center space-x-3.5">
          <div className="p-2.5 rounded-xl bg-blue-500/10 text-blue-600 dark:text-blue-400">
            <Cpu className="w-5 h-5" />
          </div>
          <div>
            <div className="text-[11px] font-medium text-zinc-500 dark:text-zinc-400">
              {t("cpu")}
            </div>
            <div className="text-base font-semibold text-zinc-900 dark:text-zinc-100">
              {vm.cpu_cores} vCPU
            </div>
          </div>
        </div>

        {/* RAM */}
        <div className="p-4 rounded-xl bg-zinc-50 dark:bg-zinc-800/40 border border-zinc-200 dark:border-zinc-800 flex items-center space-x-3.5">
          <div className="p-2.5 rounded-xl bg-purple-500/10 text-purple-600 dark:text-purple-400">
            <Layers className="w-5 h-5" />
          </div>
          <div>
            <div className="text-[11px] font-medium text-zinc-500 dark:text-zinc-400">
              {t("ram")}
            </div>
            <div className="text-base font-semibold text-zinc-900 dark:text-zinc-100">
              {formatPlanRam(vm.ram_mb)}
            </div>
          </div>
        </div>

        {/* Storage */}
        <div className="p-4 rounded-xl bg-zinc-50 dark:bg-zinc-800/40 border border-zinc-200 dark:border-zinc-800 flex items-center space-x-3.5">
          <div className="p-2.5 rounded-xl bg-emerald-500/10 text-emerald-600 dark:text-emerald-400">
            <HardDrive className="w-5 h-5" />
          </div>
          <div>
            <div className="text-[11px] font-medium text-zinc-500 dark:text-zinc-400">
              {t("disk")}
            </div>
            <div className="text-base font-semibold text-zinc-900 dark:text-zinc-100">
              {vm.disk_gb} GiB
            </div>
          </div>
        </div>

        {/* Instance Type */}
        <div className="p-4 rounded-xl bg-zinc-50 dark:bg-zinc-800/40 border border-zinc-200 dark:border-zinc-800 flex items-center space-x-3.5">
          <div className="p-2.5 rounded-xl bg-amber-500/10 text-amber-600 dark:text-amber-400">
            <Box className="w-5 h-5" />
          </div>
          <div>
            <div className="text-[11px] font-medium text-zinc-500 dark:text-zinc-400">
              {t("virtualizationMode")}
            </div>
            <div className="text-sm font-semibold text-zinc-900 dark:text-zinc-100 capitalize">
              {vm.instance_type === "virtual-machine" ? "KVM Machine" : "Container"}
            </div>
          </div>
        </div>
      </div>

      {/* Network Configuration Block */}
      <div className="rounded-xl border border-zinc-200 dark:border-zinc-800 bg-zinc-50/50 dark:bg-zinc-800/30 overflow-hidden">
        <div className="px-5 py-3.5 bg-zinc-100/70 dark:bg-zinc-800/60 border-b border-zinc-200 dark:border-zinc-800 flex items-center justify-between">
          <div className="flex items-center space-x-2 text-xs font-semibold text-zinc-900 dark:text-zinc-100">
            <Globe className="w-4 h-4 text-blue-500" />
            <span>Network Configuration</span>
          </div>
          <div>
            {isDualStack
              ? getNetworkStatusBadge(
                  summaryStatus,
                  dualStackRows.length > 0 && dualStackRows.every((r) => r.mode === "manual")
                )
              : getNetworkStatusBadge(netStatus)}
          </div>
        </div>
        {isDualStack ? (
          <div className="p-5 space-y-5 text-xs" data-testid="vm-overview-dual-stack">
            <div>
              <div className="text-zinc-400 font-medium mb-2">{t("networkAddresses")}</div>
              <div className="space-y-2.5">
                {dualStackRows.map((row) => {
                  const isCopied = copiedAddress === row.address;
                  return (
                    <div
                      key={row.family}
                      data-testid={`vm-overview-address-family-${row.family}`}
                      className="p-3.5 rounded-xl bg-white dark:bg-zinc-900/70 border border-zinc-200 dark:border-zinc-800 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2.5"
                    >
                      <div className="space-y-1 min-w-0">
                        <div className="flex items-center gap-2 flex-wrap">
                          <span
                            className={`inline-flex items-center px-2 py-0.5 rounded text-[10px] font-semibold border ${
                              row.family === 6
                                ? "bg-teal-500/10 text-teal-700 dark:text-teal-300 border-teal-500/20"
                                : "bg-blue-500/10 text-blue-700 dark:text-blue-300 border-blue-500/20"
                            }`}
                          >
                            {row.label}
                          </span>
                          <span className="font-mono text-sm font-semibold text-zinc-900 dark:text-zinc-100 break-all">
                            {row.address}
                          </span>
                          <button
                            type="button"
                            onClick={() => handleCopyAddress(row.address)}
                            title={isCopied ? t("ipCopied") : t("copyIp")}
                            aria-label={t("copyIp")}
                            className="text-zinc-400 hover:text-zinc-700 dark:hover:text-zinc-200 transition flex-shrink-0"
                          >
                            {isCopied ? (
                              <Check className="w-3.5 h-3.5 text-emerald-500" />
                            ) : (
                              <Copy className="w-3.5 h-3.5" />
                            )}
                          </button>
                        </div>
                        <div className="flex items-center flex-wrap gap-x-4 gap-y-1 text-[11px] text-zinc-500 dark:text-zinc-400">
                          {row.prefix !== null && row.prefix !== undefined && (
                            <span>
                              {t("networkPrefix")}:{" "}
                              <span className="font-mono text-zinc-800 dark:text-zinc-200">
                                /{row.prefix}
                              </span>
                            </span>
                          )}
                          <span>
                            {t("networkGateway")}:{" "}
                            <span className="font-mono text-zinc-800 dark:text-zinc-200">
                              {row.gateway || "—"}
                            </span>
                          </span>
                          {row.mode && (
                            <span>
                              {t("networkMode")}:{" "}
                              <span className="font-mono uppercase text-zinc-800 dark:text-zinc-200">
                                {row.mode}
                              </span>
                            </span>
                          )}
                        </div>
                        {row.status.toLowerCase() === "mismatch" && row.observedAddress && (
                          <div
                            title={formatMismatchTooltip(
                              row.address,
                              row.observedAddress,
                              t("networkStatusMismatchDetail"),
                              t("networkStatusMismatchHint")
                            )}
                            className="text-[11px] text-red-600 dark:text-red-400 font-medium"
                          >
                            {t("networkExpectedIp")}: <span className="font-mono">{row.address}</span>
                            {" · "}
                            {t("networkObservedIp")}: <span className="font-mono">{row.observedAddress}</span>
                          </div>
                        )}
                      </div>
                      <div className="flex-shrink-0">
                        {getNetworkStatusBadge(row.status, row.mode === "manual")}
                      </div>
                    </div>
                  );
                })}
              </div>
            </div>

            <div className="grid grid-cols-1 sm:grid-cols-3 gap-y-4 gap-x-6 pt-2 border-t border-zinc-200/70 dark:border-zinc-800/70">
              <div>
                <div className="text-zinc-400 font-medium mb-1">{t("macAddress")}</div>
                <div className="font-mono text-zinc-800 dark:text-zinc-200">{macAddress}</div>
              </div>

              <div>
                <div className="text-zinc-400 font-medium mb-1">{t("networkDns")}</div>
                <div className="font-mono text-zinc-800 dark:text-zinc-200 break-all">
                  {dualStackDnsDisplay}
                </div>
              </div>

              <div>
                <div className="text-zinc-400 font-medium mb-1">{t("networkSummaryStatus")}</div>
                <div className="font-medium text-zinc-800 dark:text-zinc-200">
                  {dualStackRows.length > 0 &&
                  dualStackRows.every((r) => r.mode === "manual") &&
                  summaryStatus.toLowerCase() !== "observed"
                    ? t("networkOperatorManaged")
                    : getNetworkStatusLabel(summaryStatus)}
                </div>
              </div>
            </div>
          </div>
        ) : (
          <div className="p-5 grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 gap-y-4 gap-x-6 text-xs">
            <div>
              <div className="text-zinc-400 font-medium mb-1">{t("colIp")}</div>
              <div className="font-mono text-sm font-semibold text-zinc-900 dark:text-zinc-100">
                {primaryIp}
              </div>
            </div>

            <div>
              <div className="text-zinc-400 font-medium mb-1">{t("macAddress")}</div>
              <div className="font-mono text-zinc-800 dark:text-zinc-200">{macAddress}</div>
            </div>

            <div>
              <div className="text-zinc-400 font-medium mb-1">{t("networkMode")}</div>
              <div className="font-mono text-zinc-800 dark:text-zinc-200 uppercase">
                {netMode}
              </div>
            </div>

            <div>
              <div className="text-zinc-400 font-medium mb-1">{t("networkGateway")}</div>
              <div className="font-mono text-zinc-800 dark:text-zinc-200">{gateway}</div>
            </div>

            <div>
              <div className="text-zinc-400 font-medium mb-1">{t("networkDns")}</div>
              <div className="font-mono text-zinc-800 dark:text-zinc-200">{dnsServers}</div>
            </div>

            <div>
              <div className="text-zinc-400 font-medium mb-1">{t("networkStatus")}</div>
              <div className="font-medium text-zinc-800 dark:text-zinc-200">
                {showOperatorManaged ? t("networkOperatorManaged") : getNetworkStatusLabel(netStatus)}
              </div>
              {netStatus.toLowerCase() === "mismatch" && v4Observed && (
                <div
                  title={formatMismatchTooltip(
                    primaryIp,
                    v4Observed,
                    t("networkStatusMismatchDetail"),
                    t("networkStatusMismatchHint")
                  )}
                  className="mt-1 text-[11px] text-red-600 dark:text-red-400"
                >
                  {t("networkExpectedIp")}: <span className="font-mono">{primaryIp}</span>
                  {" · "}
                  {t("networkObservedIp")}: <span className="font-mono">{v4Observed}</span>
                </div>
              )}
            </div>
          </div>
        )}
      </div>

      {/* Host & Platform Metadata */}
      <div className="rounded-xl border border-zinc-200 dark:border-zinc-800 bg-white dark:bg-zinc-900 overflow-hidden">
        <div className="px-5 py-3.5 bg-zinc-50 dark:bg-zinc-800/40 border-b border-zinc-200 dark:border-zinc-800 flex items-center space-x-2 text-xs font-semibold text-zinc-900 dark:text-zinc-100">
          <Server className="w-4 h-4 text-emerald-500" />
          <span>Infrastructure & Placement</span>
        </div>
        <div className="p-5 grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 gap-y-4 gap-x-6 text-xs">
          <div>
            <div className="text-zinc-400 font-medium mb-1">{t("hostNode")}</div>
            <div className="font-medium text-zinc-800 dark:text-zinc-200 flex items-center space-x-1.5">
              <Server className="w-3.5 h-3.5 text-zinc-400" />
              <span>{vm.host?.name || (vm.host_id ? `Host #${vm.host_id}` : "Auto-assigned")}</span>
            </div>
          </div>

          <div>
            <div className="text-zinc-400 font-medium mb-1">Incus Project</div>
            <div className="font-mono text-zinc-800 dark:text-zinc-200 flex items-center space-x-1.5">
              <Shield className="w-3.5 h-3.5 text-zinc-400" />
              <span>{vm.incus_project}</span>
            </div>
          </div>

          <div>
            <div className="text-zinc-400 font-medium mb-1">{t("osImage")}</div>
            <div className="text-zinc-800 dark:text-zinc-200">
              <div className="font-semibold text-xs">{vm.os_image_alias || vm.os_image.replace("images:", "")}</div>
              {vm.os_image_alias && vm.os_image_alias !== vm.os_image && (
                <div className="text-[10px] font-mono text-zinc-400">{vm.os_image}</div>
              )}
            </div>
          </div>

          {isAdmin && vm.user && (
            <div>
              <div className="text-zinc-400 font-medium mb-1">{t("owner")}</div>
              <div className="font-medium text-zinc-800 dark:text-zinc-200 flex items-center space-x-1.5">
                <UserIcon className="w-3.5 h-3.5 text-zinc-400" />
                <span>
                  {vm.user.name} ({vm.user.email})
                </span>
              </div>
            </div>
          )}

          <div>
            <div className="text-zinc-400 font-medium mb-1">{t("created")}</div>
            <div className="text-zinc-800 dark:text-zinc-200 flex items-center space-x-1.5">
              <Clock className="w-3.5 h-3.5 text-zinc-400" />
              <span>{new Date(vm.created_at).toLocaleString()}</span>
            </div>
          </div>
        </div>
      </div>
    </div>
  );
}
