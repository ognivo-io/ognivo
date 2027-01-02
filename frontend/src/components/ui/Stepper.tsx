"use client";

import React from "react";

export type StepperStepStatus = "done" | "current" | "pending" | "skipped";

export interface StepperStepItem {
  id: string | number;
  label: string;
  status?: StepperStepStatus;
}

interface StepperProps {
  steps: ReadonlyArray<StepperStepItem>;
  currentStepIndex: number;
  variant?: "bar" | "pills";
  onStepClick?: (index: number) => void;
  className?: string;
}

function resolveStatus(
  step: StepperStepItem,
  index: number,
  currentStepIndex: number
): StepperStepStatus {
  if (step.status) {
    return step.status;
  }
  if (index === currentStepIndex) {
    return "current";
  }
  if (index < currentStepIndex) {
    return "done";
  }
  return "pending";
}

/**
 * Shared horizontal step indicator supporting full-width bar and compact pill layouts.
 */
export function Stepper({
  steps,
  currentStepIndex,
  variant = "bar",
  onStepClick,
  className = "",
}: StepperProps) {
  if (variant === "pills") {
    return (
      <ol className={`flex items-center gap-2 text-xs ${className}`}>
        {steps.map((s, idx) => {
          const status = resolveStatus(s, idx, currentStepIndex);
          const isInteractive = Boolean(onStepClick);
          const pillClasses = `flex items-center gap-1.5 px-2.5 py-1 rounded-full font-medium whitespace-nowrap transition-colors ${
            status === "current"
              ? "bg-indigo-600 text-white"
              : status === "done"
                ? "bg-emerald-500/15 text-emerald-700 dark:text-emerald-300"
                : status === "skipped"
                  ? "bg-amber-500/15 text-amber-700 dark:text-amber-300"
                  : "bg-gray-100 dark:bg-gray-800 text-gray-500 dark:text-gray-400"
          } ${isInteractive ? "cursor-pointer hover:opacity-90" : ""}`;

          const content = (
            <>
              <span className="font-mono text-[11px]">
                {status === "done" ? "✓" : status === "skipped" ? "–" : idx + 1}
              </span>
              <span>{s.label}</span>
            </>
          );

          return (
            <React.Fragment key={s.id}>
              <li>
                {isInteractive ? (
                  <button
                    type="button"
                    onClick={() => onStepClick?.(idx)}
                    className={pillClasses}
                    aria-current={status === "current" ? "step" : undefined}
                  >
                    {content}
                  </button>
                ) : (
                  <div
                    className={pillClasses}
                    aria-current={status === "current" ? "step" : undefined}
                  >
                    {content}
                  </div>
                )}
              </li>
              {idx < steps.length - 1 && (
                <li
                  aria-hidden="true"
                  className="w-4 lg:w-6 h-px bg-gray-200 dark:bg-gray-800 shrink-0"
                />
              )}
            </React.Fragment>
          );
        })}
      </ol>
    );
  }

  return (
    <ol className={`flex items-center justify-between gap-2 text-xs ${className}`}>
      {steps.map((s, idx) => {
        const status = resolveStatus(s, idx, currentStepIndex);
        const isInteractive = Boolean(onStepClick);

        const badgeClasses = `w-6 h-6 rounded-full flex items-center justify-center text-[11px] font-bold flex-shrink-0 transition ${
          status === "current"
            ? "bg-blue-600 text-white shadow-sm shadow-blue-600/30"
            : status === "done"
              ? "bg-emerald-500/15 text-emerald-600 dark:text-emerald-400 border border-emerald-500/30"
              : status === "skipped"
                ? "bg-amber-500/15 text-amber-600 dark:text-amber-400 border border-amber-500/30"
                : "bg-zinc-100 dark:bg-zinc-800 text-zinc-500 dark:text-zinc-400"
        }`;

        const labelClasses = `truncate font-semibold ${
          status === "current"
            ? "text-zinc-900 dark:text-zinc-100"
            : status === "done"
              ? "text-emerald-600 dark:text-emerald-400"
              : status === "skipped"
                ? "text-amber-600 dark:text-amber-400"
                : "text-zinc-400 dark:text-zinc-500"
        }`;

        const content = (
          <>
            <span className={badgeClasses}>
              {status === "done" ? "✓" : status === "skipped" ? "–" : idx + 1}
            </span>
            <span className={labelClasses}>{s.label}</span>
          </>
        );

        return (
          <li key={s.id} className="flex items-center gap-2 flex-1 min-w-0">
            {isInteractive ? (
              <button
                type="button"
                onClick={() => onStepClick?.(idx)}
                className="flex items-center gap-2 min-w-0 cursor-pointer hover:opacity-85 transition text-left"
                aria-current={status === "current" ? "step" : undefined}
              >
                {content}
              </button>
            ) : (
              <div
                className="flex items-center gap-2 min-w-0"
                aria-current={status === "current" ? "step" : undefined}
              >
                {content}
              </div>
            )}
            {idx < steps.length - 1 && (
              <div className="hidden sm:block flex-1 h-px bg-zinc-200 dark:bg-zinc-800 ml-1" />
            )}
          </li>
        );
      })}
    </ol>
  );
}
