"use client";

import React, { useState } from "react";
import {
  X,
  Server,
  Loader2,
  CheckCircle2,
  Key,
  FileCheck,
} from "lucide-react";
import { api, HostNode, IpPool } from "@/lib/api";
import { toSelectionPayload } from "@/lib/images/imageSelection";
import { HostImagesSection } from "./HostImagesSection";
import { HostCapacityFields, HostCapacityValues } from "./HostCapacityFields";
import { HostConnectionFields } from "./HostConnectionFields";
import { NodeOnboardingIpStep } from "./NodeOnboardingIpStep";
import { NodeOnboardingPoolsStep } from "./NodeOnboardingPoolsStep";
import { useHostVerify } from "./useHostVerify";
import { useHostImageSelection } from "./useHostImageSelection";
import {
  HOST_DEFAULTS,
  HostDriver,
  isValidHttpUrl,
  validateHostForm,
  buildCreateHostWithTokenPayload,
  buildCreateHostWithCertPayload,
} from "./hostFormSchema";
import { useI18n } from "@/lib/i18n/I18nContext";
import { useModalEscape } from "@/lib/hooks/useModalEscape";

interface CreateHostModalProps {
  onClose: () => void;
  onSuccess: (newHost: HostNode) => void;
  onHostChanged?: () => void;
}

