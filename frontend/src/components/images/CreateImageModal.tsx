"use client";

import React, { useState, useEffect } from "react";
import {
  X,
  Layers,
  Globe,
  Loader2,
  Sparkles,
  ChevronDown,
  ChevronRight,
  Box,
  Cpu,
  AlertCircle,
} from "lucide-react";
import {
  api,
  ApiError,
  HostNode,
  ImageInstanceType,
  ImageItem,
  ImageTypeProfileItem,
  RemoteDiscoveredTypeInfo,
  RemoteImageValidationResult,
  SshServerMode,
} from "@/lib/api";
import { useI18n } from "@/lib/i18n/I18nContext";
import { useModalEscape } from "@/lib/hooks/useModalEscape";

interface CreateImageModalProps {
  image?: ImageItem | null;
  hosts: HostNode[];
  onClose: () => void;
  onSuccess: () => void;
}

interface ProfileDraftState {
  enabled: boolean;
  has_cloud_init: boolean;
  cloud_init_alias_override: string;
  has_agent: boolean;
  agent_requires_cdrom: boolean;
  ssh_server: SshServerMode;
  default_user: string;
  capabilities_source: "declared" | "discovered";
  discovered_metadata: Record<string, unknown> | null;
  dirty: boolean;
}

function buildInitialProfileDraft(
  type: ImageInstanceType,
  existing?: ImageTypeProfileItem
): ProfileDraftState {
  if (!existing) {
    return {
      enabled: false,
      has_cloud_init: false,
      cloud_init_alias_override: "",
      has_agent: false,
      agent_requires_cdrom: false,
      ssh_server: "present",
      default_user: "",
      capabilities_source: "declared",
      discovered_metadata: null,
      dirty: false,
    };
  }

  return {
    enabled: true,
    has_cloud_init: existing.has_cloud_init,
    cloud_init_alias_override: existing.cloud_init_alias_override ?? "",
    has_agent: type === "virtual-machine" ? existing.has_agent : false,
    agent_requires_cdrom: type === "virtual-machine" ? existing.agent_requires_cdrom : false,
    ssh_server: existing.ssh_server,
    default_user: existing.default_user ?? "",
    capabilities_source:
      existing.capabilities_source === "discovered" ? "discovered" : "declared",
    discovered_metadata: null,
    dirty: false,
  };
}

function buildDiscoveredProfileDraft(
  type: ImageInstanceType,
  info: RemoteDiscoveredTypeInfo
): ProfileDraftState {
  if (!info.available) {
    return {
      enabled: false,
      has_cloud_init: false,
      cloud_init_alias_override: "",
      has_agent: false,
      agent_requires_cdrom: false,
      ssh_server: "absent",
      default_user: "",
      capabilities_source: "declared",
      discovered_metadata: null,
      dirty: true,
    };
  }

  return {
    enabled: true,
    has_cloud_init: info.suggested_has_cloud_init,
    cloud_init_alias_override: info.suggested_cloud_init_alias_override ?? "",
    has_agent: type === "virtual-machine" ? Boolean(info.suggested_has_agent) : false,
    agent_requires_cdrom:
      type === "virtual-machine" ? Boolean(info.agent_requires_cdrom) : false,
    ssh_server: info.suggested_ssh_server ?? "absent",
    default_user: info.suggested_default_user ?? "",
    capabilities_source: "discovered",
    discovered_metadata:
      info.discovered_metadata && Object.keys(info.discovered_metadata).length > 0
        ? info.discovered_metadata
        : null,
    dirty: true,
  };
}

function extractApiErrorMessage(err: unknown, fallback: string): string {
  if (err instanceof ApiError && err.errors) {
    for (const messages of Object.values(err.errors)) {
      if (Array.isArray(messages) && messages.length > 0 && typeof messages[0] === "string") {
        return messages[0];
      }
    }
  }
  if (err instanceof Error && err.message) {
    return err.message;
  }
  return fallback;
}

