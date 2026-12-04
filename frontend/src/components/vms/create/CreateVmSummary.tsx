"use client";

import React from "react";

export interface CreateVmSummaryProps {
  summary: string;
}

/**
 * Compact footer summary line displayed next to the Launch button.
 */
export function CreateVmSummary({ summary }: CreateVmSummaryProps) {
  if (!summary) return null;

  return (
    <p
      data-testid="create-vm-footer-summary"
      className="text-[11px] text-gray-500 dark:text-gray-400 font-mono truncate min-w-0"
      title={summary}
    >
      {summary}
    </p>
  );
}
