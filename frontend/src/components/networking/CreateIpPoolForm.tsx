"use client";

import React, { useState, useEffect, useRef } from "react";
import { Server, Loader2, CheckCircle2 } from "lucide-react";
import { api, ApiError, IpPool, HostNode } from "@/lib/api";
import { useI18n } from "@/lib/i18n/I18nContext";
import {
  DEFAULT_DNS_SERVERS_V4,
  DEFAULT_DNS_SERVERS_V6,
  type IpFamily,
  PoolNetworkMode,
  parseCidrPrefix,
  calculateUsableRange,
  getFieldError,
} from "./cidrUtils";
import { IpPoolFormFields } from "./IpPoolFormFields";
import { useHostNetworkDiscovery } from "./useHostNetworkDiscovery";
import { validateIpPoolForm, buildIpPoolPayload } from "./ipPoolSchema";

export interface LockedIpPoolHost {
  id: number;
  name: string;
  region?: string | null;
}

export interface CreateIpPoolFormProps {
  /** When set, locks the target compute node and skips loading the host list. */
  lockedHost?: LockedIpPoolHost;
  formId?: string;
  hideFooter?: boolean;
  onSuccess: (newPool: IpPool) => void;
  onCancel?: () => void;
  submitLabel?: string;
  cancelLabel?: string;
  resetOnSuccess?: boolean;
  onSubmittingChange?: (submitting: boolean) => void;
  onDraftStateChange?: (hasDraft: boolean) => void;
}

/**
 * Reusable IP pool creation form shared between CreateIpPoolModal and the Node Onboarding Wizard.
 */