export function CreateImageModal({
  image,
  hosts,
  onClose,
  onSuccess,
}: CreateImageModalProps) {
  const { t } = useI18n();
  const [savedImage, setSavedImage] = useState<ImageItem | null>(image ?? null);
  const effectiveImage = savedImage ?? image ?? null;
  const isEditing = Boolean(effectiveImage);

  const existingContainerProfile = effectiveImage?.profiles?.find(
    (p) => p.instance_type === "container"
  );
  const existingVmProfile = effectiveImage?.profiles?.find(
    (p) => p.instance_type === "virtual-machine"
  );

  const [alias, setAlias] = useState(image?.alias ?? "");
  const [name, setName] = useState(image?.name ?? "");
  const [source, setSource] = useState(image?.source ?? "https://images.linuxcontainers.org");
  const [protocol, setProtocol] = useState(image?.protocol ?? "simplestreams");
  const [osType, setOsType] = useState<"linux" | "windows" | "bsd" | "other">(
    image?.os_type ?? "linux"
  );
  const [enabled, setEnabled] = useState(image ? image.enabled : true);
  const [selectedHostIds, setSelectedHostIds] = useState<number[]>(
    image?.host_ids ?? image?.hosts?.map((h) => h.id) ?? hosts.map((h) => h.id)
  );

  const [containerDraft, setContainerDraft] = useState<ProfileDraftState>(() =>
    buildInitialProfileDraft("container", image?.profiles?.find((p) => p.instance_type === "container"))
  );
  const [vmDraft, setVmDraft] = useState<ProfileDraftState>(() =>
    buildInitialProfileDraft(
      "virtual-machine",
      image?.profiles?.find((p) => p.instance_type === "virtual-machine")
    )
  );

  const [containerExpanded, setContainerExpanded] = useState<boolean>(() =>
    Boolean(image?.profiles?.some((p) => p.instance_type === "container"))
  );
  const [vmExpanded, setVmExpanded] = useState<boolean>(() =>
    Boolean(image?.profiles?.some((p) => p.instance_type === "virtual-machine"))
  );

  const [loading, setLoading] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [containerServerError, setContainerServerError] = useState<string | null>(null);
  const [vmServerError, setVmServerError] = useState<string | null>(null);
  const [testingRemote, setTestingRemote] = useState(false);
  const [fillingRemote, setFillingRemote] = useState(false);
  const [fillNotice, setFillNotice] = useState<string | null>(null);
  const [remoteValidation, setRemoteValidation] = useState<RemoteImageValidationResult | null>(
    null
  );
  const [skipRemoteValidation, setSkipRemoteValidation] = useState(false);

  useModalEscape(onClose, !loading);

  useEffect(() => {
    queueMicrotask(() => {
      const containerProf = image?.profiles?.find((p) => p.instance_type === "container");
      const vmProf = image?.profiles?.find((p) => p.instance_type === "virtual-machine");

      setSavedImage(image ?? null);
      setAlias(image?.alias ?? "");
      setName(image?.name ?? "");
      setSource(image?.source ?? "https://images.linuxcontainers.org");
      setProtocol(image?.protocol ?? "simplestreams");
      setOsType(image?.os_type ?? "linux");
      setEnabled(image ? image.enabled : true);
      setSelectedHostIds(
        image?.host_ids ?? image?.hosts?.map((h) => h.id) ?? hosts.map((h) => h.id)
      );
      setContainerDraft(buildInitialProfileDraft("container", containerProf));
      setVmDraft(buildInitialProfileDraft("virtual-machine", vmProf));
      setContainerExpanded(Boolean(containerProf));
      setVmExpanded(Boolean(vmProf));
      setError(null);
      setContainerServerError(null);
      setVmServerError(null);
      setLoading(false);
      setRemoteValidation(null);
      setFillNotice(null);
      setSkipRemoteValidation(false);
      setTestingRemote(false);
      setFillingRemote(false);
    });
  }, [image, hosts]);

  const toggleHost = (hostId: number) => {
    setSelectedHostIds((prev) =>
      prev.includes(hostId) ? prev.filter((id) => id !== hostId) : [...prev, hostId]
    );
  };

  const selectAllHosts = () => {
    setSelectedHostIds(hosts.map((h) => h.id));
  };

  const clearAllHosts = () => {
    setSelectedHostIds([]);
  };

  const validateDraftInline = (
    type: ImageInstanceType,
    draft: ProfileDraftState
  ): string | null => {
    if (!draft.enabled) {
      return null;
    }
    if (type === "virtual-machine" && !draft.has_cloud_init && !draft.has_agent) {
      return t("imagesValidationVmRequiresCloudInitOrAgent");
    }
    const canExec = type === "container" || draft.has_agent;
    if (canExec && draft.default_user.trim() === "") {
      return t("imagesValidationDefaultUserRequired");
    }
    return null;
  };

  const containerInlineError = validateDraftInline("container", containerDraft);
  const vmInlineError = validateDraftInline("virtual-machine", vmDraft);

  const updateContainerDraft = (patch: Partial<ProfileDraftState>) => {
    setContainerServerError(null);
    setContainerDraft((prev) => ({
      ...prev,
      ...patch,
      capabilities_source: "declared",
      dirty: true,
    }));
  };

  const updateVmDraft = (patch: Partial<ProfileDraftState>) => {
    setVmServerError(null);
    setVmDraft((prev) => ({
      ...prev,
      ...patch,
      capabilities_source: "declared",
      dirty: true,
    }));
  };

  const handleTestRemote = async () => {
    if (!name.trim() || !source.trim()) {
      setError(t("imagesTestRemoteMissingFields"));
      return;
    }
    setError(null);
    setFillNotice(null);
    setTestingRemote(true);
    try {
      const res = await api.adminValidateImage({
        source: source.trim(),
        name: name.trim(),
        protocol: protocol.trim(),
        os_type: osType,
      });
      setRemoteValidation(res);
    } catch (err: unknown) {
      setRemoteValidation({
        valid: false,
        error: extractApiErrorMessage(err, t("imagesRemoteFailed")),
      });
    } finally {
      setTestingRemote(false);
    }
  };

  const handleFillFromRemote = async () => {
    if (!name.trim() || !source.trim()) {
      setError(t("imagesTestRemoteMissingFields"));
      return;
    }
    setError(null);
    setFillNotice(null);
    setContainerServerError(null);
    setVmServerError(null);
    setFillingRemote(true);
    try {
      const res = await api.adminValidateImage({
        source: source.trim(),
        name: name.trim(),
        protocol: protocol.trim(),
        os_type: osType,
      });
      setRemoteValidation(res);

      if (res.valid && res.types) {
        const containerInfo = res.types["container"];
        const vmInfo = res.types["virtual-machine"];

        if (containerInfo) {
          setContainerDraft(buildDiscoveredProfileDraft("container", containerInfo));
          if (containerInfo.available) {
            setContainerExpanded(true);
          }
        }
        if (vmInfo) {
          setVmDraft(buildDiscoveredProfileDraft("virtual-machine", vmInfo));
          if (vmInfo.available) {
            setVmExpanded(true);
          }
        }

        if (containerInfo || vmInfo) {
          setFillNotice(t("imagesFillFromRemoteSuccess"));
        } else {
          setFillNotice(t("imagesFillFromRemoteNoTypes"));
        }
      } else if (res.valid) {
        setFillNotice(t("imagesFillFromRemoteNoTypes"));
      }
    } catch (err: unknown) {
      setRemoteValidation({
        valid: false,
        error: extractApiErrorMessage(err, t("imagesRemoteFailed")),
      });
    } finally {
      setFillingRemote(false);
    }
  };

  const syncProfile = async (
    imageId: number,
    type: ImageInstanceType,
    draft: ProfileDraftState,
    existingProfile?: ImageTypeProfileItem
  ) => {
    if (!draft.enabled) {
      if (existingProfile) {
        await api.adminDeleteImageProfile(imageId, type);
      }
      return;
    }

    if (existingProfile && !draft.dirty) {
      return;
    }

    await api.adminUpsertImageProfile(imageId, type, {
      has_cloud_init: draft.has_cloud_init,
      cloud_init_alias_override:
        draft.has_cloud_init && draft.cloud_init_alias_override.trim() !== ""
          ? draft.cloud_init_alias_override.trim()
          : null,
      has_agent: type === "virtual-machine" ? draft.has_agent : false,
      agent_requires_cdrom:
        type === "virtual-machine" ? draft.agent_requires_cdrom : false,
      ssh_server: draft.ssh_server,
      default_user: draft.default_user.trim() !== "" ? draft.default_user.trim() : null,
      capabilities_source: draft.capabilities_source,
      discovered_metadata:
        draft.capabilities_source === "discovered" ? draft.discovered_metadata : null,
    });
  };

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    setError(null);
    setContainerServerError(null);
    setVmServerError(null);

    if (!alias.trim()) {
      setError(t("imagesValidationAliasRequired"));
      return;
    }

    if (!name.trim()) {
      setError(t("imagesValidationNameRequired"));
      return;
    }

    if (!source.trim()) {
      setError(t("imagesValidationSourceRequired"));
      return;
    }

    if (containerInlineError) {
      setContainerExpanded(true);
      setError(containerInlineError);
      return;
    }

    if (vmInlineError) {
      setVmExpanded(true);
      setError(vmInlineError);
      return;
    }

    setLoading(true);

    let persistedImage: ImageItem;
    try {
      if (isEditing && effectiveImage) {
        const res = await api.adminUpdateImage(effectiveImage.id, {
          alias: alias.trim(),
          name: name.trim(),
          source: source.trim(),
          protocol: protocol.trim(),
          os_type: osType,
          enabled,
          host_ids: selectedHostIds,
          skip_remote_validation: skipRemoteValidation,
        });
        persistedImage = res.image;
      } else {
        const res = await api.adminCreateImage({
          alias: alias.trim(),
          name: name.trim(),
          source: source.trim(),
          protocol: protocol.trim(),
          os_type: osType,
          enabled,
          host_ids: selectedHostIds,
          skip_remote_validation: skipRemoteValidation,
        });
        persistedImage = res.image;
      }
      setSavedImage(persistedImage);
    } catch (err: unknown) {
      setError(extractApiErrorMessage(err, t("imagesSaveFailed")));
      setLoading(false);
      return;
    }

    let profileErrorOccurred = false;

    try {
      await syncProfile(
        persistedImage.id,
        "container",
        containerDraft,
        existingContainerProfile
      );
    } catch (err: unknown) {
      profileErrorOccurred = true;
      const msg = extractApiErrorMessage(err, t("imagesSaveFailed"));
      setContainerExpanded(true);
      setContainerServerError(msg);
      setError(
        t("imagesProfileSaveFailed", {
          type: t("imagesColumnContainer"),
          error: msg,
        })
      );
    }

    try {
      await syncProfile(
        persistedImage.id,
        "virtual-machine",
        vmDraft,
        existingVmProfile
      );
    } catch (err: unknown) {
      profileErrorOccurred = true;
      const msg = extractApiErrorMessage(err, t("imagesSaveFailed"));
      setVmExpanded(true);
      setVmServerError(msg);
      setError(
        t("imagesProfileSaveFailed", {
          type: t("imagesColumnVm"),
          error: msg,
        })
      );
    }

    onSuccess();
    setLoading(false);

    if (!profileErrorOccurred) {
      onClose();
    }
  };

  const renderProfileSection = (
    type: ImageInstanceType,
    draft: ProfileDraftState,
    expanded: boolean,
    setExpanded: React.Dispatch<React.SetStateAction<boolean>>,
    updateDraft: (patch: Partial<ProfileDraftState>) => void,
    inlineError: string | null,
    serverError: string | null
  ) => {
    const isVm = type === "virtual-machine";
    const sectionTitle = isVm
      ? t("imagesVmProfileTitle")
      : t("imagesContainerProfileTitle");
    const enableLabel = isVm
      ? t("imagesEnableVmSupport")
      : t("imagesEnableContainerSupport");
    const activeError = serverError ?? inlineError;

    return (
      <div className="border border-gray-200 dark:border-gray-800 rounded-2xl overflow-hidden bg-gray-50/40 dark:bg-gray-900/40">
        {/* Section Header */}
        <button
          type="button"
          onClick={() => setExpanded((prev) => !prev)}
          className="w-full flex items-center justify-between px-4 py-3 text-left hover:bg-gray-100/70 dark:hover:bg-gray-800/50 transition"
        >
          <div className="flex items-center space-x-2.5">
            {expanded ? (
              <ChevronDown className="w-4 h-4 text-gray-400" />
            ) : (
              <ChevronRight className="w-4 h-4 text-gray-400" />
            )}
            {isVm ? (
              <Cpu className="w-4 h-4 text-indigo-500" />
            ) : (
              <Box className="w-4 h-4 text-blue-500" />
            )}
            <span className="text-xs font-bold text-gray-900 dark:text-white">
              {sectionTitle}
            </span>
          </div>

          <div className="flex items-center space-x-2">
            {draft.enabled && (
              <span
                className={`px-2 py-0.5 rounded-md text-[10px] font-semibold uppercase tracking-wide border ${
                  draft.capabilities_source === "discovered"
                    ? "bg-teal-500/10 text-teal-700 dark:text-teal-400 border-teal-500/20"
                    : "bg-indigo-500/10 text-indigo-700 dark:text-indigo-400 border-indigo-500/20"
                }`}
              >
                {draft.capabilities_source === "discovered"
                  ? t("imagesProfileSourceDiscoveredBadge")
                  : t("imagesProfileSourceDeclaredBadge")}
              </span>
            )}
            {draft.enabled ? (
              <span className="px-2 py-0.5 rounded-md text-[10px] font-semibold bg-emerald-500/10 text-emerald-700 dark:text-emerald-400 border border-emerald-500/20">
                {t("imagesProfileActiveBadge")}
              </span>
            ) : (
              <span className="px-2 py-0.5 rounded-md text-[10px] font-medium bg-gray-200/70 dark:bg-gray-800 text-gray-500 dark:text-gray-400">
                {t("imagesProfileNone")}
              </span>
            )}
          </div>
        </button>

        {/* Section Body */}
        {expanded && (
          <div className="px-4 pb-4 pt-2 border-t border-gray-200 dark:border-gray-800 space-y-3">
            {/* Enable Toggle */}
            <label className="flex items-center space-x-2 cursor-pointer text-xs font-semibold text-gray-800 dark:text-gray-200">
              <input
                type="checkbox"
                checked={draft.enabled}
                onChange={(e) => updateDraft({ enabled: e.target.checked })}
                className="rounded border-gray-300 text-blue-600 focus:ring-blue-500"
              />
              <span>{enableLabel}</span>
            </label>

            {draft.enabled && (
              <div className="space-y-3 pt-1">
                {activeError && (
                  <div className="flex items-start space-x-2 p-2.5 rounded-xl bg-red-500/10 border border-red-500/20 text-red-600 dark:text-red-400 text-[11px]">
                    <AlertCircle className="w-3.5 h-3.5 mt-0.5 shrink-0" />
                    <span>{activeError}</span>
                  </div>
                )}

                {/* cloud-init checkbox */}
                <div className="space-y-2">
                  <label className="flex items-center space-x-2 cursor-pointer text-xs text-gray-700 dark:text-gray-300">
                    <input
                      type="checkbox"
                      checked={draft.has_cloud_init}
                      onChange={(e) =>
                        updateDraft({
                          has_cloud_init: e.target.checked,
                          cloud_init_alias_override: e.target.checked
                            ? draft.cloud_init_alias_override
                            : "",
                        })
                      }
                      className="rounded border-gray-300 text-blue-600 focus:ring-blue-500"
                    />
                    <span>{t("imagesCloudInitInstalled")}</span>
                  </label>

                  {draft.has_cloud_init && (
                    <div className="pl-6">
                      <label className="block text-[11px] font-semibold text-gray-600 dark:text-gray-400 mb-1">
                        {t("imagesCloudInitAliasOverride")}
                      </label>
                      <input
                        type="text"
                        value={draft.cloud_init_alias_override}
                        onChange={(e) =>
                          updateDraft({ cloud_init_alias_override: e.target.value })
                        }
                        placeholder={t("imagesCloudInitAliasOverridePlaceholder")}
                        className="w-full px-3 py-2 bg-white dark:bg-gray-800/80 border border-gray-200 dark:border-gray-700 rounded-xl text-xs text-gray-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-blue-500 font-mono"
                      />
                    </div>
                  )}
                </div>

                {/* VM-only incus-agent & agent_requires_cdrom */}
                {isVm && (
                  <div className="space-y-2">
                    <label className="flex items-center space-x-2 cursor-pointer text-xs text-gray-700 dark:text-gray-300">
                      <input
                        type="checkbox"
                        checked={draft.has_agent}
                        onChange={(e) =>
                          updateDraft({
                            has_agent: e.target.checked,
                            agent_requires_cdrom: e.target.checked
                              ? draft.agent_requires_cdrom
                              : false,
                          })
                        }
                        className="rounded border-gray-300 text-blue-600 focus:ring-blue-500"
                      />
                      <span>{t("imagesIncusAgentInstalled")}</span>
                    </label>

                    <label className="flex items-center space-x-2 pl-6 cursor-pointer text-xs text-gray-700 dark:text-gray-300">
                      <input
                        type="checkbox"
                        checked={draft.agent_requires_cdrom}
                        onChange={(e) =>
                          updateDraft({ agent_requires_cdrom: e.target.checked })
                        }
                        className="rounded border-gray-300 text-blue-600 focus:ring-blue-500"
                      />
                      <span>{t("imagesAgentRequiresCdrom")}</span>
                    </label>
                  </div>
                )}

                {/* SSH Server & Default User */}
                <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                  <div>
                    <label className="block text-[11px] font-semibold text-gray-600 dark:text-gray-400 mb-1">
                      {t("imagesSshServerLabel")}
                    </label>
                    <select
                      value={draft.ssh_server}
                      onChange={(e) =>
                        updateDraft({ ssh_server: e.target.value as SshServerMode })
                      }
                      className="w-full px-3 py-2 bg-white dark:bg-gray-800/80 border border-gray-200 dark:border-gray-700 rounded-xl text-xs text-gray-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-blue-500"
                    >
                      <option value="present">{t("imagesSshServerPresent")}</option>
                      <option value="install">{t("imagesSshServerInstall")}</option>
                      <option value="absent">{t("imagesSshServerAbsent")}</option>
                    </select>
                  </div>

                  <div>
                    <label className="block text-[11px] font-semibold text-gray-600 dark:text-gray-400 mb-1">
                      {t("imagesDefaultUserLabel")}
                    </label>
                    <input
                      type="text"
                      value={draft.default_user}
                      onChange={(e) => updateDraft({ default_user: e.target.value })}
                      placeholder={t("imagesDefaultUserPlaceholder")}
                      className="w-full px-3 py-2 bg-white dark:bg-gray-800/80 border border-gray-200 dark:border-gray-700 rounded-xl text-xs text-gray-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-blue-500 font-mono"
                    />
                  </div>
                </div>
              </div>
            )}
          </div>
        )}
      </div>
    );
  };

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/60 backdrop-blur-sm animate-in fade-in duration-200">
      <div className="bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-800 rounded-3xl w-full max-w-2xl overflow-hidden shadow-2xl relative transition-colors">
        {/* Header */}
        <div className="flex items-center justify-between px-6 py-4 border-b border-gray-200 dark:border-gray-800">
          <div className="flex items-center space-x-3">
            <div className="p-2 bg-blue-500/10 dark:bg-blue-500/20 text-blue-600 dark:text-blue-400 rounded-xl">
              <Layers className="w-5 h-5" />
            </div>
            <div>
              <h2 className="text-base font-bold text-gray-900 dark:text-white">
                {isEditing ? t("imagesModalEditTitle") : t("imagesModalAddTitle")}
              </h2>
              <p className="text-xs text-gray-500 dark:text-gray-400">
                {t("imagesModalSubtitle")}
              </p>
            </div>
          </div>
          <button
            onClick={onClose}
            className="text-gray-400 hover:text-gray-600 dark:hover:text-gray-200 transition"
          >
            <X className="w-5 h-5" />
          </button>
        </div>

        {/* Form Body */}
        <form onSubmit={handleSubmit} className="p-6 space-y-4 max-h-[80vh] overflow-y-auto">
          {error && (
            <div className="p-3 bg-red-500/10 border border-red-500/20 text-red-600 dark:text-red-400 text-xs rounded-xl">
              {error}
            </div>
          )}

          {/* Display Name / Alias */}
          <div>
            <label className="block text-xs font-semibold text-gray-700 dark:text-gray-300 mb-1">
              {t("imagesFieldAliasLabel")}
            </label>
            <input
              type="text"
              required
              value={alias}
              onChange={(e) => setAlias(e.target.value)}
              placeholder={t("imagesFieldAliasPlaceholder")}
              className="w-full px-3.5 py-2.5 bg-gray-50 dark:bg-gray-800/60 border border-gray-200 dark:border-gray-700 rounded-xl text-xs text-gray-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-blue-500"
            />
          </div>

          {/* Image Identifier / Technical Name */}
          <div>
            <label className="block text-xs font-semibold text-gray-700 dark:text-gray-300 mb-1">
              {t("imagesFieldNameLabel")}
            </label>
            <input
              type="text"
              required
              value={name}
              onChange={(e) => {
                setName(e.target.value);
                setRemoteValidation(null);
                setFillNotice(null);
              }}
              placeholder={t("imagesFieldNamePlaceholder")}
              className="w-full px-3.5 py-2.5 bg-gray-50 dark:bg-gray-800/60 border border-gray-200 dark:border-gray-700 rounded-xl text-xs text-gray-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-blue-500 font-mono"
            />
          </div>

          {/* OS Type Selector */}
          <div>
            <label className="block text-xs font-semibold text-gray-700 dark:text-gray-300 mb-1.5">
              {t("imagesFieldOsFamilyLabel")}
            </label>
            <div className="grid grid-cols-4 gap-2">
              {(["linux"] as const).map((type) => (
                <button
                  key={type}
                  type="button"
                  onClick={() => setOsType(type)}
                  className={`py-2 px-3 rounded-xl border text-xs font-medium capitalize transition ${
                    osType === type
                      ? "bg-blue-50 dark:bg-blue-600/15 border-blue-500 text-blue-600 dark:text-blue-400 font-bold"
                      : "bg-gray-50 dark:bg-gray-800/40 border-gray-200 dark:border-gray-700/60 text-gray-600 dark:text-gray-400 hover:border-gray-300"
                  }`}
                >
                  {type}
                </button>
              ))}
            </div>
            <p className="text-[11px] text-gray-500 dark:text-gray-400 mt-1.5">
              {t("imagesFieldOsFamilyHint")}
            </p>
          </div>

          {/* Source Server & Protocol */}
          <div className="grid grid-cols-3 gap-3">
            <div className="col-span-2">
              <label className="block text-xs font-semibold text-gray-700 dark:text-gray-300 mb-1">
                {t("imagesFieldSourceLabel")}
              </label>
              <input
                type="text"
                required
                value={source}
                onChange={(e) => {
                  setSource(e.target.value);
                  setRemoteValidation(null);
                  setFillNotice(null);
                }}
                placeholder={t("imagesFieldSourcePlaceholder")}
                className="w-full px-3.5 py-2.5 bg-gray-50 dark:bg-gray-800/60 border border-gray-200 dark:border-gray-700 rounded-xl text-xs text-gray-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-blue-500 font-mono"
              />
            </div>
            <div>
              <label className="block text-xs font-semibold text-gray-700 dark:text-gray-300 mb-1">
                {t("imagesFieldProtocolLabel")}
              </label>
              <input
                type="text"
                value={protocol}
                onChange={(e) => {
                  setProtocol(e.target.value);
                  setRemoteValidation(null);
                  setFillNotice(null);
                }}
                placeholder={t("imagesFieldProtocolPlaceholder")}
                className="w-full px-3.5 py-2.5 bg-gray-50 dark:bg-gray-800/60 border border-gray-200 dark:border-gray-700 rounded-xl text-xs text-gray-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-blue-500 font-mono"
              />
            </div>
          </div>

          {/* Remote Server Pre-flight Check & Discovery */}
          <div className="space-y-2">
            <div className="flex flex-wrap items-center gap-2">
              <button
                type="button"
                onClick={handleTestRemote}
                disabled={testingRemote || fillingRemote || loading}
                className="inline-flex items-center space-x-2 px-3.5 py-2 rounded-xl border border-gray-200 dark:border-gray-700 bg-gray-50 dark:bg-gray-800/60 hover:bg-gray-100 dark:hover:bg-gray-800 text-xs font-semibold text-gray-700 dark:text-gray-200 transition disabled:opacity-50"
              >
                {testingRemote ? (
                  <Loader2 className="w-3.5 h-3.5 animate-spin text-blue-500" />
                ) : (
                  <Globe className="w-3.5 h-3.5 text-blue-500" />
                )}
                <span>
                  {testingRemote ? t("imagesTestingRemoteBtn") : t("imagesTestRemoteBtn")}
                </span>
              </button>

              <button
                type="button"
                onClick={handleFillFromRemote}
                disabled={testingRemote || fillingRemote || loading}
                className="inline-flex items-center space-x-2 px-3.5 py-2 rounded-xl border border-indigo-200 dark:border-indigo-800/70 bg-indigo-50/70 dark:bg-indigo-950/30 hover:bg-indigo-100/80 dark:hover:bg-indigo-900/40 text-xs font-semibold text-indigo-700 dark:text-indigo-300 transition disabled:opacity-50"
              >
                {fillingRemote ? (
                  <Loader2 className="w-3.5 h-3.5 animate-spin text-indigo-500" />
                ) : (
                  <Sparkles className="w-3.5 h-3.5 text-indigo-500" />
                )}
                <span>
                  {fillingRemote
                    ? t("imagesFillingFromRemoteBtn")
                    : t("imagesFillFromRemoteBtn")}
                </span>
              </button>
            </div>

            {remoteValidation?.valid === true && (
              <div className="bg-emerald-500/10 border border-emerald-500/20 text-emerald-600 dark:text-emerald-400 text-xs rounded-xl p-3 space-y-1">
                <div>
                  {`✓ ${
                    remoteValidation.architectures?.length
                      ? t("imagesRemoteVerifiedWithArch", {
                          architectures: remoteValidation.architectures.join(", "),
                        })
                      : t("imagesRemoteVerified")
                  }`}
                </div>
                {fillNotice && <div className="text-[11px] opacity-90">{fillNotice}</div>}
              </div>
            )}

            {remoteValidation?.valid === false && (
              <div className="bg-red-500/10 border border-red-500/20 text-red-600 dark:text-red-400 text-xs rounded-xl p-3">
                <div>{remoteValidation.error || t("imagesRemoteFailed")}</div>
                <label className="flex items-center space-x-2 mt-2 text-xs cursor-pointer">
                  <input
                    type="checkbox"
                    checked={skipRemoteValidation}
                    onChange={(e) => setSkipRemoteValidation(e.target.checked)}
                    className="rounded text-blue-600"
                  />
                  <span>{t("imagesBypassRemoteValidation")}</span>
                </label>
              </div>
            )}
          </div>

          {/* Capability Profiles Section */}
          <div className="space-y-2.5">
            <div>
              <div className="text-xs font-bold text-gray-800 dark:text-gray-200">
                {t("imagesCapabilityProfilesTitle")}
              </div>
              <p className="text-[11px] text-gray-500 dark:text-gray-400">
                {t("imagesCapabilityProfilesHint")}
              </p>
            </div>

            {renderProfileSection(
              "container",
              containerDraft,
              containerExpanded,
              setContainerExpanded,
              updateContainerDraft,
              containerInlineError,
              containerServerError
            )}

            {renderProfileSection(
              "virtual-machine",
              vmDraft,
              vmExpanded,
              setVmExpanded,
              updateVmDraft,
              vmInlineError,
              vmServerError
            )}
          </div>

          {/* Compute Nodes Association */}
          <div>
            <div className="flex items-center justify-between mb-1.5">
              <label className="text-xs font-semibold text-gray-700 dark:text-gray-300">
                {t("imagesAvailableHostsLabel", {
                  selected: selectedHostIds.length,
                  total: hosts.length,
                })}
              </label>
              <div className="flex items-center space-x-2 text-[11px]">
                <button
                  type="button"
                  onClick={selectAllHosts}
                  className="text-blue-600 dark:text-blue-400 hover:underline"
                >
                  {t("imagesSelectAllHosts")}
                </button>
                <span className="text-gray-300 dark:text-gray-600">|</span>
                <button
                  type="button"
                  onClick={clearAllHosts}
                  className="text-gray-500 dark:text-gray-400 hover:underline"
                >
                  {t("imagesClearAllHosts")}
                </button>
              </div>
            </div>

            <div className="space-y-1.5 max-h-36 overflow-y-auto p-2 border border-gray-200 dark:border-gray-800 rounded-xl bg-gray-50/50 dark:bg-gray-900/50">
              {hosts.map((host) => {
                const isChecked = selectedHostIds.includes(host.id);
                return (
                  <label
                    key={host.id}
                    className="flex items-center justify-between p-2 rounded-lg hover:bg-gray-100 dark:hover:bg-gray-800/60 cursor-pointer text-xs"
                  >
                    <div className="flex items-center space-x-2">
                      <input
                        type="checkbox"
                        checked={isChecked}
                        onChange={() => toggleHost(host.id)}
                        className="rounded border-gray-300 text-blue-600 focus:ring-blue-500"
                      />
                      <span className="font-semibold text-gray-900 dark:text-white">
                        {host.name}
                      </span>
                      {host.region && (
                        <span className="text-[10px] text-gray-400 dark:text-gray-500">
                          ({host.region})
                        </span>
                      )}
                    </div>
                    <span className="text-[10px] font-mono text-gray-400">
                      {host.endpoint_url}
                    </span>
                  </label>
                );
              })}
            </div>
          </div>

          {/* Enabled Status Toggle */}
          <div className="flex items-center justify-between p-3 bg-gray-50 dark:bg-gray-800/40 border border-gray-200 dark:border-gray-700/60 rounded-xl">
            <div>
              <div className="text-xs font-semibold text-gray-900 dark:text-white">
                {t("imagesActiveInCatalogTitle")}
              </div>
              <div className="text-[11px] text-gray-500 dark:text-gray-400">
                {t("imagesActiveInCatalogDesc")}
              </div>
            </div>
            <button
              type="button"
              onClick={() => setEnabled((prev) => !prev)}
              className={`w-11 h-6 flex items-center rounded-full p-1 transition duration-200 ease-in-out ${
                enabled ? "bg-blue-600 justify-end" : "bg-gray-300 dark:bg-gray-700 justify-start"
              }`}
            >
              <div className="bg-white w-4 h-4 rounded-full shadow-md" />
            </button>
          </div>

          {/* Modal Footer Actions */}
          <div className="flex items-center justify-end space-x-3 pt-3 border-t border-gray-200 dark:border-gray-800">
            <button
              type="button"
              onClick={onClose}
              disabled={loading}
              className="px-4 py-2.5 text-xs font-semibold text-gray-600 dark:text-gray-400 hover:text-gray-900 dark:hover:text-white transition"
            >
              {t("imagesCancelBtn")}
            </button>
            <button
              type="submit"
              disabled={loading}
              className="px-5 py-2.5 bg-blue-600 hover:bg-blue-700 text-white rounded-xl text-xs font-semibold shadow-md shadow-blue-600/20 transition disabled:opacity-50"
            >
              {loading
                ? t("imagesSavingBtn")
                : isEditing
                ? t("imagesUpdateBtn")
                : t("imagesAddSubmitBtn")}
            </button>
          </div>
        </form>
      </div>
    </div>
  );
}
