"use client";

import React, { useState } from "react";
import { X, Layers } from "lucide-react";
import { HostNode, ImageItem } from "@/lib/api";
import { useI18n } from "@/lib/i18n/I18nContext";
import { useModalEscape } from "@/lib/hooks/useModalEscape";
import { ImageCatalogForm } from "./ImageCatalogForm";

interface CreateImageModalProps {
  image?: ImageItem | null;
  hosts: HostNode[];
  onClose: () => void;
  onSuccess: () => void;
}

export function CreateImageModal({
  image,
  hosts,
  onClose,
  onSuccess,
}: CreateImageModalProps) {
  const { t } = useI18n();
  const [busy, setBusy] = useState(false);
  const [isEditing, setIsEditing] = useState(Boolean(image));

  useModalEscape(onClose, !busy);

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/60 backdrop-blur-sm animate-in fade-in duration-200">
      <div className="bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-800 rounded-3xl w-full max-w-2xl overflow-hidden shadow-2xl relative transition-colors">
        <div className="flex items-center justify-between px-6 py-4 border-b border-gray-200 dark:border-gray-800">
          <div className="flex items-center space-x-3">
            <div className="p-2 bg-blue-500/10 dark:bg-blue-500/20 text-blue-600 dark:text-blue-400 rounded-xl">
              <Layers className="w-5 h-5" />
            </div>
            <div>
              <h2 className="text-base font-bold text-gray-900 dark:text-white">
                {isEditing ? t("imagesModalEditTitle") : t("imagesModalAddTitle")}
              </h2>
              <p className="text-xs text-gray-500 dark:text-gray-400">
                {t("imagesModalSubtitle")}
              </p>
            </div>
          </div>
          <button
            onClick={onClose}
            className="text-gray-400 hover:text-gray-600 dark:hover:text-gray-200 transition"
          >
            <X className="w-5 h-5" />
          </button>
        </div>

        <ImageCatalogForm
          image={image}
          hosts={hosts}
          onCancel={onClose}
          onBusyChange={setBusy}
          onEditingChange={setIsEditing}
          onSaved={(_saved, hasProfileError) => {
            onSuccess();
            if (!hasProfileError) {
              onClose();
            }
          }}
        />
      </div>
    </div>
  );
}
