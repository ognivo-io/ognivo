"use client";

import React, { useState, useEffect, useCallback, useRef } from "react";
import { X, Server, AlertCircle, Loader2 } from "lucide-react";
import {
  ApiError,
  HostNode,
  HostStoragePool,
  ImageItem,
  QuotaResponse,
  SshKeyItem,
  VmPasswordMode,
  VpsPlanCatalogItem,
  api,
  vpsPlansApi,
} from "@/lib/api";
import { extractPaginationMeta } from "@/lib/api/client";
import { useAuth } from "@/lib/auth/AuthContext";
import { useI18n } from "@/lib/i18n/I18nContext";
import { filterEligibleRootPoolsForCustomDeploy } from "@/lib/storage/poolHelpers";
import { useModalEscape } from "@/lib/hooks/useModalEscape";
import { useSshKeys } from "../ssh-keys/useSshKeys";
import type { PasswordRevealData } from "./PasswordRevealModal";
import { BasicsSection } from "./create/BasicsSection";
import { ImageSection } from "./create/ImageSection";
import { SizeSection } from "./create/SizeSection";
import { AccessSection } from "./create/AccessSection";
import { NetworkSection } from "./create/NetworkSection";
import { AdvancedSection } from "./create/AdvancedSection";
import { CreateVmSummary } from "./create/CreateVmSummary";
import {
  type AccessMethod,
  type PasswordSubMode,
  buildAccessSummary,
  buildCreateVmPayload,
  buildFooterSummary,
  canUseCustomResources,
  computeHostManualOnlyMap,
  hostFitsMinimum,
  hostSelectionSupportsIpv6,
  isAccessConfigValid,
  isCloudInitNotAllowedError,
  isHostSelectionManualOnly,
  isNetworkLimitNotSupportedError,
  planHasNetworkLimits,
  resolveDefaultAccessSelection,
  shouldHidePlanSelection,
  shouldShowAdvancedSection,
  shouldShowNetworkSection,
} from "./create/createVmHelpers";

export {
  hostSelectionSupportsIpv6,
  planHasNetworkLimits,
  computeHostManualOnlyMap,
  isHostSelectionManualOnly,
  isNetworkLimitNotSupportedError,
  buildCreateVmPayload,
};

interface CreateVmModalProps {
  isOpen: boolean;
  onClose: () => void;
  quotaData: QuotaResponse | null;
  hosts?: HostNode[];
  systemSettings?: {
    allow_virtual_machines?: boolean;
    allow_containers?: boolean;
    allow_tenant_cloud_init?: boolean;
    allow_tenant_custom_resources?: boolean;
  } | null;
  existingVms?: { name: string; host_id?: number | null; status?: string }[];
  existingVmNames?: string[];
  onSuccess: () => void;
  onPasswordRevealed?: (data: PasswordRevealData) => void;
  initialPlan?: VpsPlanCatalogItem | null;
}

function generateIdempotencyKey(): string {
  if (
    typeof globalThis.crypto !== "undefined" &&
    typeof globalThis.crypto.randomUUID === "function"
  ) {
    return globalThis.crypto.randomUUID();
  }
  return `${Date.now()}-${Math.random().toString(36).slice(2, 11)}`;
}

function scrollAndFocusSection(el: HTMLElement | null): void {
  if (!el) return;
  const run = () => {
    if (typeof el.scrollIntoView === "function") {
      el.scrollIntoView({ behavior: "smooth", block: "nearest" });
    }
    const focusTarget =
      el.querySelector<HTMLElement>(
        '[aria-invalid="true"], input, textarea, select, button'
      ) ?? el;
    if (typeof focusTarget.focus === "function") {
      focusTarget.focus({ preventScroll: true });
    }
  };

  if (typeof globalThis.requestAnimationFrame === "function") {
    globalThis.requestAnimationFrame(run);
  } else {
    run();
  }
}

