"use client";

import React, { useId } from "react";
import { ChevronDown, ChevronUp } from "lucide-react";

export interface CollapsibleSectionProps {
  title: string;
  subtitle?: string;
  icon?: React.ReactNode;
  summary?: string;
  isOpen: boolean;
  onToggle: () => void;
  hasError?: boolean;
  testId?: string;
  sectionRef?: React.RefObject<HTMLDivElement | null>;
  children: React.ReactNode;
}

/**
 * Accessible collapsible section card with live collapsed summary and error highlighting.
 */
export function CollapsibleSection({
  title,
  subtitle,
  icon,
  summary,
  isOpen,
  onToggle,
  hasError = false,
  testId,
  sectionRef,
  children,
}: CollapsibleSectionProps) {
  const uid = useId();
  const buttonId = `collapsible-btn-${uid}`;
  const contentId = `collapsible-content-${uid}`;

  return (
    <div
      ref={sectionRef}
      data-testid={testId}
      className={`rounded-2xl border transition-colors ${
        hasError
          ? "border-red-500 dark:border-red-500 ring-1 ring-red-500/30 bg-red-500/5"
          : "border-gray-200 dark:border-gray-800 bg-gray-50/60 dark:bg-gray-950/40"
      }`}
    >
      <button
        type="button"
        id={buttonId}
        aria-expanded={isOpen}
        aria-controls={contentId}
        onClick={onToggle}
        className="w-full px-4 py-3 flex items-center justify-between gap-3 text-left rounded-2xl focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 transition"
      >
        <div className="flex items-center space-x-2.5 min-w-0">
          {icon && <span className="flex-shrink-0">{icon}</span>}
          <div className="min-w-0">
            <div className="text-xs font-semibold text-gray-900 dark:text-white truncate">
              {title}
            </div>
            {isOpen && subtitle && (
              <div className="text-[11px] text-gray-500 dark:text-gray-400 truncate">
                {subtitle}
              </div>
            )}
          </div>
        </div>

        <div className="flex items-center space-x-2 flex-shrink-0 min-w-0 max-w-[60%]">
          {!isOpen && summary && (
            <span className="text-[11px] text-gray-500 dark:text-gray-400 truncate">
              {summary}
            </span>
          )}
          {isOpen ? (
            <ChevronUp className="w-4 h-4 text-gray-400 flex-shrink-0" />
          ) : (
            <ChevronDown className="w-4 h-4 text-gray-400 flex-shrink-0" />
          )}
        </div>
      </button>

      {isOpen && (
        <div
          id={contentId}
          role="region"
          aria-labelledby={buttonId}
          className="px-4 pb-4 pt-3 space-y-4 border-t border-gray-200/70 dark:border-gray-800/70"
        >
          {children}
        </div>
      )}
    </div>
  );
}