export function CreateIpPoolForm({
  lockedHost,
  formId,
  hideFooter = false,
  onSuccess,
  onCancel,
  submitLabel,
  cancelLabel,
  resetOnSuccess = false,
  onSubmittingChange,
  onDraftStateChange,
}: CreateIpPoolFormProps) {
  const { t } = useI18n();

  const [name, setName] = useState("");
  const [ipVersion, setIpVersion] = useState<IpFamily>(4);
  const [cidr, setCidr] = useState("");
  const [firstUsable, setFirstUsable] = useState("");
  const [lastUsable, setLastUsable] = useState("");
  const [parentInterface, setParentInterface] = useState("");
  const [isCustomInterface, setIsCustomInterface] = useState(false);
  const [networkMode, setNetworkMode] = useState<PoolNetworkMode>("routed");
  const [gateway, setGateway] = useState("");
  const [dnsServers, setDnsServers] = useState(DEFAULT_DNS_SERVERS_V4);
  const [excludedIps, setExcludedIps] = useState("");
  const [cooldownSeconds, setCooldownSeconds] = useState(300);
  const [description, setDescription] = useState("");
  const [isPublic, setIsPublic] = useState(true);
  const [hosts, setHosts] = useState<HostNode[]>([]);
  const [selectedHostId, setSelectedHostId] = useState<number | null>(lockedHost?.id ?? null);

  const effectiveHostId = lockedHost ? lockedHost.id : selectedHostId;

  const networkModeRef = useRef(networkMode);
  const parentInterfaceRef = useRef(parentInterface);
  const lastAutoRangeRef = useRef<{ first: string; last: string; gateway: string } | null>(null);
  useEffect(() => {
    networkModeRef.current = networkMode;
    parentInterfaceRef.current = parentInterface;
  });

  const { discoveredNetworks, discoveringHost } = useHostNetworkDiscovery(effectiveHostId, {
    onDiscovered: (nets) => {
      if (nets.length === 0) return;
      const currentMode = networkModeRef.current;
      const currentIface = parentInterfaceRef.current;
      const preferred = nets.find((n) => n.recommended_modes.includes(currentMode)) || nets[0];
      if (preferred && (currentIface === "" || !nets.some((n) => n.name === currentIface))) {
        setParentInterface(preferred.name);
        setIsCustomInterface(false);
      }
    },
  });

  const [loading, setLoading] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [fieldErrors, setFieldErrors] = useState<Record<string, string[]>>({});

  useEffect(() => {
    onSubmittingChange?.(loading);
  }, [loading, onSubmittingChange]);

  const hasDraft = Boolean(name.trim() || cidr.trim());
  useEffect(() => {
    onDraftStateChange?.(hasDraft);
  }, [hasDraft, onDraftStateChange]);

  const clearFieldError = (field: string) => {
    setFieldErrors((prev) => {
      if (!prev[field] && !Object.keys(prev).some((k) => k.startsWith(`${field}.`))) {
        return prev;
      }
      const next = { ...prev };
      delete next[field];
      for (const k of Object.keys(next)) {
        if (k.startsWith(`${field}.`)) {
          delete next[k];
        }
      }
      return next;
    });
  };

  useEffect(() => {
    if (lockedHost) return;
    api
      .getHosts()
      .then((res) => {
        setHosts(res.data);
        if (res.data.length > 0 && selectedHostId === null) {
          setSelectedHostId(res.data[0].id);
        }
      })
      .catch(console.error);
  }, [lockedHost, selectedHostId]);

  const resetFields = () => {
    setName("");
    setCidr("");
    setFirstUsable("");
    setLastUsable("");
    setGateway("");
    setExcludedIps("");
    setDescription("");
    setCooldownSeconds(300);
    setIsPublic(true);
    setFieldErrors({});
    setError(null);
    lastAutoRangeRef.current = null;
  };

  const handleIpVersionChange = (nextVersion: IpFamily) => {
    if (nextVersion === ipVersion) return;
    setIpVersion(nextVersion);
    clearFieldError("ip_version");
    clearFieldError("cidr");
    clearFieldError("gateway");
    clearFieldError("first_usable");
    clearFieldError("last_usable");
    clearFieldError("excluded_ips");
    clearFieldError("dns_servers");

    const trimmedDns = dnsServers.trim();
    if (
      trimmedDns === "" ||
      trimmedDns === DEFAULT_DNS_SERVERS_V4 ||
      trimmedDns === DEFAULT_DNS_SERVERS_V6
    ) {
      setDnsServers(nextVersion === 6 ? DEFAULT_DNS_SERVERS_V6 : DEFAULT_DNS_SERVERS_V4);
    }

    const prevAuto = lastAutoRangeRef.current;
    if (prevAuto) {
      if (firstUsable === prevAuto.first) setFirstUsable("");
      if (lastUsable === prevAuto.last) setLastUsable("");
      if (gateway === prevAuto.gateway) setGateway("");
    }
    lastAutoRangeRef.current = null;
  };

  const handleModeChange = (mode: PoolNetworkMode) => {
    const prevMode = networkMode;
    setNetworkMode(mode);
    clearFieldError("network_mode");
    clearFieldError("gateway");
    clearFieldError("cidr");

    const prevCalc = calculateUsableRange(cidr, prevMode, ipVersion);
    const nextCalc = calculateUsableRange(cidr, mode, ipVersion);
    if (prevCalc && nextCalc) {
      if (firstUsable === prevCalc.first) {
        setFirstUsable(nextCalc.first);
      }
      if (mode === "routed") {
        if (gateway === prevCalc.gateway) {
          setGateway("");
        }
      } else if (!gateway.trim()) {
        setGateway(nextCalc.gateway);
      }
    }
    lastAutoRangeRef.current = nextCalc ?? lastAutoRangeRef.current;

    if (discoveredNetworks.length > 0 && mode !== "manual" && !isCustomInterface) {
      const preferred = discoveredNetworks.find((n) => n.recommended_modes.includes(mode));
      if (preferred) {
        setParentInterface(preferred.name);
      }
    }
  };

  const handleCidrChange = (val: string) => {
    const prevAuto = lastAutoRangeRef.current ?? calculateUsableRange(cidr, networkMode, ipVersion);
    setCidr(val);
    clearFieldError("cidr");
    clearFieldError("gateway");
    const calculated = calculateUsableRange(val, networkMode, ipVersion);
    if (calculated) {
      if (
        !firstUsable ||
        (prevAuto && firstUsable === prevAuto.first) ||
        firstUsable === calculated.first
      ) {
        setFirstUsable(calculated.first);
      }
      if (
        !lastUsable ||
        (prevAuto && lastUsable === prevAuto.last) ||
        lastUsable === calculated.last
      ) {
        setLastUsable(calculated.last);
      }
      if (networkMode !== "routed" && (!gateway || (prevAuto && gateway === prevAuto.gateway))) {
        setGateway(calculated.gateway);
      }
      lastAutoRangeRef.current = calculated;
    }
  };

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    setError(null);
    setFieldErrors({});

    const values = {
      mode: "create" as const,
      ipVersion,
      name,
      hostId: effectiveHostId,
      cidr,
      firstUsable,
      lastUsable,
      parentInterface,
      networkMode,
      gateway,
      dnsServers,
      excludedIps,
      cooldownSeconds,
      description,
      isPublic,
    };
    const validationErrors = validateIpPoolForm(values, t);
    const firstError = Object.values(validationErrors)[0]?.[0];
    if (firstError) {
      setFieldErrors(validationErrors);
      setError(firstError);
      return;
    }
    if (!effectiveHostId) {
      return;
    }

    try {
      setLoading(true);

      const res = await api.adminCreateIpPool({
        ...buildIpPoolPayload(values),
        host_id: effectiveHostId,
        cidr: cidr.trim(),
        ip_version: ipVersion,
      });

      if (resetOnSuccess) {
        resetFields();
      }
      onSuccess(res.pool);
    } catch (err: unknown) {
      if (err instanceof ApiError) {
        if (err.errors) {
          setFieldErrors(err.errors);
        }
        setError(err.message);
      } else if (err instanceof Error) {
        setError(err.message);
      } else {
        setError(t("failedToCreatePool"));
      }
    } finally {
      setLoading(false);
    }
  };

  const cidrPrefix = parseCidrPrefix(cidr, ipVersion);
  const isL2Mode = networkMode === "bridged" || networkMode === "macvlan";
  const isGatewayRequired =
    isL2Mode ||
    (ipVersion === 4 && networkMode === "manual" && cidrPrefix !== null && cidrPrefix <= 30);

  const nameError = getFieldError(fieldErrors, "name");
  const hostError = getFieldError(fieldErrors, "host_id");
  const ipVersionError = getFieldError(fieldErrors, "ip_version");
  const cidrError = getFieldError(fieldErrors, "cidr");
  const networkModeError = getFieldError(fieldErrors, "network_mode");
  const parentInterfaceError = getFieldError(fieldErrors, "parent_interface");

  return (
    <>
      {error && (
        <div className="mb-5 p-3.5 rounded-xl bg-red-500/10 border border-red-500/20 text-xs text-red-600 dark:text-red-400">
          {error}
        </div>
      )}

      <form id={formId} method="post" onSubmit={handleSubmit} className="space-y-3.5">
        <IpPoolFormFields
          twoColumnLayout
          ipVersion={ipVersion}
          networkMode={networkMode}
          gateway={gateway}
          onGatewayChange={(v) => {
            setGateway(v);
            clearFieldError("gateway");
          }}
          firstUsable={firstUsable}
          onFirstUsableChange={(v) => {
            setFirstUsable(v);
            clearFieldError("first_usable");
          }}
          lastUsable={lastUsable}
          onLastUsableChange={(v) => {
            setLastUsable(v);
            clearFieldError("last_usable");
          }}
          dnsServers={dnsServers}
          onDnsServersChange={(v) => {
            setDnsServers(v);
            clearFieldError("dns_servers");
          }}
          cooldownSeconds={cooldownSeconds}
          onCooldownSecondsChange={(v) => {
            setCooldownSeconds(v);
            clearFieldError("cooldown_seconds");
          }}
          excludedIps={excludedIps}
          onExcludedIpsChange={(v) => {
            setExcludedIps(v);
            clearFieldError("excluded_ips");
          }}
          description={description}
          onDescriptionChange={(v) => {
            setDescription(v);
            clearFieldError("description");
          }}
          isPublic={isPublic}
          onIsPublicChange={setIsPublic}
          fieldErrors={fieldErrors}
          isGatewayRequired={isGatewayRequired}
          firstUsablePlaceholder={ipVersion === 6 ? "2001:db8:100::1" : "203.0.113.1"}
          lastUsablePlaceholder={ipVersion === 6 ? "2001:db8:100::ffff" : "203.0.113.254"}
          compactUsableInputs
          cooldownPlaceholder="300"
          showDescriptionPlaceholder
          beforeGatewaySlot={
            networkMode !== "manual" ? (
              <div>
                <label className="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1.5 flex items-center justify-between">
                  <span>{t("hostParentInterface")}</span>
                  {discoveringHost && <Loader2 className="w-3 h-3 animate-spin text-teal-500" />}
                </label>
                <select
                  required
                  value={isCustomInterface ? "__custom__" : parentInterface}
                  onChange={(e) => {
                    clearFieldError("parent_interface");
                    if (e.target.value === "__custom__") {
                      setIsCustomInterface(true);
                    } else {
                      setIsCustomInterface(false);
                      setParentInterface(e.target.value);
                    }
                  }}
                  className={`w-full px-3.5 py-2.5 rounded-xl bg-gray-50 dark:bg-gray-800/60 border ${
                    parentInterfaceError
                      ? "border-red-500 dark:border-red-500/70"
                      : "border-gray-200 dark:border-gray-700"
                  } text-sm text-gray-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-teal-500/50 font-mono`}
                >
                  {discoveringHost && discoveredNetworks.length === 0 ? (
                    <option value="" disabled>
                      {t("detectingHostInterfaces")}
                    </option>
                  ) : (
                    <option value="" disabled>
                      {t("selectHostInterface")}
                    </option>
                  )}
                  {discoveredNetworks.length === 0 && !discoveringHost && (
                    <>
                      <option value="eno1">eno1</option>
                      <option value="incusbr0">incusbr0</option>
                      <option value="lxdbr0">lxdbr0</option>
                    </>
                  )}
                  {discoveredNetworks.map((net) => (
                    <option key={net.name} value={net.name}>
                      {net.name} ({net.type}
                      {net.addresses && net.addresses.length > 0 ? `: ${net.addresses.join(", ")}` : ""})
                    </option>
                  ))}
                  {parentInterface &&
                    !isCustomInterface &&
                    !discoveredNetworks.some((n) => n.name === parentInterface) &&
                    (discoveredNetworks.length > 0 ||
                      discoveringHost ||
                      !["eno1", "incusbr0", "lxdbr0"].includes(parentInterface)) && (
                      <option value={parentInterface}>
                        {parentInterface} ({t("currentLabel")})
                      </option>
                    )}
                  <option value="__custom__">{t("customInterfaceOption")}</option>
                </select>

                {isCustomInterface && (
                  <div className="mt-2">
                    <input
                      type="text"
                      required
                      value={parentInterface}
                      onChange={(e) => {
                        setParentInterface(e.target.value);
                        clearFieldError("parent_interface");
                      }}
                      placeholder={t("customInterfacePlaceholder")}
                      className={`w-full px-3.5 py-2 rounded-xl bg-gray-50 dark:bg-gray-800/60 border ${
                        parentInterfaceError
                          ? "border-red-500 dark:border-red-500/70"
                          : "border-gray-200 dark:border-gray-700"
                      } text-sm text-gray-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-teal-500/50 font-mono`}
                      autoFocus
                    />
                  </div>
                )}
                {parentInterfaceError ? (
                  <p className="text-[11px] text-red-500 dark:text-red-400 mt-1">
                    {parentInterfaceError}
                  </p>
                ) : (
                  <span className="text-[11px] text-gray-400 mt-1 block">
                    {t("hostParentInterfaceHint")}
                  </span>
                )}
              </div>
            ) : null
          }
        >
          <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div>
              <label className="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1.5">
                {t("poolName")}
              </label>
              <input
                type="text"
                required
                value={name}
                onChange={(e) => {
                  setName(e.target.value);
                  clearFieldError("name");
                }}
                placeholder={t("poolNamePlaceholder")}
                className={`w-full px-3.5 py-2 rounded-xl bg-gray-50 dark:bg-gray-800/60 border ${
                  nameError ? "border-red-500 dark:border-red-500/70" : "border-gray-200 dark:border-gray-700"
                } text-sm text-gray-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-teal-500/50`}
              />
              {nameError && (
                <p className="text-[11px] text-red-500 dark:text-red-400 mt-1">{nameError}</p>
              )}
            </div>

            <div>
              <label className="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1.5 flex items-center space-x-1.5">
                <Server className="w-3.5 h-3.5 text-teal-500" />
                <span>{t("targetNodeRequired")}</span>
              </label>
              {lockedHost ? (
                <div className="w-full px-3.5 py-2 rounded-xl bg-gray-100 dark:bg-gray-800/80 border border-gray-200 dark:border-gray-700 text-sm font-medium text-gray-800 dark:text-gray-200">
                  {lockedHost.name} {lockedHost.region ? `(${lockedHost.region})` : ""}
                </div>
              ) : (
                <select
                  required
                  value={selectedHostId ?? ""}
                  onChange={(e) => {
                    setSelectedHostId(Number(e.target.value));
                    clearFieldError("host_id");
                  }}
                  className={`w-full px-3.5 py-2 rounded-xl bg-gray-50 dark:bg-gray-800/60 border ${
                    hostError ? "border-red-500 dark:border-red-500/70" : "border-gray-200 dark:border-gray-700"
                  } text-sm text-gray-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-teal-500/50`}
                >
                  <option value="" disabled>
                    {t("selectComputeNodeOption")}
                  </option>
                  {hosts.map((h) => (
                    <option key={h.id} value={h.id}>
                      {h.name} {h.region ? `(${h.region})` : ""}
                    </option>
                  ))}
                </select>
              )}
              {hostError && (
                <p className="text-[11px] text-red-500 dark:text-red-400 mt-1">{hostError}</p>
              )}
            </div>
          </div>

          <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div>
              <label className="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1.5">
                {t("ipVersionLabel")}
              </label>
              <select
                value={ipVersion}
                onChange={(e) => handleIpVersionChange(Number(e.target.value) === 6 ? 6 : 4)}
                className={`w-full px-3.5 py-2 rounded-xl bg-gray-50 dark:bg-gray-800/60 border ${
                  ipVersionError ? "border-red-500 dark:border-red-500/70" : "border-gray-200 dark:border-gray-700"
                } text-sm text-gray-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-teal-500/50`}
              >
                <option value={4}>{t("ipVersionIpv4")}</option>
                <option value={6}>{t("ipVersionIpv6")}</option>
              </select>
              {ipVersionError && (
                <p className="text-[11px] text-red-500 dark:text-red-400 mt-1">{ipVersionError}</p>
              )}
            </div>

            <div>
              <label className="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1.5">
                {t("networkMode")}
              </label>
              <select
                value={networkMode}
                onChange={(e) => handleModeChange(e.target.value as PoolNetworkMode)}
                className={`w-full px-3.5 py-2 rounded-xl bg-gray-50 dark:bg-gray-800/60 border ${
                  networkModeError ? "border-red-500 dark:border-red-500/70" : "border-gray-200 dark:border-gray-700"
                } text-sm text-gray-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-teal-500/50`}
              >
                <option value="routed">{t("modeRoutedOption")}</option>
                <option value="bridged">{t("modeBridgedOption")}</option>
                <option value="macvlan">{t("modeMacvlanOption")}</option>
                <option value="manual">{t("modeManual")}</option>
              </select>
              {networkModeError && (
                <p className="text-[11px] text-red-500 dark:text-red-400 mt-1">{networkModeError}</p>
              )}
              <span className="text-[11px] text-gray-400 mt-1 block">
                {networkMode === "manual"
                  ? t("manualWarning")
                  : networkMode === "bridged"
                    ? t("modeBridgedDesc")
                    : networkMode === "macvlan"
                      ? t("modeMacvlanDesc")
                      : ipVersion === 6
                        ? t("modeRoutedIpv6Desc")
                        : t("modeRoutedDesc")}
              </span>
            </div>
          </div>

          <div>
            <label className="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1.5">
              {t("cidrSubnetBlock")}
            </label>
            <input
              type="text"
              required
              value={cidr}
              onChange={(e) => handleCidrChange(e.target.value)}
              placeholder={ipVersion === 6 ? "2001:db8:100::/64" : "203.0.113.0/24"}
              className={`w-full px-3.5 py-2 rounded-xl bg-gray-50 dark:bg-gray-800/60 border ${
                cidrError ? "border-red-500 dark:border-red-500/70" : "border-gray-200 dark:border-gray-700"
              } text-sm text-gray-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-teal-500/50 font-mono`}
            />
            {cidrError ? (
              <p className="text-[11px] text-red-500 dark:text-red-400 mt-1">{cidrError}</p>
            ) : (
              <span className="text-[11px] text-gray-400 mt-1 block">
                {ipVersion === 6 ? t("validIpv6PrefixHint") : t("validIpv4PrefixHint")}
              </span>
            )}
          </div>
        </IpPoolFormFields>

        {!hideFooter && (
          <div className="flex items-center justify-end space-x-3 pt-4 border-t border-gray-100 dark:border-gray-800">
            {onCancel && (
              <button
                type="button"
                onClick={onCancel}
                disabled={loading}
                className="px-4 py-2.5 rounded-xl text-xs font-medium text-gray-600 dark:text-gray-400 hover:bg-gray-100 dark:hover:bg-gray-800 transition"
              >
                {cancelLabel ?? t("cancel")}
              </button>
            )}
            <button
              type="submit"
              disabled={loading}
              className="flex items-center space-x-2 px-5 py-2.5 rounded-xl bg-teal-600 hover:bg-teal-500 text-white text-xs font-semibold shadow-md shadow-teal-500/20 transition disabled:opacity-50"
            >
              {loading ? (
                <Loader2 className="w-4 h-4 animate-spin" />
              ) : (
                <CheckCircle2 className="w-4 h-4" />
              )}
              <span>{submitLabel ?? t("createPoolAction")}</span>
            </button>
          </div>
        )}
      </form>
    </>
  );
}
