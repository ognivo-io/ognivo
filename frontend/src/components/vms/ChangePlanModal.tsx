"use client";

import React from "react";
import { Package, X } from "lucide-react";
import type { VirtualMachine, VpsPlanChange } from "@/lib/api";
import { useI18n } from "@/lib/i18n/I18nContext";
import { useToast } from "@/lib/toast/ToastContext";
import { useModalEscape } from "@/lib/hooks/useModalEscape";
import type { ChangePlanStep } from "./plan-change/planChangeStatus";
import { usePlanChangeFlow } from "./plan-change/usePlanChangeFlow";
import { PlanChangeStepper } from "./plan-change/PlanChangeStepper";
import { PlanSelectStep } from "./plan-change/PlanSelectStep";
import { CustomResourcesSelectStep } from "./plan-change/CustomResourcesSelectStep";
import { PlanPreviewStep } from "./plan-change/PlanPreviewStep";
import { PlanConfirmStep } from "./plan-change/PlanConfirmStep";
import { PlanProgressStep } from "./plan-change/PlanProgressStep";
import { PlanChangeFooter } from "./plan-change/PlanChangeFooter";

export * from "./plan-change/planChangeI18n";
export * from "./plan-change/planChangeStatus";

export interface ChangePlanModalProps {
  isOpen: boolean;
  onClose: () => void;
  vm: VirtualMachine;
  initialPlanChange?: VpsPlanChange | null;
  onSuccess?: (planChange: VpsPlanChange) => void;
  onVmUpdated?: (vm: VirtualMachine) => void;
}

/**
 * 4-step modal wizard for previewing, confirming, and tracking VM plan changes.
 */