export function CreateVmModal({
  isOpen,
  onClose,
  quotaData,
  hosts: initialHosts,
  systemSettings,
  existingVms,
  existingVmNames,
  onSuccess,
  onPasswordRevealed,
  initialPlan = null,
}: CreateVmModalProps) {
  const { t } = useI18n();
  const {
    user,
    isAdmin,
    allowTenantCloudInit: authAllowTenantCloudInit,
    allowTenantCustomResources: authAllowTenantCustomResources,
  } = useAuth();

  const allowVm = systemSettings?.allow_virtual_machines ?? true;
  const allowContainers = systemSettings?.allow_containers ?? true;
  const allowTenantCloudInit =
    systemSettings?.allow_tenant_cloud_init ?? authAllowTenantCloudInit ?? false;
  const allowTenantCustomResources =
    systemSettings?.allow_tenant_custom_resources ?? authAllowTenantCustomResources ?? false;
  const canCustom = canUseCustomResources(isAdmin, allowTenantCustomResources);
  const bothEnabled = allowVm && allowContainers;
  const canShowAdvanced = shouldShowAdvancedSection(isAdmin, allowTenantCloudInit);

  const [name, setName] = useState("");
  const [useCustomResources, setUseCustomResources] = useState(false);
  const [instanceType, setInstanceType] = useState<"virtual-machine" | "container">(
    "virtual-machine"
  );
  const [plans, setPlans] = useState<VpsPlanCatalogItem[]>([]);
  const [plansLoading, setPlansLoading] = useState(false);
  const [plansHasLoaded, setPlansHasLoaded] = useState(false);
  const [plansError, setPlansError] = useState<string | null>(null);
  const [selectedPlanId, setSelectedPlanId] = useState<number | null>(null);

  const [availableImages, setAvailableImages] = useState<ImageItem[]>([]);
  const [imagesLoading, setImagesLoading] = useState(false);
  const [osImage, setOsImage] = useState("ubuntu/24.04");
  const [cpuCores, setCpuCores] = useState(1);
  const [ramGb, setRamGb] = useState(2);
  const [diskGb, setDiskGb] = useState(20);
  const [hosts, setHosts] = useState<HostNode[]>(initialHosts ?? []);
  const [selectedHostId, setSelectedHostId] = useState<number | null>(null);
  const [selectedStoragePoolId, setSelectedStoragePoolId] = useState<number | null>(null);
  const [hostStoragePools, setHostStoragePools] = useState<HostStoragePool[]>([]);
  const [assignIpv6, setAssignIpv6] = useState(false);
  const [hostHasFreeMap, setHostHasFreeMap] = useState<Record<number, boolean>>({});
  const [hostManualOnlyMap, setHostManualOnlyMap] = useState<Record<number, boolean>>({});
  const [manualOnlyOverrides, setManualOnlyOverrides] = useState<Record<number, boolean>>({});
  const [autoSelectManualOnlyError, setAutoSelectManualOnlyError] = useState(false);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState<string | null>(null);

  // Access & Credentials state
  const {
    sshKeys,
    loading: sshKeysLoading,
    hasLoaded: sshKeysHasLoaded,
    error: sshKeysLoadErrorObj,
    refetch: refetchSshKeys,
    setData: setSshKeysData,
    clearCache: clearSshKeysCache,
  } = useSshKeys({
    sessionUserId: user?.id ?? null,
    enabled: isOpen && typeof api.getSshKeys === "function",
  });
  const sshKeysLoadError = sshKeysLoadErrorObj
    ? sshKeysLoadErrorObj.message || t("accessSshKeysLoadError")
    : null;
  const [selectedSshKeyIds, setSelectedSshKeyIds] = useState<number[]>([]);
  const [accessMethod, setAccessMethod] = useState<AccessMethod>("password");
  const [passwordSubMode, setPasswordSubMode] =
    useState<PasswordSubMode>("generate");
  const [customPassword, setCustomPassword] = useState("");
  const [showCustomPassword, setShowCustomPassword] = useState(false);
  const [cloudInitUserData, setCloudInitUserData] = useState("");
  const [passwordFieldError, setPasswordFieldError] = useState<string | null>(null);
  const [cloudInitFieldError, setCloudInitFieldError] = useState<string | null>(null);
  const [sshKeyFieldError, setSshKeyFieldError] = useState<string | null>(null);
  const [accessConflictError, setAccessConflictError] = useState(false);
  const [openSessionId, setOpenSessionId] = useState(0);
  const appliedSessionRef = useRef(0);
  const userInteractedSessionRef = useRef(0);

  // Collapsible section states
  const [accessOpen, setAccessOpen] = useState(true);
  const [advancedOpen, setAdvancedOpen] = useState(false);

  const accessSectionRef = useRef<HTMLDivElement | null>(null);
  const networkSectionRef = useRef<HTMLDivElement | null>(null);
  const advancedSectionRef = useRef<HTMLDivElement | null>(null);

  const isNameDuplicate = Boolean(
    name.trim() &&
      (existingVms && selectedHostId !== null
        ? existingVms.some(
            (vm) =>
              (vm.status ? vm.status.toLowerCase() !== "deleted" : true) &&
              vm.name.toLowerCase() === name.trim().toLowerCase() &&
              (vm.host_id === selectedHostId ||
                (!vm.host_id && hosts.length > 0 && hosts[0].id === selectedHostId))
          )
        : existingVmNames?.some(
            (existingName) =>
              existingName.toLowerCase() === name.trim().toLowerCase()
          ))
  );

  useModalEscape(onClose, isOpen && !loading);

  useEffect(() => {
    if (isOpen) {
      queueMicrotask(() => {
        setName("");
        setError(null);
        setLoading(false);
        setUseCustomResources(false);
        setSelectedPlanId(initialPlan?.id ?? null);
        setPlansError(null);
        setManualOnlyOverrides({});
        setAutoSelectManualOnlyError(false);
        setAssignIpv6(false);
        setCpuCores(1);
        setRamGb(2);
        setDiskGb(20);
        setSelectedHostId(null);
        setSelectedSshKeyIds([]);
        setAccessMethod("password");
        setPasswordSubMode("generate");
        setCustomPassword("");
        setShowCustomPassword(false);
        setCloudInitUserData("");
        setPasswordFieldError(null);
        setCloudInitFieldError(null);
        setSshKeyFieldError(null);
        setAccessConflictError(false);
        setAccessOpen(true);
        setAdvancedOpen(false);
        setOpenSessionId((prev) => prev + 1);
        const preferredType = initialPlan?.current_version?.instance_type;
        if (preferredType === "container" && allowContainers) {
          setInstanceType("container");
        } else if (preferredType === "virtual-machine" && allowVm) {
          setInstanceType("virtual-machine");
        } else if (allowVm && !allowContainers) {
          setInstanceType("virtual-machine");
        } else if (!allowVm && allowContainers) {
          setInstanceType("container");
        } else {
          setInstanceType("virtual-machine");
        }
      });
    }
  }, [isOpen, allowVm, allowContainers, initialPlan]);

  useEffect(() => {
    if (!isOpen || openSessionId === 0 || !sshKeysHasLoaded || sshKeysLoading) {
      return;
    }
    if (appliedSessionRef.current === openSessionId) {
      return;
    }
    if (userInteractedSessionRef.current === openSessionId) {
      appliedSessionRef.current = openSessionId;
      return;
    }
    appliedSessionRef.current = openSessionId;
    const defaults = resolveDefaultAccessSelection(sshKeys);
    queueMicrotask(() => {
      if (userInteractedSessionRef.current === openSessionId) {
        return;
      }
      setAccessMethod(defaults.accessMethod);
      setSelectedSshKeyIds(defaults.selectedSshKeyIds);
    });
  }, [isOpen, openSessionId, sshKeysHasLoaded, sshKeysLoading, sshKeys]);

  const loadPlans = useCallback(
    async (signal?: AbortSignal) => {
      setPlansLoading(true);
      setPlansError(null);
      try {
        const catalog = await vpsPlansApi.listCatalog({ signal });
        if (signal?.aborted) return;
        setPlans(catalog);
      } catch (err: unknown) {
        if (
          signal?.aborted ||
          (err instanceof Error && err.name === "AbortError")
        ) {
          return;
        }
        setPlansError(err instanceof Error ? err.message : t("vpsPlansLoadError"));
      } finally {
        if (!signal?.aborted) {
          setPlansLoading(false);
          setPlansHasLoaded(true);
        }
      }
    },
    [t]
  );

  useEffect(() => {
    if (!isOpen) return;
    const controller = new AbortController();
    queueMicrotask(() => {
      if (!controller.signal.aborted) {
        void loadPlans(controller.signal);
      }
    });
    return () => {
      controller.abort();
    };
  }, [isOpen, loadPlans]);

  useEffect(() => {
    if (!isOpen) return;
    let cancelled = false;

    const loadHostsAndPools = async () => {
      try {
        const [hostsRes, firstPoolsRes] = await Promise.all([
          api.getHosts(),
          api.getIpPools({ page: 1, per_page: 100 }),
        ]);

        const allPools = [...firstPoolsRes.data];
        const { lastPage } = extractPaginationMeta(firstPoolsRes, 100);

        if (lastPage > 1) {
          const maxPage = Math.min(lastPage, 5);
          const extraPagePromises = [];
          for (let p = 2; p <= maxPage; p++) {
            extraPagePromises.push(api.getIpPools({ page: p, per_page: 100 }));
          }
          const extraPages = await Promise.all(extraPagePromises);
          for (const pageRes of extraPages) {
            allPools.push(...pageRes.data);
          }
        }

        if (cancelled) return;

        setHosts(hostsRes.data);
        const freeMap: Record<number, boolean> = {};
        for (const pool of allPools) {
          if (pool.host_id) {
            const hasFree =
              typeof pool.free === "boolean"
                ? pool.free
                : (pool.utilization?.free ?? pool.free_ips ?? 0) > 0;
            if (hasFree) {
              freeMap[pool.host_id] = true;
            }
          }
        }
        setHostHasFreeMap(freeMap);
        setHostManualOnlyMap(computeHostManualOnlyMap(allPools));
      } catch (err) {
        console.error(err);
      }
    };

    loadHostsAndPools();

    return () => {
      cancelled = true;
    };
  }, [isOpen]);

  const effectiveHostManualOnlyMap = {
    ...hostManualOnlyMap,
    ...manualOnlyOverrides,
  };

  const isSelectedHostManualOnly =
    isHostSelectionManualOnly(
      selectedHostId,
      hosts,
      hostHasFreeMap,
      effectiveHostManualOnlyMap
    ) || (selectedHostId === null && autoSelectManualOnlyError);

  const visiblePlans = plans.filter((plan) => {
    const version = plan.current_version;
    if (!version) return false;
    if (version.instance_type === "virtual-machine" && !allowVm) return false;
    if (version.instance_type === "container" && !allowContainers) return false;
    return true;
  });

  const hidePlanSelection = shouldHidePlanSelection(
    plansLoading || !plansHasLoaded,
    plansError,
    visiblePlans.length,
    canCustom
  );
  const isCustomMode = canCustom && (useCustomResources || hidePlanSelection);

  const eligiblePlans = visiblePlans.filter(
    (plan) => !(isSelectedHostManualOnly && planHasNetworkLimits(plan))
  );

  const effectiveSelectedPlan =
    eligiblePlans.find((plan) => plan.id === selectedPlanId) ??
    eligiblePlans[0] ??
    null;
  const effectiveSelectedPlanId = effectiveSelectedPlan?.id ?? null;

  const effectiveInstanceType: "virtual-machine" | "container" = isCustomMode
    ? instanceType
    : (effectiveSelectedPlan?.current_version?.instance_type ??
      (allowVm ? "virtual-machine" : "container"));

  useEffect(() => {
    if (isOpen) {
      let cancelled = false;
      queueMicrotask(() => {
        if (!cancelled) {
          setImagesLoading(true);
        }
      });
      api
        .getImages({
          host_id: selectedHostId,
          instance_type: effectiveInstanceType,
        })
        .then((res) => {
          if (cancelled) return;
          const compatibleImages = res.data.filter((img) => {
            if (img.os_type !== "linux") {
              return false;
            }
            if (Array.isArray(img.usable_types)) {
              return img.usable_types.includes(effectiveInstanceType);
            }
            return true;
          });
          setAvailableImages(compatibleImages);
          if (compatibleImages.length > 0) {
            setOsImage((prev) =>
              compatibleImages.some((img) => img.name === prev)
                ? prev
                : compatibleImages[0].name
            );
          } else {
            setOsImage("");
          }
        })
        .catch(console.error)
        .finally(() => {
          if (!cancelled) setImagesLoading(false);
        });

      return () => {
        cancelled = true;
      };
    }
  }, [isOpen, selectedHostId, effectiveInstanceType]);

  useEffect(() => {
    if (!isOpen || !isAdmin || !isCustomMode || selectedHostId === null) {
      setHostStoragePools([]);
      setSelectedStoragePoolId(null);
      return;
    }

    let cancelled = false;
    setSelectedStoragePoolId(null);

    api
      .adminGetHostStoragePools(selectedHostId)
      .then((res) => {
        if (!cancelled) {
          setHostStoragePools(res.data ?? []);
        }
      })
      .catch(() => {
        if (!cancelled) {
          setHostStoragePools([]);
        }
      });

    return () => {
      cancelled = true;
    };
  }, [isOpen, isAdmin, isCustomMode, selectedHostId]);

  const available = quotaData?.available;
  const canAssignIpv6 = shouldShowNetworkSection(selectedHostId, hosts);
  const effectiveAssignIpv6 = canAssignIpv6 && assignIpv6;
  const availableIps = available?.ips;
  const hasEnoughDualStackIpQuota =
    !effectiveAssignIpv6 ||
    availableIps === undefined ||
    availableIps === -1 ||
    availableIps >= 2;

  useEffect(() => {
    if (!canAssignIpv6 && assignIpv6) {
      queueMicrotask(() => setAssignIpv6(false));
    }
  }, [canAssignIpv6, assignIpv6]);

  let nodeMaxCpu: number | null = null;
  let nodeMaxRamGb: number | null = null;
  let nodeMaxDiskGb: number | null = null;

  if (selectedHostId !== null) {
    const selectedHost = hosts.find((h) => h.id === selectedHostId);
    if (selectedHost?.max_instance) {
      nodeMaxCpu = selectedHost.max_instance.cpu_cores;
      nodeMaxRamGb = Math.floor(selectedHost.max_instance.ram_mb / 1024);
      nodeMaxDiskGb = selectedHost.max_instance.disk_gb;
    }
  } else {
    const eligibleHosts = hosts.filter(
      (h) =>
        (hostHasFreeMap[h.id] ?? true) &&
        h.max_instance &&
        hostFitsMinimum(h)
    );
    if (eligibleHosts.length > 0) {
      nodeMaxCpu = Math.max(...eligibleHosts.map((h) => h.max_instance!.cpu_cores));
      nodeMaxRamGb = Math.max(
        ...eligibleHosts.map((h) => Math.floor(h.max_instance!.ram_mb / 1024))
      );
      nodeMaxDiskGb = Math.max(...eligibleHosts.map((h) => h.max_instance!.disk_gb));
    } else if (hosts.some((h) => (hostHasFreeMap[h.id] ?? true) && h.max_instance)) {
      nodeMaxCpu = 0;
      nodeMaxRamGb = 0;
      nodeMaxDiskGb = 0;
    }
  }

  const quotaMaxCpu =
    available?.cpu_cores !== undefined && available.cpu_cores > 0
      ? available.cpu_cores
      : 64;
  const quotaMaxRamGb =
    available?.ram_mb !== undefined && available.ram_mb > 0
      ? Math.floor(available.ram_mb / 1024)
      : 128;
  const quotaMaxDiskGb =
    available?.disk_gb !== undefined && available.disk_gb > 0
      ? available.disk_gb
      : 2000;

  const effectiveMaxCpu = Math.max(
    0,
    Math.min(
      64,
      quotaMaxCpu,
      ...(nodeMaxCpu !== null ? [nodeMaxCpu] : [])
    )
  );
  const effectiveMaxRamGb = Math.max(
    0,
    Math.min(
      128,
      quotaMaxRamGb,
      ...(nodeMaxRamGb !== null ? [nodeMaxRamGb] : [])
    )
  );
  const effectiveMaxDiskGb = Math.max(
    0,
    Math.min(
      2000,
      quotaMaxDiskGb,
      ...(nodeMaxDiskGb !== null ? [nodeMaxDiskGb] : [])
    )
  );

  useEffect(() => {
    if (!isOpen) return;
    queueMicrotask(() => {
      setCpuCores((prev) =>
        effectiveMaxCpu >= 1 ? Math.max(1, Math.min(prev, effectiveMaxCpu)) : 0
      );
      setRamGb((prev) =>
        effectiveMaxRamGb >= 1 ? Math.max(1, Math.min(prev, effectiveMaxRamGb)) : 0
      );
      setDiskGb((prev) =>
        effectiveMaxDiskGb >= 5 ? Math.max(5, Math.min(prev, effectiveMaxDiskGb)) : 0
      );
    });
  }, [isOpen, effectiveMaxCpu, effectiveMaxRamGb, effectiveMaxDiskGb]);

  if (!isOpen) return null;

  const selectedImageObj =
    availableImages.find((img) => img.name === osImage) ?? null;
  const selectedProfile =
    selectedImageObj?.profiles?.find(
      (p) => p.instance_type === effectiveInstanceType
    ) ?? null;
  const isSshServerAbsent = selectedProfile?.ssh_server === "absent";
  const effectiveDefaultUser = selectedProfile?.default_user ?? null;
  const effectiveAccessMethod: AccessMethod = isSshServerAbsent
    ? "password"
    : accessMethod;
  const effectivePasswordMode: VmPasswordMode =
    effectiveAccessMethod === "ssh" ? "none" : passwordSubMode;
  const activeSshKeyIds =
    effectiveAccessMethod === "ssh" && !isSshServerAbsent
      ? selectedSshKeyIds
      : [];
  const isCustomPasswordInvalid =
    effectivePasswordMode === "custom" &&
    (customPassword.length < 12 || customPassword.length > 128);
  const isAccessValid = isAccessConfigValid({
    passwordMode: effectivePasswordMode,
    customPassword,
    isSshServerAbsent,
    selectedSshKeyCount: activeSshKeyIds.length,
  });
  const showRootPasswordWarning =
    effectiveDefaultUser === "root" && effectivePasswordMode !== "none";

  const hasAccessError = Boolean(
    passwordFieldError || sshKeyFieldError || accessConflictError
  );
  const isAccessExpanded = accessOpen || hasAccessError;
  const isAdvancedExpanded = advancedOpen || Boolean(cloudInitFieldError);

  const accessSummary = buildAccessSummary({
    passwordMode: effectivePasswordMode,
    sshKeyCount: activeSshKeyIds.length,
    defaultUser: effectiveDefaultUser,
    labels: {
      passwordGenerate: t("accessSummaryPasswordGenerate"),
      passwordCustom: t("accessSummaryPasswordCustom"),
      passwordDisabled: t("accessSummaryPasswordDisabled"),
      formatSshKeyCount: (count) => t("accessSummarySshKeyCount", { count }),
      formatDefaultUser: (userName) =>
        t("accessSummaryDefaultUser", { user: userName }),
    },
  });

  const selectedVcpu = isCustomMode
    ? cpuCores
    : (effectiveSelectedPlan?.current_version?.cpu_cores ?? null);
  const selectedRamMb = isCustomMode
    ? ramGb * 1024
    : (effectiveSelectedPlan?.current_version?.ram_mb ?? null);

  const footerSummary = buildFooterSummary({
    osImage,
    vcpu: selectedVcpu,
    ramMb: selectedRamMb,
    passwordMode: effectivePasswordMode,
    labels: {
      formatVcpu: (count) => t("summaryVcpu", { count }),
      passwordGenerate: t("summaryPasswordGenerated"),
      passwordCustom: t("summaryPasswordCustom"),
      passwordNone: t("summaryPasswordSshOnly"),
    },
  });

  const markAccessUserInteracted = () => {
    if (openSessionId > 0) {
      userInteractedSessionRef.current = openSessionId;
    }
  };

  const toggleSshKeySelection = (keyId: number) => {
    markAccessUserInteracted();
    setSshKeyFieldError(null);
    setAccessConflictError(false);
    setSelectedSshKeyIds((prev) =>
      prev.includes(keyId) ? prev.filter((id) => id !== keyId) : [...prev, keyId]
    );
  };

  const handleSshKeyCreated = (createdKey: SshKeyItem) => {
    markAccessUserInteracted();
    setSshKeyFieldError(null);
    setAccessConflictError(false);
    setSelectedSshKeyIds((prev) =>
      prev.includes(createdKey.id) ? prev : [...prev, createdKey.id]
    );
    setSshKeysData((prev) => ({
      data: [
        createdKey,
        ...(prev?.data ?? []).filter((k) => k.id !== createdKey.id),
      ],
    }));
    clearSshKeysCache();
    void refetchSshKeys({ force: true });
  };

  const handleSelectHost = (nextId: number | null) => {
    setSelectedHostId(nextId);
    setAutoSelectManualOnlyError(false);
    if (!hostSelectionSupportsIpv6(nextId, hosts)) {
      setAssignIpv6(false);
    }
  };

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    setError(null);
    setPasswordFieldError(null);
    setCloudInitFieldError(null);
    setSshKeyFieldError(null);
    setAccessConflictError(false);

    if (isNameDuplicate) {
      setError(
        t("duplicateVmName") ||
          "You already have an instance with this name on this compute node."
      );
      return;
    }

    if (
      selectedHostId !== null &&
      hostHasFreeMap[selectedHostId] === false &&
      Object.keys(hostHasFreeMap).length > 0
    ) {
      setError(
        "Selected compute node has no available IP addresses in its routed pool. Please select another node."
      );
      return;
    }

    if (!isCustomMode && effectiveSelectedPlanId === null) {
      setError(t("vpsPlanNoCompatiblePlan"));
      return;
    }

    if (!hasEnoughDualStackIpQuota) {
      setError(
        t("assignIpv6QuotaInsufficient", {
          available: Math.max(0, availableIps ?? 0),
        })
      );
      if (canAssignIpv6) {
        scrollAndFocusSection(networkSectionRef.current);
      }
      return;
    }

    if (isCustomPasswordInvalid) {
      setPasswordFieldError(t("accessCustomPasswordLengthError"));
      setAccessOpen(true);
      scrollAndFocusSection(accessSectionRef.current);
      return;
    }

    if (
      effectivePasswordMode === "none" &&
      (isSshServerAbsent || activeSshKeyIds.length === 0)
    ) {
      setSshKeyFieldError(t("accessSshKeysSelectRequiredHint"));
      setAccessOpen(true);
      scrollAndFocusSection(accessSectionRef.current);
      return;
    }

    setLoading(true);

    try {
      const payload = buildCreateVmPayload({
        isAdmin,
        allowTenantCloudInit,
        allowTenantCustomResources,
        useCustomResources: isCustomMode,
        name,
        osImage,
        selectedPlanId: effectiveSelectedPlanId,
        selectedHostId,
        selectedStoragePoolId,
        instanceType,
        cpuCores,
        ramGb,
        diskGb,
        assignIpv6: effectiveAssignIpv6,
        sshKeyIds: activeSshKeyIds,
        passwordMode: effectivePasswordMode,
        password: effectivePasswordMode === "custom" ? customPassword : undefined,
        cloudInitUserData,
      });

      const res = await api.createVm(payload, {
        idempotencyKey: generateIdempotencyKey(),
      });

      setCustomPassword("");
      setShowCustomPassword(false);

      if (res.generated_password || res.password_already_revealed) {
        onPasswordRevealed?.({
          instanceName: res.virtual_machine?.name || name,
          defaultUser:
            res.virtual_machine?.default_user ?? effectiveDefaultUser ?? null,
          generatedPassword: res.generated_password ?? null,
          passwordAlreadyRevealed: Boolean(res.password_already_revealed),
          accessStatus: res.virtual_machine?.access_status ?? null,
          warnings: res.virtual_machine?.access_warnings ?? [],
        });
      }

      onSuccess();
      onClose();
    } catch (err: unknown) {
      if (isNetworkLimitNotSupportedError(err)) {
        if (selectedHostId !== null) {
          setManualOnlyOverrides((prev) => ({ ...prev, [selectedHostId]: true }));
        } else {
          setAutoSelectManualOnlyError(true);
        }
        setError(t("vpsPlanManualPoolSubmitError"));
      } else if (err instanceof ApiError && err.status === 422) {
        const errCode = (err as { code?: unknown }).code;
        const errors = err.errors ?? {};
        const pwErr = errors.password?.[0] ?? errors.password_mode?.[0] ?? null;
        const ciErr =
          errors.cloud_init?.[0] ?? errors["cloud_init.user-data"]?.[0] ?? null;
        const keyErr = errors.ssh_key_ids?.[0] ?? null;
        const ipFamiliesErr = errors.ip_families?.[0] ?? null;

        let scrollTarget: HTMLElement | null = null;

        if (pwErr) {
          setPasswordFieldError(pwErr);
          setAccessOpen(true);
          scrollTarget = accessSectionRef.current;
        }
        if (keyErr) {
          setSshKeyFieldError(keyErr);
          setAccessOpen(true);
          scrollTarget = scrollTarget ?? accessSectionRef.current;
        }

        if (isCloudInitNotAllowedError(err)) {
          const notAllowedMsg = t("accessCloudInitNotAllowedError") || err.message;
          setError(notAllowedMsg);
          if (canShowAdvanced) {
            setCloudInitFieldError(ciErr ?? notAllowedMsg);
            setAdvancedOpen(true);
            scrollTarget = scrollTarget ?? advancedSectionRef.current;
          }
        } else {
          if (ciErr && canShowAdvanced) {
            setCloudInitFieldError(ciErr);
            setAdvancedOpen(true);
            scrollTarget = scrollTarget ?? advancedSectionRef.current;
          }

          if (errCode === "ACCESS_CONFLICT") {
            setAccessConflictError(true);
            setAccessOpen(true);
            if (canShowAdvanced && cloudInitUserData.trim() !== "") {
              setAdvancedOpen(true);
            }
            scrollTarget = scrollTarget ?? accessSectionRef.current;
            setError(err.message || t("accessConflictBanner"));
          } else {
            setError(err.message);
          }
        }

        if (ipFamiliesErr && canAssignIpv6) {
          scrollTarget = scrollTarget ?? networkSectionRef.current;
        }

        if (scrollTarget) {
          scrollAndFocusSection(scrollTarget);
        }
      } else if (err instanceof Error) {
        setError(err.message);
      } else {
        setError("Failed to provision instance.");
      }
    } finally {
      setLoading(false);
    }
  };

  const canSubmit =
    !loading &&
    Boolean(name) &&
    !isNameDuplicate &&
    Boolean(osImage) &&
    hasEnoughDualStackIpQuota &&
    isAccessValid &&
    (isCustomMode || (!plansLoading && effectiveSelectedPlanId !== null));

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/60 dark:bg-black/80 backdrop-blur-sm animate-in fade-in duration-200">
      <div className="bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-800 rounded-3xl w-full max-w-5xl max-h-[90vh] flex flex-col overflow-hidden shadow-2xl relative transition-colors">
        {/* Header */}
        <div className="flex items-center justify-between px-6 py-3.5 border-b border-gray-200 dark:border-gray-800 flex-shrink-0">
          <div className="flex items-center space-x-2.5">
            <div className="p-2 bg-blue-500/10 border border-blue-500/20 text-blue-600 dark:text-blue-400 rounded-xl">
              <Server className="w-5 h-5" />
            </div>
            <div>
              <h2 className="text-base font-semibold text-gray-900 dark:text-white">
                {t("deployTitle")}
              </h2>
              <p className="text-xs text-gray-500 dark:text-gray-400">
                {t("deploySubtitle")}
              </p>
            </div>
          </div>
          <button
            type="button"
            onClick={onClose}
            className="p-1.5 rounded-lg text-gray-400 hover:text-gray-700 dark:hover:text-white hover:bg-gray-100 dark:hover:bg-gray-800 transition"
          >
            <X className="w-5 h-5" />
          </button>
        </div>

        {/* Form */}
        <form onSubmit={handleSubmit} className="flex flex-col flex-1 min-h-0">
          <div className="p-5 space-y-4 overflow-y-auto flex-1">
            {error && (
              <div className="p-3 bg-red-500/10 border border-red-500/30 rounded-xl text-red-600 dark:text-red-400 text-xs flex items-center space-x-2">
                <AlertCircle className="w-4 h-4 flex-shrink-0" />
                <span>{error}</span>
              </div>
            )}

            {/* 1. Basics (full-width 2-column row) */}
            <BasicsSection
              name={name}
              onNameChange={setName}
              isNameDuplicate={isNameDuplicate}
              hosts={hosts}
              selectedHostId={selectedHostId}
              hostHasFreeMap={hostHasFreeMap}
              onSelectHost={handleSelectHost}
            />

            {/* 2-column main layout: Size & Image (left) | Access, Network & Advanced (right) */}
            <div className="grid grid-cols-1 lg:grid-cols-12 gap-5 items-start">
              <div className="lg:col-span-7 space-y-4">
                {/* 2. Size (always open) */}
                <SizeSection
                  isAdmin={isAdmin}
                  canCustomResources={canCustom}
                  hidePlanSelection={hidePlanSelection}
                  useCustomResources={isCustomMode}
                  onSetUseCustomResources={setUseCustomResources}
                  isCustomMode={isCustomMode}
                  isSelectedHostManualOnly={isSelectedHostManualOnly}
                  plansLoading={plansLoading}
                  plansError={plansError}
                  onRetryPlans={() => void loadPlans()}
                  visiblePlans={visiblePlans}
                  eligiblePlans={eligiblePlans}
                  effectiveSelectedPlanId={effectiveSelectedPlanId}
                  onSelectPlan={setSelectedPlanId}
                  bothEnabled={bothEnabled}
                  instanceType={instanceType}
                  onSelectInstanceType={setInstanceType}
                  cpuCores={cpuCores}
                  onCpuCoresChange={setCpuCores}
                  ramGb={ramGb}
                  onRamGbChange={setRamGb}
                  diskGb={diskGb}
                  onDiskGbChange={setDiskGb}
                  effectiveMaxCpu={effectiveMaxCpu}
                  effectiveMaxRamGb={effectiveMaxRamGb}
                  effectiveMaxDiskGb={effectiveMaxDiskGb}
                  nodeMaxCpu={nodeMaxCpu}
                  nodeMaxRamGb={nodeMaxRamGb}
                  nodeMaxDiskGb={nodeMaxDiskGb}
                  available={available}
                  customStoragePools={
                    isAdmin && isCustomMode && selectedHostId !== null
                      ? filterEligibleRootPoolsForCustomDeploy(hostStoragePools, effectiveInstanceType)
                      : []
                  }
                  selectedStoragePoolId={selectedStoragePoolId}
                  onSelectStoragePoolId={setSelectedStoragePoolId}
                />

                {/* 3. Image (always open) */}
                <ImageSection
                  availableImages={availableImages}
                  imagesLoading={imagesLoading}
                  osImage={osImage}
                  effectiveInstanceType={effectiveInstanceType}
                  onSelectOsImage={setOsImage}
                />
              </div>

              <div className="lg:col-span-5 space-y-3">
                {/* 4. Access & Credentials (open by default on desktop layout) */}
                <AccessSection
                  isOpen={isAccessExpanded}
                  onToggle={() => setAccessOpen((prev) => !prev)}
                  summary={accessSummary}
                  hasError={hasAccessError}
                  sectionRef={accessSectionRef}
                  effectiveInstanceType={effectiveInstanceType}
                  effectiveDefaultUser={effectiveDefaultUser}
                  isSshServerAbsent={isSshServerAbsent}
                  effectiveAccessMethod={effectiveAccessMethod}
                  onSelectAccessMethod={(method) => {
                    if (method === "ssh" && isSshServerAbsent) return;
                    markAccessUserInteracted();
                    setAccessMethod(method);
                    setPasswordFieldError(null);
                    setSshKeyFieldError(null);
                    setAccessConflictError(false);
                  }}
                  passwordSubMode={passwordSubMode}
                  onToggleCustomPasswordMode={(useCustom) => {
                    markAccessUserInteracted();
                    setPasswordSubMode(useCustom ? "custom" : "generate");
                    setPasswordFieldError(null);
                    setAccessConflictError(false);
                  }}
                  customPassword={customPassword}
                  onCustomPasswordChange={(val) => {
                    markAccessUserInteracted();
                    setCustomPassword(val);
                    setPasswordFieldError(null);
                    setAccessConflictError(false);
                  }}
                  showCustomPassword={showCustomPassword}
                  onToggleShowCustomPassword={() =>
                    setShowCustomPassword((prev) => !prev)
                  }
                  passwordFieldError={passwordFieldError}
                  showRootPasswordWarning={showRootPasswordWarning}
                  sshKeys={sshKeys}
                  sshKeysLoading={sshKeysLoading}
                  sshKeysLoadError={sshKeysLoadError}
                  activeSshKeyIds={activeSshKeyIds}
                  onToggleSshKey={toggleSshKeySelection}
                  onSshKeyCreated={handleSshKeyCreated}
                  sshKeyFieldError={sshKeyFieldError}
                />

                {/* 5. Network (IPv4 / IPv6 dual-stack, compact 1-click, conditional) */}
                <NetworkSection
                  canAssignIpv6={canAssignIpv6}
                  effectiveAssignIpv6={effectiveAssignIpv6}
                  onAssignIpv6Change={setAssignIpv6}
                  hasEnoughDualStackIpQuota={hasEnoughDualStackIpQuota}
                  availableIps={availableIps}
                  sectionRef={networkSectionRef}
                />

                {/* 6. Advanced (custom cloud-init, collapsible, conditional) */}
                <AdvancedSection
                  visible={canShowAdvanced}
                  cloudInitUserData={cloudInitUserData}
                  onCloudInitChange={(val) => {
                    setCloudInitUserData(val);
                    setCloudInitFieldError(null);
                    setAccessConflictError(false);
                  }}
                  cloudInitFieldError={cloudInitFieldError}
                  isOpen={isAdvancedExpanded}
                  onToggle={() => setAdvancedOpen((prev) => !prev)}
                  sectionRef={advancedSectionRef}
                />
              </div>
            </div>
          </div>

          {/* Footer Action Buttons & Live Summary */}
          <div className="px-6 py-3.5 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 border-t border-gray-200 dark:border-gray-800 flex-shrink-0">
            <CreateVmSummary summary={footerSummary} />

            <div className="flex items-center justify-end space-x-3 flex-shrink-0">
              <button
                type="button"
                onClick={onClose}
                disabled={loading}
                className="px-4 py-2 rounded-xl text-xs font-medium text-gray-600 dark:text-gray-300 hover:bg-gray-100 dark:hover:bg-gray-800 transition"
              >
                {t("cancel")}
              </button>

              <button
                type="submit"
                disabled={!canSubmit}
                className="px-5 py-2 rounded-xl text-xs font-semibold text-white bg-blue-600 hover:bg-blue-500 disabled:opacity-50 transition flex items-center space-x-1.5 shadow-lg shadow-blue-600/20"
              >
                {loading ? (
                  <>
                    <Loader2 className="w-3.5 h-3.5 animate-spin" />
                    <span>{t("provisioningInProgress")}</span>
                  </>
                ) : (
                  <span>{t("launchInstance")}</span>
                )}
              </button>
            </div>
          </div>
        </form>
      </div>
    </div>
  );
}
