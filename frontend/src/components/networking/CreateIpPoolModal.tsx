"use client";

import React, { useState } from "react";
import { X, Network } from "lucide-react";
import { IpPool } from "@/lib/api";
import { useI18n } from "@/lib/i18n/I18nContext";
import { useModalEscape } from "@/lib/hooks/useModalEscape";
import { CreateIpPoolForm } from "./CreateIpPoolForm";

interface CreateIpPoolModalProps {
  onClose: () => void;
  onSuccess: (newPool: IpPool) => void;
}

export function CreateIpPoolModal({ onClose, onSuccess }: CreateIpPoolModalProps) {
  const { t } = useI18n();
  const [submitting, setSubmitting] = useState(false);

  useModalEscape(onClose, !submitting);

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/60 backdrop-blur-sm animate-fadeIn">
      <div className="relative w-full max-w-4xl bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-800 rounded-3xl shadow-2xl flex flex-col overflow-hidden max-h-[92vh] transition-colors">
        <div className="flex-shrink-0 flex items-center justify-between px-6 py-4 border-b border-gray-100 dark:border-gray-800">
          <div className="flex items-center space-x-3">
            <div className="p-2 rounded-2xl bg-teal-500/10 text-teal-600 dark:text-teal-400">
              <Network className="w-5 h-5" />
            </div>
            <div>
              <h2 className="text-lg font-bold text-gray-900 dark:text-white tracking-tight">
                {t("addPool")}
              </h2>
              <p className="text-xs text-gray-500 dark:text-gray-400">
                {t("createPoolSubtitle")}
              </p>
            </div>
          </div>
          <button
            type="button"
            onClick={onClose}
            className="p-2 rounded-xl text-gray-400 hover:text-gray-600 dark:hover:text-gray-200 hover:bg-gray-100 dark:hover:bg-gray-800 transition"
          >
            <X className="w-5 h-5" />
          </button>
        </div>

        <div className="flex-1 min-h-0 overflow-y-auto px-6 py-5">
          <CreateIpPoolForm
            onSuccess={(pool) => {
              onSuccess(pool);
              onClose();
            }}
            onCancel={onClose}
            onSubmittingChange={setSubmitting}
          />
        </div>
      </div>
    </div>
  );
}
