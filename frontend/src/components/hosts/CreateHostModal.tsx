"use client";

import React, { useState } from "react";
import { X, Server } from "lucide-react";
import { HostNode } from "@/lib/api";
import { Stepper } from "@/components/ui/Stepper";
import { useI18n } from "@/lib/i18n/I18nContext";
import { useModalEscape } from "@/lib/hooks/useModalEscape";
import { HostOnboardingFlow } from "./HostOnboardingFlow";

interface CreateHostModalProps {
  onClose: () => void;
  onSuccess: (newHost: HostNode) => void;
  onHostChanged?: () => void;
}

export function CreateHostModal({ onClose, onSuccess, onHostChanged }: CreateHostModalProps) {
  const { t } = useI18n();
  const [busy, setBusy] = useState(false);

  useModalEscape(onClose, !busy);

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
            <Stepper
              steps={wizardSteps}
              currentStepIndex={0}
              variant="pills"
              className="flex-1 lg:flex-none"
            />
            <button
              type="button"
              onClick={onClose}
              className="hidden lg:inline-flex p-2 rounded-xl text-gray-400 hover:text-gray-600 dark:hover:text-gray-200 hover:bg-gray-100 dark:hover:bg-gray-800 transition"
            >
              <X className="w-5 h-5" />
            </button>
          </div>
        </div>

        <HostOnboardingFlow
          onHostCreated={onSuccess}
          onHostChanged={onHostChanged}
          onCancel={onClose}
          onComplete={onClose}
          onBusyChange={setBusy}
        />
      </div>
    </div>
  );
}
