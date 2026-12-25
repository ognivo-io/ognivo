"use client";

import React from "react";
import { Globe } from "lucide-react";
import type { HostNode } from "@/lib/api";
import { useI18n } from "@/lib/i18n/I18nContext";
import { hostFitsMinimum } from "./createVmHelpers";

export interface BasicsSectionProps {
  name: string;
  onNameChange: (nextName: string) => void;
  isNameDuplicate: boolean;
  hosts: HostNode[];
  selectedHostId: number | null;
  hostHasFreeMap: Record<number, boolean>;
  onSelectHost: (hostId: number | null) => void;
}

/**
 * Always-open Basics section for instance name and target compute node selection.
 */
export function BasicsSection({
  name,
  onNameChange,
  isNameDuplicate,
  hosts,
  selectedHostId,
  hostHasFreeMap,
  onSelectHost,
}: BasicsSectionProps) {
  const { t } = useI18n();

  return (
    <div className="grid grid-cols-1 sm:grid-cols-2 gap-4 items-start">
      {/* Instance Name */}
      <div>
        <label className="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1.5">
          {t("instanceName")}
        </label>
        <input
          type="text"
          required
          value={name}
          onChange={(e) =>
            onNameChange(e.target.value.toLowerCase().replace(/[^a-z0-9-]/g, ""))
          }
          placeholder="e.g. app-web-01"
          className={`w-full bg-gray-50 dark:bg-gray-950 border rounded-xl px-3.5 py-2 text-sm text-gray-900 dark:text-white placeholder-gray-400 dark:placeholder-gray-600 focus:outline-none focus:ring-1 font-mono transition ${
            isNameDuplicate
              ? "border-red-500 focus:border-red-500 focus:ring-red-500"
              : "border-gray-200 dark:border-gray-800 focus:border-blue-500 focus:ring-blue-500"
          }`}
        />
        {isNameDuplicate ? (
          <p className="text-[11px] text-red-500 font-medium mt-1">
            {t("duplicateVmName") ||
              "You already have an instance with this name on this compute node."}
          </p>
        ) : (
          <p className="text-[11px] text-gray-500 dark:text-gray-400 mt-1">
            {t("nameHelper")}
          </p>
        )}
      </div>

      {/* Target Compute Node */}
      {hosts.length > 0 && (
        <div>
          <label className="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1.5 flex items-center space-x-1.5">
            <Globe className="w-3.5 h-3.5 text-blue-500" />
            <span>{t("hostNode")}</span>
          </label>
          <select
            value={selectedHostId ?? ""}
            onChange={(e) => {
              const nextId = e.target.value ? Number(e.target.value) : null;
              onSelectHost(nextId);
            }}
            className="w-full bg-gray-50 dark:bg-gray-950 border border-gray-200 dark:border-gray-800 rounded-xl px-3.5 py-2.5 text-xs text-gray-900 dark:text-white focus:outline-none focus:border-blue-500 focus:ring-1 focus:ring-blue-500 font-mono transition"
          >
            <option value="">Auto-select (Recommended)</option>
            {hosts.map((h) => {
              const hasFree = hostHasFreeMap[h.id] ?? false;
              const isExhausted = !hasFree;
              const noCapacity =
                h.max_instance !== undefined && !hostFitsMinimum(h);
              return (
                <option
                  key={h.id}
                  value={h.id}
                  disabled={isExhausted || noCapacity}
                >
                  {h.name}
                  {h.region ? ` (${h.region})` : ""}
                  {isExhausted ? " (Exhausted)" : ""}
                  {noCapacity ? ` ${t("noCapacityBadge")}` : ""}
                </option>
              );
            })}
          </select>
        </div>
      )}
    </div>
  );
}