export function ChangePlanModal({
  isOpen,
  onClose,
  vm,
  initialPlanChange = null,
  onSuccess,
  onVmUpdated,
}: ChangePlanModalProps) {
  const { t } = useI18n();
  const { toast } = useToast();

  const {
    isCustomVm,
    step,
    setStep,
    targets,
    targetsLoading,
    targetsError,
    selectedPlanId,
    setSelectedPlanId,
    customCpuCores,
    setCustomCpuCores,
    customRamGb,
    setCustomRamGb,
    customDiskGb,
    setCustomDiskGb,
    preview,
    previewLoading,
    previewError,
    setPreviewError,
    submitting,
    submitError,
    setSubmitError,
    activeChange,
    pollingRefreshing,
    cancelling,
    loadTargets,
    loadPreview,
    handleSubmitPlanChange,
    refreshPlanChangeStatus,
    handleCancelActiveChange,
  } = usePlanChangeFlow({
    isOpen,
    vm,
    initialPlanChange,
    onSuccess,
    onVmUpdated,
    t,
    toast,
  });

  useModalEscape(onClose, isOpen && !submitting && !cancelling);

  if (!isOpen) return null;

  const steps: { id: ChangePlanStep; label: string }[] = [
    { id: "select", label: t("vpsPlanChangeStepSelect") },
    { id: "preview", label: t("vpsPlanChangeStepPreview") },
    { id: "confirm", label: t("vpsPlanChangeStepConfirm") },
    { id: "progress", label: t("vpsPlanChangeStepProgress") },
  ];
  const currentStepIndex = steps.findIndex((s) => s.id === step);

  return (
    <div
      className="fixed inset-0 z-[70] flex items-center justify-center p-4 bg-black/60 backdrop-blur-sm animate-fadeIn"
      onClick={(e) => {
        if (e.target === e.currentTarget && !submitting && !cancelling) {
          onClose();
        }
      }}
    >
      <div className="relative w-full max-w-3xl max-h-[90vh] flex flex-col bg-white dark:bg-zinc-900 border border-zinc-200 dark:border-zinc-800 rounded-3xl shadow-2xl overflow-hidden">
        {/* Header */}
        <div className="px-6 py-4 border-b border-zinc-200 dark:border-zinc-800 bg-zinc-50/70 dark:bg-zinc-800/40 flex items-center justify-between gap-4">
          <div className="flex items-center gap-3 min-w-0">
            <div className="p-2.5 rounded-xl bg-blue-500/10 text-blue-600 dark:text-blue-400 border border-blue-500/20">
              <Package className="w-5 h-5" />
            </div>
            <div className="min-w-0">
              <h3 className="text-base font-bold text-zinc-900 dark:text-zinc-100 truncate">
                {isCustomVm
                  ? t("vpsPlanChangeResourcesModalTitle")
                  : t("vpsPlanChangeModalTitle")}
              </h3>
              <p className="text-xs text-zinc-500 dark:text-zinc-400 font-mono truncate">
                {vm.name}
                {vm.vps_plan
                  ? ` • ${vm.vps_plan.name} (${t("vpsPlanVersionLabel", {
                      version: vm.vps_plan.version,
                    })})`
                  : ` • ${t("vpsPlanChangeNoPlanAssigned")}`}
              </p>
            </div>
          </div>

          <button
            type="button"
            onClick={onClose}
            disabled={submitting || cancelling}
            aria-label={t("vpsPlanClose")}
            className="p-1.5 rounded-xl text-zinc-400 hover:text-zinc-700 dark:hover:text-zinc-200 hover:bg-zinc-100 dark:hover:bg-zinc-800 transition disabled:opacity-40"
          >
            <X className="w-5 h-5" />
          </button>
        </div>

        <PlanChangeStepper steps={steps} currentStepIndex={currentStepIndex} />

        {/* Body */}
        <div className="flex-1 overflow-y-auto p-6 space-y-5">
          {step === "select" && isCustomVm && (
            <CustomResourcesSelectStep
              vm={vm}
              cpuCores={customCpuCores}
              ramGb={customRamGb}
              diskGb={customDiskGb}
              previewError={previewError}
              onCpuCoresChange={(val) => {
                setCustomCpuCores(val);
                setPreviewError(null);
              }}
              onRamGbChange={(val) => {
                setCustomRamGb(val);
                setPreviewError(null);
              }}
              onDiskGbChange={(val) => {
                setCustomDiskGb(val);
                setPreviewError(null);
              }}
              t={t}
            />
          )}

          {step === "select" && !isCustomVm && (
            <PlanSelectStep
              vm={vm}
              targets={targets}
              targetsLoading={targetsLoading}
              targetsError={targetsError}
              selectedPlanId={selectedPlanId}
              previewError={previewError}
              onSelectPlan={(planId) => {
                setSelectedPlanId(planId);
                setPreviewError(null);
              }}
              onRetryTargets={() => void loadTargets()}
              t={t}
            />
          )}

          {step === "preview" && preview && (
            <PlanPreviewStep vm={vm} preview={preview} t={t} />
          )}

          {step === "confirm" && preview && (
            <PlanConfirmStep preview={preview} submitError={submitError} t={t} />
          )}

          {step === "progress" && activeChange && (
            <PlanProgressStep
              activeChange={activeChange}
              pollingRefreshing={pollingRefreshing}
              onRefreshStatus={(publicId) => void refreshPlanChangeStatus(publicId)}
              t={t}
            />
          )}
        </div>

        <PlanChangeFooter
          step={step}
          canProceedFromSelect={
            isCustomVm
              ? customCpuCores >= 1 && customRamGb >= 1 && customDiskGb >= vm.disk_gb
              : selectedPlanId !== null
          }
          preview={preview}
          previewLoading={previewLoading}
          targetsLoading={targetsLoading}
          submitting={submitting}
          cancelling={cancelling}
          activeChange={activeChange}
          onClose={onClose}
          onBackToSelect={() => setStep("select")}
          onBackToPreview={() => setStep("preview")}
          onNextFromSelect={() => void loadPreview(selectedPlanId)}
          onNextFromPreview={() => {
            setSubmitError(null);
            setStep("confirm");
          }}
          onSubmit={() => void handleSubmitPlanChange()}
          onCancelActive={() => void handleCancelActiveChange()}
          t={t}
        />
      </div>
    </div>
  );
}
