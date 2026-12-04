"use client";

import React, { useState } from "react";
import { Loader2, Search } from "lucide-react";
import type { ImageItem } from "@/lib/api";
import { useI18n } from "@/lib/i18n/I18nContext";
import { filterOsImages } from "./createVmHelpers";

export interface ImageSectionProps {
  availableImages: ImageItem[];
  imagesLoading: boolean;
  osImage: string;
  effectiveInstanceType: "virtual-machine" | "container";
  onSelectOsImage: (name: string) => void;
}

/**
 * Always-open OS image selector with inline search filter and no nested scroll container.
 */
export function ImageSection({
  availableImages,
  imagesLoading,
  osImage,
  effectiveInstanceType,
  onSelectOsImage,
}: ImageSectionProps) {
  const { t } = useI18n();
  const [searchQuery, setSearchQuery] = useState("");

  const linuxImages = availableImages.filter((img) => img.os_type === "linux");
  const filteredImages = filterOsImages(availableImages, searchQuery);

  return (
    <div className="space-y-2">
      <div className="flex items-center justify-between gap-2">
        <label className="block text-xs font-medium text-gray-700 dark:text-gray-300">
          {t("osImage")}
        </label>
        {!imagesLoading && linuxImages.length > 4 && (
          <div className="relative w-48">
            <input
              type="text"
              value={searchQuery}
              onChange={(e) => setSearchQuery(e.target.value)}
              placeholder={t("osImageSearchPlaceholder")}
              aria-label={t("osImageSearchPlaceholder")}
              className="w-full bg-gray-50 dark:bg-gray-950 border border-gray-200 dark:border-gray-800 rounded-lg pl-7 pr-2.5 py-1 text-[11px] text-gray-900 dark:text-white placeholder-gray-400 dark:placeholder-gray-600 focus:outline-none focus:border-blue-500 transition"
            />
            <Search className="w-3 h-3 text-gray-400 absolute left-2.5 top-1/2 -translate-y-1/2 pointer-events-none" />
          </div>
        )}
      </div>

      <div className="space-y-2">
        {imagesLoading ? (
          <div className="flex items-center justify-center py-6 text-xs text-gray-400 space-x-2">
            <Loader2 className="w-4 h-4 animate-spin text-blue-500" />
            <span>Loading compatible OS images...</span>
          </div>
        ) : linuxImages.length === 0 ? (
          <div className="p-3 bg-amber-500/10 border border-amber-500/20 rounded-xl text-xs text-amber-600 dark:text-amber-400">
            {effectiveInstanceType === "container"
              ? "No Linux container images available on this compute node."
              : "No approved Linux images available on this compute node."}
          </div>
        ) : filteredImages.length === 0 ? (
          <div className="p-3 bg-gray-50 dark:bg-gray-950/60 border border-gray-200 dark:border-gray-800 rounded-xl text-xs text-gray-500 dark:text-gray-400">
            {t("osImageSearchEmpty")}
          </div>
        ) : (
          <div className="grid grid-cols-1 sm:grid-cols-2 gap-2">
            {filteredImages.map((os) => (
              <label
                key={os.id}
                className={`flex items-center justify-between p-3 rounded-xl border cursor-pointer transition ${
                  osImage === os.name
                    ? "bg-blue-50 dark:bg-blue-600/10 border-blue-500 text-blue-900 dark:text-white"
                    : "bg-gray-50 dark:bg-gray-950/50 border-gray-200 dark:border-gray-800 text-gray-700 dark:text-gray-300 hover:border-gray-300 dark:hover:border-gray-700"
                }`}
              >
                <div className="flex items-center space-x-2.5 min-w-0">
                  <input
                    type="radio"
                    name="osImage"
                    value={os.name}
                    checked={osImage === os.name}
                    onChange={() => onSelectOsImage(os.name)}
                    className="text-blue-600 focus:ring-blue-500 flex-shrink-0"
                  />
                  <div className="min-w-0">
                    <div className="text-xs font-semibold text-gray-900 dark:text-white flex items-center space-x-1.5 min-w-0">
                      <span className="truncate">{os.alias || os.name}</span>
                      <span className="font-mono text-[10px] text-gray-400 font-normal flex-shrink-0">
                        ({os.name})
                      </span>
                    </div>
                    <div className="text-[10px] text-gray-400 font-mono truncate">
                      {os.source}
                    </div>
                  </div>
                </div>
                <span
                  className={`text-[10px] px-2 py-0.5 rounded-full font-bold uppercase tracking-wider flex-shrink-0 ml-2 ${
                    os.os_type === "linux"
                      ? "bg-emerald-500/10 text-emerald-600 dark:text-emerald-400 border border-emerald-500/20"
                      : "bg-sky-500/10 text-sky-600 dark:text-sky-400 border border-sky-500/20"
                  }`}
                >
                  {os.os_type}
                </span>
              </label>
            ))}
          </div>
        )}
      </div>
    </div>
  );
}
