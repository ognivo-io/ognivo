import { useCallback, useEffect, useRef, useState } from "react";
import {
  VirtualMachine,
  VpsPlanChange,
  VpsPlanChangePreview,
  VpsPlanChangeTarget,
  vmsApi,
} from "@/lib/api";
import type { TranslateFn } from "./planChangeI18n";
import {
  ChangePlanStep,
  extractPlanChangeApiErrorMessage,
  generatePlanChangeIdempotencyKey,
  isPlanChangePollingActive,
  PLAN_CHANGE_POLL_INTERVAL_MS,
} from "./planChangeStatus";

interface ToastApi {
  success: (msg: string) => void;
  error: (msg: string) => void;
}

interface UsePlanChangeFlowOptions {
  isOpen: boolean;
  vm: VirtualMachine;
  initialPlanChange: VpsPlanChange | null;
  onSuccess?: (planChange: VpsPlanChange) => void;
  onVmUpdated?: (vm: VirtualMachine) => void;
  t: TranslateFn;
  toast: ToastApi;
}

/**
 * Manages state transitions, API calls, and status polling for the plan-change modal.
 */
export function usePlanChangeFlow({
  isOpen,
  vm,
  initialPlanChange,
  onSuccess,
  onVmUpdated,
  t,
  toast,
}: UsePlanChangeFlowOptions) {
  const isCustomVm = !vm.vps_plan;

  const [step, setStep] = useState<ChangePlanStep>(
    initialPlanChange ? "progress" : "select"
  );
  const [targets, setTargets] = useState<VpsPlanChangeTarget[]>([]);
  const [targetsLoading, setTargetsLoading] = useState(false);
  const [targetsError, setTargetsError] = useState<string | null>(null);
  const [selectedPlanId, setSelectedPlanId] = useState<number | null>(null);

  const [customCpuCores, setCustomCpuCores] = useState<number>(vm.cpu_cores);
  const [customRamGb, setCustomRamGb] = useState<number>(
    Math.max(1, Math.round(vm.ram_mb / 1024))
  );
  const [customDiskGb, setCustomDiskGb] = useState<number>(vm.disk_gb);

  const [preview, setPreview] = useState<VpsPlanChangePreview | null>(null);
  const [previewLoading, setPreviewLoading] = useState(false);
  const [previewError, setPreviewError] = useState<string | null>(null);

  const [submitting, setSubmitting] = useState(false);
  const [submitError, setSubmitError] = useState<string | null>(null);

  const [activeChange, setActiveChange] = useState<VpsPlanChange | null>(initialPlanChange);
  const [pollingRefreshing, setPollingRefreshing] = useState(false);
  const [cancelling, setCancelling] = useState(false);

  const idempotencyKeyRef = useRef<string | null>(null);
  const completedNotifiedRef = useRef<string | null>(null);

  const loadTargets = useCallback(
    async (signal?: AbortSignal) => {
      try {
        setTargetsLoading(true);
        setTargetsError(null);
        const list = await vmsApi.getPlanChangeTargets(vm.id, { signal });
        if (signal?.aborted) return;
        setTargets(list);
        const firstEligible = list.find((item) => item.selectable);
        setSelectedPlanId((prev) => {
          if (prev !== null && list.some((item) => item.id === prev && item.selectable)) {
            return prev;
          }
          return firstEligible?.id ?? null;
        });
      } catch (err: unknown) {
        if (signal?.aborted) return;
        setTargetsError(
          extractPlanChangeApiErrorMessage(err, t, t("vpsPlanChangeTargetsError"))
        );
      } finally {
        if (!signal?.aborted) {
          setTargetsLoading(false);
        }
      }
    },
    [vm.id, t]
  );

  // Initialize or reset modal state whenever it opens
  useEffect(() => {
    if (!isOpen) return;

    const controller = new AbortController();
    idempotencyKeyRef.current = null;
    completedNotifiedRef.current = null;

    if (initialPlanChange) {
      queueMicrotask(() => {
        setActiveChange(initialPlanChange);
        setStep("progress");
        setSubmitError(null);
      });
      return () => controller.abort();
    }

    queueMicrotask(() => {
      setActiveChange(null);
      setPreview(null);
      setPreviewError(null);
      setSubmitError(null);
      setCustomCpuCores(vm.cpu_cores);
      setCustomRamGb(Math.max(1, Math.round(vm.ram_mb / 1024)));
      setCustomDiskGb(vm.disk_gb);
      setStep("select");
      if (!isCustomVm) {
        void loadTargets(controller.signal);
      }
    });

    return () => controller.abort();
  }, [isOpen, initialPlanChange, isCustomVm, vm.cpu_cores, vm.ram_mb, vm.disk_gb, loadTargets]);

  const loadPreview = useCallback(
    async (planId: number | null) => {
      try {
        setPreviewLoading(true);
        setPreviewError(null);
        const payload = isCustomVm
          ? {
              custom_resources: {
                cpu_cores: customCpuCores,
                ram_mb: customRamGb * 1024,
                disk_gb: customDiskGb,
              },
            }
          : { vps_plan_id: planId };
        const data = await vmsApi.previewPlanChange(vm.id, payload);
        setPreview(data);
        idempotencyKeyRef.current = null;
        setStep("preview");
      } catch (err: unknown) {
        setPreviewError(
          extractPlanChangeApiErrorMessage(err, t, t("vpsPlanChangePreviewError"))
        );
      } finally {
        setPreviewLoading(false);
      }
    },
    [vm.id, isCustomVm, customCpuCores, customRamGb, customDiskGb, t]
  );

  const handleSubmitPlanChange = async () => {
    if ((!isCustomVm && !selectedPlanId) || submitting) return;
    if (preview && !preview.can_submit) return;

    setSubmitting(true);
    setSubmitError(null);

    if (!idempotencyKeyRef.current) {
      idempotencyKeyRef.current = generatePlanChangeIdempotencyKey();
    }

    try {
      const payload = isCustomVm
        ? {
            custom_resources: {
              cpu_cores: customCpuCores,
              ram_mb: customRamGb * 1024,
              disk_gb: customDiskGb,
            },
          }
        : { vps_plan_id: selectedPlanId };
      const created = await vmsApi.requestPlanChange(
        vm.id,
        payload,
        { idempotencyKey: idempotencyKeyRef.current }
      );
      idempotencyKeyRef.current = null;
      setActiveChange(created);
      setStep("progress");
      toast.success(t("vpsPlanChangeSubmitSuccess"));
      onSuccess?.(created);
    } catch (err: unknown) {
      const message = extractPlanChangeApiErrorMessage(
        err,
        t,
        t("vpsPlanChangeSubmitError")
      );
      setSubmitError(message);
      toast.error(message);
    } finally {
      setSubmitting(false);
    }
  };

  const refreshPlanChangeStatus = useCallback(
    async (publicId: string) => {
      try {
        setPollingRefreshing(true);
        const updated = await vmsApi.getPlanChange(vm.id, publicId);
        setActiveChange(updated);

        if (
          updated.status === "completed" &&
          completedNotifiedRef.current !== updated.public_id
        ) {
          completedNotifiedRef.current = updated.public_id;
          onSuccess?.(updated);
          if (onVmUpdated) {
            onVmUpdated({
              ...vm,
              cpu_cores: updated.new_resources.cpu_cores,
              ram_mb: updated.new_resources.ram_mb,
              disk_gb: updated.new_resources.disk_gb,
              vps_plan: updated.to
                ? {
                    id: updated.to.vps_plan_id,
                    name: updated.to.plan_name ?? vm.vps_plan?.name ?? "",
                    slug: updated.to.plan_slug ?? vm.vps_plan?.slug ?? "",
                    version_id: updated.to.vps_plan_version_id,
                    version: updated.to.version ?? 1,
                    is_current_version: true,
                  }
                : vm.vps_plan,
              network_limits: vm.network_limits
                ? {
                    ...vm.network_limits,
                    download_mbps: updated.new_resources.net_download_mbps,
                    upload_mbps: updated.new_resources.net_upload_mbps,
                  }
                : vm.network_limits,
            });
          }
        }
      } catch (err: unknown) {
        console.error("Failed to poll plan change status:", err);
      } finally {
        setPollingRefreshing(false);
      }
    },
    [vm, onSuccess, onVmUpdated]
  );

  // Poll every 2.5s while the plan-change operation is actively progressing
  useEffect(() => {
    if (!isOpen || step !== "progress" || !activeChange) return;
    if (!isPlanChangePollingActive(activeChange.status)) return;

    const timer = setInterval(() => {
      void refreshPlanChangeStatus(activeChange.public_id);
    }, PLAN_CHANGE_POLL_INTERVAL_MS);

    return () => clearInterval(timer);
  }, [isOpen, step, activeChange, refreshPlanChangeStatus]);

  const handleCancelActiveChange = async () => {
    if (!activeChange || cancelling) return;
    setCancelling(true);
    try {
      const updated = await vmsApi.cancelPlanChange(vm.id, activeChange.public_id);
      setActiveChange(updated);
      toast.success(t("vpsPlanChangeCancelSuccess"));
      onSuccess?.(updated);
    } catch (err: unknown) {
      toast.error(
        extractPlanChangeApiErrorMessage(err, t, t("vpsPlanChangeCancelError"))
      );
    } finally {
      setCancelling(false);
    }
  };

  return {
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
  };
}
