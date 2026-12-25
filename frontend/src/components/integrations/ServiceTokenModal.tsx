"use client";

import React, { useState } from "react";
import { Loader2, Sparkles, X } from "lucide-react";
import { useI18n } from "@/lib/i18n/I18nContext";
import type {
  CreateServiceTokenPayload,
  ServiceTokenItem,
  UpdateServiceTokenPayload,
} from "@/lib/api/types";

const ABILITY_GROUPS: Array<{ label: string; scopes: string[] }> = [
  {
    label: "Catalog & Infrastructure",
    scopes: ["plans:read", "images:read", "hosts:read", "ips:read"],
  },
  {
    label: "Tenant Accounts",
    scopes: ["users:read", "users:write"],
  },
  {
    label: "Virtual Machines",
    scopes: ["vms:read", "vms:provision", "vms:lifecycle", "vms:plan_change", "vms:access"],
  },
  {
    label: "Snapshots & Telemetry",
    scopes: ["snapshots:read", "snapshots:write", "metrics:read"],
  },
  {
    label: "Storage Volumes",
    scopes: ["volumes:read", "volumes:write"],
  },
];

const BILLING_PRESET_SCOPES = ABILITY_GROUPS.flatMap((g) => g.scopes);

interface ServiceTokenModalProps {
  isOpen: boolean;
  editingToken: ServiceTokenItem | null;
  onClose: () => void;
  onSubmitCreate: (payload: CreateServiceTokenPayload) => Promise<void>;
  onSubmitUpdate: (id: number, payload: UpdateServiceTokenPayload) => Promise<void>;
}