export function CreateHostModal({ onClose, onSuccess, onHostChanged }: CreateHostModalProps) {
  const { t } = useI18n();

  // Wizard step state (Step 1 = core node setup, Step 2 = IP pools, Step 3 = Storage pools)
  const [step, setStep] = useState<1 | 2 | 3>(1);
  const [createdHost, setCreatedHost] = useState<HostNode | null>(null);
  const [addedIpPools, setAddedIpPools] = useState<IpPool[]>([]);

  // Mode: primary is "token" (Connect with token), secondary is "cert" (Add with certificate)
  const [mode, setMode] = useState<"token" | "cert">("token");

  // Common Fields
  const [name, setName] = useState("");
  const [region] = useState("");
  const [driver, setDriver] = useState<HostDriver>("incus");
  const [isActive, setIsActive] = useState(true);
  const [autoDiscoverCapacity, setAutoDiscoverCapacity] = useState(true);
  const [capacity, setCapacity] = useState<HostCapacityValues>({
    totalCpuCores: HOST_DEFAULTS.cpuCores,
    totalRamGb: HOST_DEFAULTS.ramGb,
    cpuOvercommit: HOST_DEFAULTS.overcommit,
    ramOvercommit: HOST_DEFAULTS.overcommit,
  });

  // Token Mode
  const [token, setToken] = useState("");

  // Certificate Mode
  const [endpointUrl, setEndpointUrl] = useState("https://127.0.0.1:8443");
  const [expectedFingerprint, setExpectedFingerprint] = useState("");

  // Verification State
  const {
    verifyLoading,
    verifyResult,
    verifyError,
    verify,
  } = useHostVerify(
    (params: {
      endpoint_url: string;
      driver: HostDriver;
      expected_fingerprint?: string;
    }) => api.adminTestHostConnection(params)
  );

  // Image Selection State
  const {
    autoAttachImages,
    setAutoAttachImages,
    imageSelection,
    setImageSelection,
    imageCounts,
    setImageCounts,
    countsLoading,
    selectionValidation,
  } = useHostImageSelection({ mode: "create" });

  const [loading, setLoading] = useState(false);
  const [error, setError] = useState<string | null>(null);

  useModalEscape(onClose, !loading && !verifyLoading);

  // Validation
  const isFormValid = validateHostForm(
    mode === "token"
      ? {
          mode: "token",
          name,
          token,
          autoDiscoverCapacity,
          capacity,
        }
      : {
          mode: "cert",
          name,
          endpointUrl,
          expectedFingerprint,
          autoDiscoverCapacity,
          capacity,
        }
  );

  const handleVerifyConnection = () => {
    void verify({
      endpoint_url: endpointUrl.trim(),
      driver,
      expected_fingerprint: expectedFingerprint.trim() || undefined,
    });
  };

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    setError(null);

    if (!isFormValid) {
      setError(t("fillRequiredFieldsToTest") || "Please fill in all required fields correctly.");
      return;
    }

    if (!selectionValidation.valid) {
      setError(t("atLeastOneImageRequired"));
      return;
    }

    try {
      setLoading(true);

      const imagesPayload = toSelectionPayload(imageSelection, "create");
      const res =
        mode === "token"
          ? await api.adminConnectWithToken(
              buildCreateHostWithTokenPayload({
                name,
                token,
                driver,
                region,
                isActive,
                autoDiscoverCapacity,
                capacity,
                autoAttachImages,
                images: imagesPayload,
              })
            )
          : await api.adminAddWithCertificate(
              buildCreateHostWithCertPayload({
                name,
                endpointUrl,
                expectedFingerprint,
                driver,
                region,
                isActive,
                autoDiscoverCapacity,
                capacity,
                autoAttachImages,
                images: imagesPayload,
              })
            );

      onSuccess(res.host);
      setCreatedHost(res.host);
      setStep(2);
    } catch (err: unknown) {
      if (err instanceof Error) {
        setError(err.message);
      } else {
        setError("Failed to create compute node.");
      }
    } finally {
      setLoading(false);
    }
  };

  const wizardSteps: ReadonlyArray<{ id: 1 | 2 | 3; label: string }> = [
    { id: 1, label: t("wizardStepNode") },
    { id: 2, label: t("wizardStepIpPools") },
    { id: 3, label: t("wizardStepStoragePools") },
  ];

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/60 backdrop-blur-sm animate-fadeIn">
      <div className="relative w-full max-w-5xl bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-800 rounded-3xl shadow-2xl max-h-[92vh] flex flex-col overflow-hidden transition-colors">
        <div className="px-6 py-4 border-b border-gray-100 dark:border-gray-800 flex-shrink-0 flex flex-col lg:flex-row lg:items-center lg:justify-between gap-3">
          <div className="flex items-center justify-between lg:justify-start gap-3">
            <div className="flex items-center space-x-3">
              <div className="p-2 rounded-2xl bg-indigo-500/10 text-indigo-600 dark:text-indigo-400">
                <Server className="w-5 h-5" />
              </div>
              <div>
                <h2 className="text-lg font-bold text-gray-900 dark:text-white tracking-tight">
                  {t("createNode")}
                </h2>
                <p className="text-xs text-gray-500 dark:text-gray-400">{t("nodesSubtitle")}</p>
              </div>
            </div>
            <button
              type="button"
              onClick={onClose}
              className="lg:hidden p-2 rounded-xl text-gray-400 hover:text-gray-600 dark:hover:text-gray-200 hover:bg-gray-100 dark:hover:bg-gray-800 transition"
            >
              <X className="w-5 h-5" />
            </button>
          </div>

          <div className="flex items-center gap-3">
            <ol className="flex items-center gap-2 text-xs flex-1 lg:flex-none">
              {wizardSteps.map((s, idx) => {
                const isCurrent = step === s.id;
                const isDone = step > s.id;
                return (
                  <React.Fragment key={s.id}>
                    <li
                      className={`flex items-center gap-1.5 px-2.5 py-1 rounded-full font-medium whitespace-nowrap transition-colors ${
                        isCurrent
                          ? "bg-indigo-600 text-white"
                          : isDone
                            ? "bg-emerald-500/15 text-emerald-700 dark:text-emerald-300"
                            : "bg-gray-100 dark:bg-gray-800 text-gray-500 dark:text-gray-400"
                      }`}
                    >
                      <span className="font-mono text-[11px]">{isDone ? "✓" : s.id}</span>
                      <span>{s.label}</span>
                    </li>
                    {idx < wizardSteps.length - 1 && (
                      <li aria-hidden="true" className="w-4 lg:w-6 h-px bg-gray-200 dark:bg-gray-800 shrink-0" />
                    )}
                  </React.Fragment>
                );
              })}
            </ol>
            <button
              type="button"
              onClick={onClose}
              className="hidden lg:inline-flex p-2 rounded-xl text-gray-400 hover:text-gray-600 dark:hover:text-gray-200 hover:bg-gray-100 dark:hover:bg-gray-800 transition"
            >
              <X className="w-5 h-5" />
            </button>
          </div>
        </div>

        <div className="flex-1 min-h-0 flex flex-col">
          {step === 2 && createdHost ? (
            <div className="flex-1 min-h-0 overflow-y-auto px-6 py-4">
              <NodeOnboardingIpStep
                host={createdHost}
                addedPools={addedIpPools}
                onPoolAdded={(pool) => {
                  setAddedIpPools((prev) => [...prev, pool]);
                  onHostChanged?.();
                }}
                onSkip={() => setStep(3)}
                onContinue={() => setStep(3)}
              />
            </div>
          ) : step === 3 && createdHost ? (
            <div className="flex-1 min-h-0 overflow-y-auto px-6 py-4">
              <NodeOnboardingPoolsStep
                host={createdHost}
                onBack={() => setStep(2)}
                onChanged={() => onHostChanged?.()}
                onFinish={() => {
                  onHostChanged?.();
                  onClose();
                }}
              />
            </div>
          ) : (
            <form method="post" onSubmit={handleSubmit} className="flex-1 min-h-0 flex flex-col">
              <div className="flex-1 min-h-0 overflow-y-auto px-6 py-4">
                <div className="grid grid-cols-1 lg:grid-cols-12 gap-5 items-start">
                  <div className="lg:col-span-7 space-y-3.5">
          {/* Primary Action / Secondary Action Tabs */}
        <div className="flex space-x-2 p-1 bg-gray-100 dark:bg-gray-800/80 rounded-2xl">
          <button
            type="button"
            onClick={() => {
              setMode("token");
              setError(null);
            }}
            className={`flex-1 flex items-center justify-center space-x-2 py-2 px-3 rounded-xl text-xs font-semibold transition ${
              mode === "token"
                ? "bg-white dark:bg-gray-900 text-indigo-600 dark:text-indigo-400 shadow-sm"
                : "text-gray-600 dark:text-gray-400 hover:text-gray-900 dark:hover:text-white"
            }`}
          >
            <Key className="w-3.5 h-3.5" />
            <span>{t("connectWithToken") || "Connect with token (Primary)"}</span>
          </button>
          <button
            type="button"
            onClick={() => {
              setMode("cert");
              setError(null);
            }}
            className={`flex-1 flex items-center justify-center space-x-2 py-2 px-3 rounded-xl text-xs font-semibold transition ${
              mode === "cert"
                ? "bg-white dark:bg-gray-900 text-indigo-600 dark:text-indigo-400 shadow-sm"
                : "text-gray-600 dark:text-gray-400 hover:text-gray-900 dark:hover:text-white"
            }`}
          >
            <FileCheck className="w-3.5 h-3.5" />
            <span>{t("addWithCertificate") || "Add with certificate"}</span>
          </button>
        </div>

        {error && (
          <div className="p-3 rounded-xl bg-red-500/10 border border-red-500/20 text-xs text-red-600 dark:text-red-400">
            {error}
          </div>
        )}

          <HostConnectionFields
            name={name}
            onNameChange={setName}
            endpointUrl={endpointUrl}
            onEndpointUrlChange={setEndpointUrl}
            driver={driver}
            onDriverChange={setDriver}
            isActive={isActive}
            onIsActiveChange={setIsActive}
            verifyResult={verifyResult}
            verifyError={verifyError}
            verifyLoading={verifyLoading}
            onVerify={handleVerifyConnection}
            showEndpoint={mode === "cert"}
            showVerify={mode === "cert"}
            showActive={false}
            showNameValidationHint
            showEndpointPortHint
            validateEndpointBorder
            wrapEndpointSection={mode === "cert"}
            verifyDisabled={!isValidHttpUrl(endpointUrl)}
            verifyButtonCursorNotAllowed
          >
            {mode === "token" ? (
              <div className="p-4 rounded-2xl bg-gray-50 dark:bg-gray-800/40 border border-gray-200 dark:border-gray-700/60 space-y-2">
                <div className="flex items-center space-x-1.5 text-xs font-bold uppercase tracking-wider text-gray-700 dark:text-gray-300">
                  <Key className="w-3.5 h-3.5 text-amber-500" />
                  <span>{t("trustToken")}</span>
                </div>
                <p className="text-[11px] text-gray-500 dark:text-gray-400">
                  Generate a single-use token on your {driver === "lxd" ? "LXD" : "Incus"} server via:
                  <code className="ml-1 px-1.5 py-0.5 rounded bg-gray-200 dark:bg-gray-700 font-mono text-[10px]">
                    {driver === "lxd"
                      ? "lxc config trust add --name panel"
                      : "incus config trust add panel"}
                  </code>
                </p>
                <div className="relative">
                  <textarea
                    rows={3}
                    required
                    value={token}
                    onChange={(e) => setToken(e.target.value.trim())}
                    placeholder={t("trustTokenPlaceholder")}
                    className="w-full p-3 rounded-xl bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-700 text-xs font-mono text-gray-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-indigo-500/50 resize-none break-all"
                  />
                </div>
              </div>
            ) : (
              <div>
                <label className="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1.5">
                  {t("serverFingerprint")} (SHA-256) <span className="text-red-500">*</span>
                </label>
                <input
                  type="text"
                  required
                  value={expectedFingerprint}
                  onChange={(e) => setExpectedFingerprint(e.target.value.trim().toLowerCase())}
                  placeholder={t("serverFingerprintPlaceholder")}
                  className="w-full px-3.5 py-2.5 rounded-xl bg-gray-50 dark:bg-gray-800/60 border border-gray-200 dark:border-gray-700 text-xs font-mono text-gray-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-indigo-500/50"
                />
                <p className="mt-1 text-[11px] text-gray-500 dark:text-gray-400">
                  Run <code className="font-mono text-[10px]">{driver === "lxd" ? "lxc info" : "incus info"}</code> on the host to copy its server fingerprint. First add the panel certificate with <code className="font-mono text-[10px]">{driver === "lxd" ? "lxc config trust add incus-panel.crt" : "incus config trust add-certificate incus-panel.crt"}</code>.
                </p>
              </div>
            )}
          </HostConnectionFields>

          {/* Node Capacity */}
          <HostCapacityFields
            section="capacity"
            values={capacity}
            onChange={(patch) => setCapacity((prev) => ({ ...prev, ...patch }))}
            autoDiscover={autoDiscoverCapacity}
            onAutoDiscoverChange={setAutoDiscoverCapacity}
            showAutoDiscover
          />
                  </div>

                  <div className="lg:col-span-5 space-y-3.5">
          {/* Overcommit Multipliers */}
          <HostCapacityFields
            section="overcommit"
            values={capacity}
            onChange={(patch) => setCapacity((prev) => ({ ...prev, ...patch }))}
          />

          {/* Node Images */}
          <HostImagesSection
            flow="create"
            autoAttachImages={autoAttachImages}
            onAutoAttachChange={setAutoAttachImages}
            selection={imageSelection}
            onSelectionChange={setImageSelection}
            counts={imageCounts}
            onCountsUpdate={setImageCounts}
            countsLoading={countsLoading}
            validationError={!selectionValidation.valid ? t("atLeastOneImageRequired") : null}
          />

          <div className="p-3.5 rounded-xl bg-gray-50 dark:bg-gray-800/40 border border-gray-200 dark:border-gray-700/60">
            <label className="flex items-center space-x-2.5 cursor-pointer">
              <input
                type="checkbox"
                checked={isActive}
                onChange={(e) => setIsActive(e.target.checked)}
                className="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"
              />
              <span className="text-xs font-medium text-gray-800 dark:text-gray-200">
                {t("activeNode")}
              </span>
            </label>
          </div>
                  </div>
                </div>
              </div>

              <div className="flex-shrink-0 flex items-center justify-end space-x-3 px-6 py-3.5 border-t border-gray-100 dark:border-gray-800 bg-white dark:bg-gray-900">
                <button
                  type="button"
                  onClick={onClose}
                  disabled={loading}
                  className="px-4 py-2.5 rounded-xl text-xs font-medium text-gray-600 dark:text-gray-400 hover:bg-gray-100 dark:hover:bg-gray-800 transition"
                >
                  {t("cancel")}
                </button>
                <button
                  type="submit"
                  disabled={loading || !isFormValid}
                  className="flex items-center space-x-2 px-5 py-2.5 rounded-xl bg-indigo-600 hover:bg-indigo-500 text-white text-xs font-semibold shadow-md shadow-indigo-500/20 transition disabled:opacity-40 disabled:cursor-not-allowed"
                >
                  {loading ? (
                    <Loader2 className="w-4 h-4 animate-spin" />
                  ) : mode === "token" ? (
                    <Key className="w-4 h-4" />
                  ) : (
                    <CheckCircle2 className="w-4 h-4" />
                  )}
                  <span>
                    {mode === "token"
                      ? t("connectWithToken") || "Connect with token"
                      : t("addWithCertificate") || "Add with certificate"}
                  </span>
                </button>
              </div>
            </form>
          )}
        </div>
      </div>
    </div>
  );
}
