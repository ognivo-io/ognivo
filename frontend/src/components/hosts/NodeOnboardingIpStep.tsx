"use client";

import React, { useId, useRef, useState } from "react";
import { ArrowRight, CheckCircle2, Loader2, Network, Plus } from "lucide-react";
import type { HostNode, IpPool } from "@/lib/api";
import { useI18n } from "@/lib/i18n/I18nContext";
import { formatPlanRam } from "@/components/plans/VpsPlanCard";
import { CreateIpPoolForm } from "@/components/networking/CreateIpPoolForm";

export interface NodeOnboardingIpStepProps {
  host: HostNode;
  addedPools: IpPool[];
  onPoolAdded: (pool: IpPool) => void;
  onContinue: () => void;
  onSkip: () => void;
}

/**
 * Wizard Step 2: Configure one or more IP pools locked to the newly onboarded compute node.
 */
export function NodeOnboardingIpStep({
  host,
  addedPools,
  onPoolAdded,
  onContinue,
  onSkip,
}: NodeOnboardingIpStepProps) {
  const { t } = useI18n();
  const formId = useId();
  const [submitting, setSubmitting] = useState(false);
  const [hasDraft, setHasDraft] = useState(false);
  const continueAfterSaveRef = useRef(true);

  const usableCpu = host.capacity?.cpu?.usable ?? host.total_cpu_cores;
  const usableRamMb = host.capacity?.ram?.usable ?? host.total_ram_mb;
  const storagePoolsCount = host.storage_pools_count ?? 0;

  const handlePoolSaved = (pool: IpPool) => {
    const shouldContinue = continueAfterSaveRef.current;
    continueAfterSaveRef.current = true;
    onPoolAdded(pool);
    if (shouldContinue) {
      onContinue();
    }
  };

  return (
    <div className="space-y-3">
      <div className="flex flex-wrap items-center justify-between gap-2 px-4 py-2.5 rounded-2xl bg-emerald-500/10 border border-emerald-500/25 text-xs text-emerald-800 dark:text-emerald-300">
        <div className="flex flex-wrap items-center gap-x-3 gap-y-1">
          <span className="inline-flex items-center space-x-1.5 font-semibold">
            <CheckCircle2 className="w-4 h-4 shrink-0" />
            <span>{t("wizardConnectedSummary", { name: host.name })}</span>
          </span>
          <span className="font-mono text-[11px] opacity-90">
            {usableCpu} vCPU · {formatPlanRam(usableRamMb)} RAM
            {host.server_version ? ` · ${host.driver} ${host.server_version}` : ""}
            {` · ${t("wizardPoolsDiscovered", { count: storagePoolsCount })}`}
          </span>
        </div>
        {addedPools.length > 0 && (
          <div className="flex flex-wrap items-center gap-1.5">
            {addedPools.map((pool) => (
              <span
                key={pool.id}
                className="inline-flex items-center space-x-1 px-2.5 py-0.5 rounded-full bg-teal-500/15 border border-teal-500/30 text-teal-800 dark:text-teal-200 text-[11px] font-mono"
              >
                <Network className="w-3 h-3" />
                <span>
                  {pool.name} ({pool.cidr})
                </span>
              </span>
            ))}
          </div>
        )}
      </div>

      <CreateIpPoolForm
        formId={formId}
        hideFooter
        lockedHost={{ id: host.id, name: host.name, region: host.region }}
        resetOnSuccess
        onSuccess={handlePoolSaved}
        onSubmittingChange={setSubmitting}
        onDraftStateChange={setHasDraft}
      />

      <div className="flex flex-wrap items-center justify-between gap-2 pt-3 border-t border-gray-100 dark:border-gray-800">
        <div>
          {(hasDraft || addedPools.length === 0) && (
            <button
              type="button"
              onClick={onSkip}
              disabled={submitting}
              className="px-4 py-2.5 rounded-xl text-xs font-medium text-gray-600 dark:text-gray-400 hover:bg-gray-100 dark:hover:bg-gray-800 transition disabled:opacity-50"
            >
              {t("wizardSkipForNow")}
            </button>
          )}
        </div>

        <div className="flex flex-wrap items-center gap-2">
          {hasDraft ? (
            <>
              <button
                type="submit"
                form={formId}
                disabled={submitting}
                onClick={() => {
                  continueAfterSaveRef.current = false;
                }}
                className="inline-flex items-center space-x-1.5 px-4 py-2.5 rounded-xl border border-teal-300 dark:border-teal-700 bg-teal-50 dark:bg-teal-950/30 hover:bg-teal-100 dark:hover:bg-teal-900/40 text-teal-800 dark:text-teal-200 text-xs font-semibold transition disabled:opacity-50"
              >
                <Plus className="w-3.5 h-3.5" />
                <span>{t("wizardSaveAndAddAnother")}</span>
              </button>
              <button
                type="submit"
                form={formId}
                disabled={submitting}
                onClick={() => {
                  continueAfterSaveRef.current = true;
                }}
                className="inline-flex items-center space-x-2 px-5 py-2.5 rounded-xl bg-indigo-600 hover:bg-indigo-500 text-white text-xs font-semibold shadow-md shadow-indigo-500/20 transition disabled:opacity-50"
              >
                {submitting ? (
                  <Loader2 className="w-4 h-4 animate-spin" />
                ) : (
                  <ArrowRight className="w-4 h-4" />
                )}
                <span>{t("wizardSaveAndContinue")}</span>
              </button>
            </>
          ) : addedPools.length > 0 ? (
            <button
              type="button"
              onClick={onContinue}
              disabled={submitting}
              className="inline-flex items-center space-x-2 px-5 py-2.5 rounded-xl bg-indigo-600 hover:bg-indigo-500 text-white text-xs font-semibold shadow-md shadow-indigo-500/20 transition disabled:opacity-50"
            >
              <span>{t("wizardContinueToPools")}</span>
              <ArrowRight className="w-4 h-4" />
            </button>
          ) : (
            <button
              type="button"
              disabled
              className="inline-flex items-center space-x-2 px-5 py-2.5 rounded-xl bg-indigo-600 text-white text-xs font-semibold opacity-40 cursor-not-allowed"
            >
              <span>{t("wizardSaveAndContinue")}</span>
              <ArrowRight className="w-4 h-4" />
            </button>
          )}
        </div>
      </div>
    </div>
  );
}