export function ServiceTokenModal({
  isOpen,
  editingToken,
  onClose,
  onSubmitCreate,
  onSubmitUpdate,
}: ServiceTokenModalProps) {
  const { t } = useI18n();
  const [name, setName] = useState(() => editingToken?.name ?? "");
  const [description, setDescription] = useState(() => editingToken?.description ?? "");
  const [abilities, setAbilities] = useState<string[]>(
    () => editingToken?.abilities ?? ["plans:read", "vms:read"]
  );
  const [rateLimit, setRateLimit] = useState(() => editingToken?.rate_limit_per_minute || 60);
  const [expiresAt, setExpiresAt] = useState(
    () => (editingToken?.expires_at ? editingToken.expires_at.slice(0, 10) : "")
  );
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);

  if (!isOpen) {
    return null;
  }

  const toggleAbility = (scope: string) => {
    setAbilities((prev) =>
      prev.includes(scope) ? prev.filter((item) => item !== scope) : [...prev, scope]
    );
  };

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    if (abilities.length === 0) {
      setError("Select at least one ability scope.");
      return;
    }

    setSaving(true);
    setError(null);
    try {
      const normalizedExpires = expiresAt ? `${expiresAt}T23:59:59Z` : null;
      if (editingToken) {
        await onSubmitUpdate(editingToken.id, {
          name: name.trim(),
          description: description.trim() || null,
          abilities,
          rate_limit_per_minute: rateLimit,
          expires_at: normalizedExpires,
        });
      } else {
        await onSubmitCreate({
          name: name.trim(),
          description: description.trim() || null,
          abilities,
          rate_limit_per_minute: rateLimit,
          expires_at: normalizedExpires,
        });
      }
      onClose();
    } catch (err) {
      setError(err instanceof Error ? err.message : "Failed to save service token.");
    } finally {
      setSaving(false);
    }
  };

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/60 backdrop-blur-sm p-4">
      <div className="w-full max-w-2xl bg-white dark:bg-[#0e131f] border border-gray-200 dark:border-gray-800 rounded-2xl shadow-2xl overflow-hidden max-h-[90vh] flex flex-col">
        <div className="flex items-center justify-between px-5 py-4 border-b border-gray-200 dark:border-gray-800">
          <h3 className="text-sm font-bold text-gray-900 dark:text-gray-100">
            {editingToken ? t("integrations.tokens.edit") : t("integrations.tokens.create")}
          </h3>
          <button
            type="button"
            onClick={onClose}
            className="p-1.5 rounded-lg text-gray-400 hover:text-gray-600 dark:hover:text-gray-200 hover:bg-gray-100 dark:hover:bg-gray-800 transition"
          >
            <X className="w-4 h-4" />
          </button>
        </div>

        <form onSubmit={handleSubmit} className="p-5 space-y-4 overflow-y-auto">
          {error && (
            <div className="p-3 rounded-xl bg-rose-500/10 border border-rose-500/20 text-xs text-rose-600 dark:text-rose-400">
              {error}
            </div>
          )}

          <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div>
              <label className="block text-xs font-semibold text-gray-700 dark:text-gray-300 mb-1">
                {t("integrations.tokens.name")}
              </label>
              <input
                type="text"
                required
                maxLength={100}
                value={name}
                onChange={(e) => setName(e.target.value)}
                placeholder={t("integrations.tokens.namePlaceholder")}
                className="w-full px-3 py-2 rounded-xl bg-gray-50 dark:bg-gray-900/60 border border-gray-200 dark:border-gray-700 text-xs text-gray-900 dark:text-gray-100"
              />
            </div>

            <div>
              <label className="block text-xs font-semibold text-gray-700 dark:text-gray-300 mb-1">
                {t("integrations.tokens.rateLimit")}
              </label>
              <input
                type="number"
                min={10}
                max={6000}
                required
                value={rateLimit}
                onChange={(e) => setRateLimit(Number(e.target.value) || 60)}
                className="w-full px-3 py-2 rounded-xl bg-gray-50 dark:bg-gray-900/60 border border-gray-200 dark:border-gray-700 text-xs text-gray-900 dark:text-gray-100"
              />
            </div>
          </div>

          <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div>
              <label className="block text-xs font-semibold text-gray-700 dark:text-gray-300 mb-1">
                {t("integrations.tokens.description")}
              </label>
              <input
                type="text"
                maxLength={500}
                value={description}
                onChange={(e) => setDescription(e.target.value)}
                placeholder={t("integrations.tokens.descriptionPlaceholder")}
                className="w-full px-3 py-2 rounded-xl bg-gray-50 dark:bg-gray-900/60 border border-gray-200 dark:border-gray-700 text-xs text-gray-900 dark:text-gray-100"
              />
            </div>

            <div>
              <label className="block text-xs font-semibold text-gray-700 dark:text-gray-300 mb-1">
                {t("integrations.tokens.expiresAt")}
              </label>
              <input
                type="date"
                value={expiresAt}
                onChange={(e) => setExpiresAt(e.target.value)}
                className="w-full px-3 py-2 rounded-xl bg-gray-50 dark:bg-gray-900/60 border border-gray-200 dark:border-gray-700 text-xs text-gray-900 dark:text-gray-100"
              />
            </div>
          </div>

          <div>
            <div className="flex items-center justify-between mb-2">
              <label className="block text-xs font-semibold text-gray-700 dark:text-gray-300">
                {t("integrations.tokens.abilities")}
              </label>
              <button
                type="button"
                onClick={() => setAbilities(BILLING_PRESET_SCOPES)}
                className="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg text-[11px] font-semibold bg-purple-500/10 text-purple-600 dark:text-purple-400 hover:bg-purple-500/20 transition"
              >
                <Sparkles className="w-3 h-3" />
                <span>{t("integrations.tokens.billingPreset")}</span>
              </button>
            </div>

            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
              {ABILITY_GROUPS.map((group) => (
                <div
                  key={group.label}
                  className="p-3 rounded-xl bg-gray-50 dark:bg-gray-900/50 border border-gray-200 dark:border-gray-800 space-y-2"
                >
                  <div className="text-[11px] font-bold uppercase tracking-wider text-gray-500 dark:text-gray-400">
                    {group.label}
                  </div>
                  <div className="space-y-1.5">
                    {group.scopes.map((scope) => (
                      <label
                        key={scope}
                        className="flex items-center gap-2 text-xs text-gray-800 dark:text-gray-200 cursor-pointer"
                      >
                        <input
                          type="checkbox"
                          checked={abilities.includes(scope)}
                          onChange={() => toggleAbility(scope)}
                          className="rounded border-gray-300 dark:border-gray-700 text-purple-600 focus:ring-purple-500"
                        />
                        <span className="font-mono text-[11px]">{scope}</span>
                      </label>
                    ))}
                  </div>
                </div>
              ))}
            </div>
          </div>

          <div className="flex items-center justify-end gap-2 pt-3 border-t border-gray-200 dark:border-gray-800">
            <button
              type="button"
              onClick={onClose}
              className="px-4 py-2 rounded-xl text-xs font-semibold text-gray-600 dark:text-gray-300 hover:bg-gray-100 dark:hover:bg-gray-800 transition"
            >
              {t("cancel")}
            </button>
            <button
              type="submit"
              disabled={saving}
              className="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl text-xs font-semibold bg-purple-600 hover:bg-purple-500 disabled:opacity-50 text-white shadow-sm transition"
            >
              {saving && <Loader2 className="w-3.5 h-3.5 animate-spin" />}
              <span>{t("save")}</span>
            </button>
          </div>
        </form>
      </div>
    </div>
  );
}
