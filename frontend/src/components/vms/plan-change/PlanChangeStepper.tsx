"use client";

import React from "react";
import { Stepper } from "@/components/ui/Stepper";
import type { ChangePlanStep } from "./planChangeStatus";

interface PlanChangeStepperProps {
  steps: { id: ChangePlanStep; label: string }[];
  currentStepIndex: number;
}

/**
 * Horizontal step indicator for the 4-step plan-change wizard.
 */
export function PlanChangeStepper({ steps, currentStepIndex }: PlanChangeStepperProps) {
  return (
    <div className="px-6 py-3 border-b border-zinc-200 dark:border-zinc-800 bg-white dark:bg-zinc-900">
      <Stepper steps={steps} currentStepIndex={currentStepIndex} variant="bar" />
    </div>
  );
}
