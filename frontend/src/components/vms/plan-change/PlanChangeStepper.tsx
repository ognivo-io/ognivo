"use client";

import React from "react";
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
      <ol className="flex items-center justify-between gap-2 text-xs">
        {steps.map((s, idx) => {
          const isCurrent = idx === currentStepIndex;
          const isDone = idx < currentStepIndex;
          return (
            <li key={s.id} className="flex items-center gap-2 flex-1 min-w-0">
              <span
                className={`w-6 h-6 rounded-full flex items-center justify-center text-[11px] font-bold flex-shrink-0 transition ${
                  isCurrent
                    ? "bg-blue-600 text-white shadow-sm shadow-blue-600/30"
                    : isDone
                    ? "bg-emerald-500/15 text-emerald-600 dark:text-emerald-400 border border-emerald-500/30"
                    : "bg-zinc-100 dark:bg-zinc-800 text-zinc-500 dark:text-zinc-400"
                }`}
              >
                {isDone ? "✓" : idx + 1}
              </span>
              <span
                className={`truncate font-semibold ${
                  isCurrent
                    ? "text-zinc-900 dark:text-zinc-100"
                    : isDone
                    ? "text-emerald-600 dark:text-emerald-400"
                    : "text-zinc-400 dark:text-zinc-500"
                }`}
              >
                {s.label}
              </span>
              {idx < steps.length - 1 && (
                <div className="hidden sm:block flex-1 h-px bg-zinc-200 dark:bg-zinc-800 ml-1" />
              )}
            </li>
          );
        })}
      </ol>
    </div>
  );
}
