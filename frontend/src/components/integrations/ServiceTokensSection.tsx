"use client";

import React, { useState } from "react";
import { Ban, Edit2, KeyRound, Plus } from "lucide-react";
import { useI18n } from "@/lib/i18n/I18nContext";
import { ConfirmModal } from "@/components/ui/ConfirmModal";
import { RowActions } from "@/components/ui/rowActions/RowActions";
import type { RowAction } from "@/components/ui/rowActions/types";
import { StickyActionsTd, StickyActionsTh } from "@/components/ui/rowActions/StickyActionsCell";
import type {
  CreateServiceTokenPayload,
  ServiceTokenItem,
  UpdateServiceTokenPayload,
} from "@/lib/api/types";
import { ServiceTokenModal } from "./ServiceTokenModal";

interface ServiceTokensSectionProps {
  tokens: ServiceTokenItem[];
  loading: boolean;
  onCreate: (payload: CreateServiceTokenPayload) => Promise<void>;
  onUpdate: (id: number, payload: UpdateServiceTokenPayload) => Promise<void>;
  onRevoke: (id: number) => Promise<void>;
}

export function ServiceTokensSection({
  tokens,
  loading,
  onCreate,
  onUpdate,
  onRevoke,
}: ServiceTokensSectionProps) {
  const { t } = useI18n();
  const [modalOpen, setModalOpen] = useState(false);
  const [editingToken, setEditingToken] = useState<ServiceTokenItem | null>(null);
  const [revokingToken, setRevokingToken] = useState<ServiceTokenItem | null>(null);
  const [isRevoking, setIsRevoking] = useState(false);

  const renderStatusBadge = (status: ServiceTokenItem["status"]) => {
    switch (status) {
      case "active":
        return (
          <span className="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-medium bg-emerald-500/10 text-emerald-600 dark:text-emerald-400 border border-emerald-500/20">
            {t("integrations.tokens.statusActive")}
          </span>
        );
      case "revoked":
        return (
          <span className="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-medium bg-rose-500/10 text-rose-600 dark:text-rose-400 border border-rose-500/20">
            {t("integrations.tokens.statusRevoked")}
          </span>
        );
      case "expired":
        return (
          <span className="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-medium bg-amber-500/10 text-amber-600 dark:text-amber-400 border border-amber-500/20">
            {t("integrations.tokens.statusExpired")}
          </span>
        );
    }
  };

  return (
    <div className="space-y-4">
      <div className="flex items-center justify-end">
        <button
          type="button"
          onClick={() => {
            setEditingToken(null);
            setModalOpen(true);
          }}
          className="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl text-xs font-semibold bg-purple-600 hover:bg-purple-500 text-white shadow-sm transition"
        >
          <Plus className="w-3.5 h-3.5" />
          <span>{t("integrations.tokens.create")}</span>
        </button>
      </div>

      <div className="bg-white dark:bg-[#0e131f] border border-gray-200 dark:border-gray-800 rounded-2xl shadow-sm overflow-hidden">
        <div className="overflow-x-auto">
          <table className="w-full text-left border-collapse text-xs">
            <thead>
              <tr className="border-b border-gray-200 dark:border-gray-800 text-[11px] font-bold uppercase tracking-wider text-gray-500 dark:text-gray-400 bg-gray-50/70 dark:bg-gray-900/40">
                <th className="py-3 pl-4 pr-3">{t("integrations.tokens.name")}</th>
                <th className="px-3 py-3">{t("integrations.tokens.prefix")}</th>
                <th className="px-3 py-3">{t("integrations.tokens.abilities")}</th>
                <th className="px-3 py-3">{t("integrations.tokens.rateLimit")}</th>
                <th className="px-3 py-3">Status</th>
                <th className="px-3 py-3">{t("integrations.tokens.lastUsed")}</th>
                <StickyActionsTh />
              </tr>
            </thead>
            <tbody className="divide-y divide-gray-100 dark:divide-gray-800/70">
              {loading ? (
                <tr>
                  <td colSpan={7} className="py-10 text-center text-gray-400">
                    Loading...
                  </td>
                </tr>
              ) : tokens.length === 0 ? (
                <tr>
                  <td colSpan={7} className="py-10 text-center text-gray-400">
                    <div className="flex flex-col items-center gap-2">
                      <KeyRound className="w-6 h-6 text-gray-400/60" />
                      <span>{t("integrations.tokens.empty")}</span>
                    </div>
                  </td>
                </tr>
              ) : (
                tokens.map((token) => {
                  const actions: RowAction[] = [];
                  if (token.status !== "revoked") {
                    actions.push({
                      id: "edit",
                      label: t("integrations.tokens.edit"),
                      icon: Edit2,
                      severity: "safe",
                      onSelect: () => {
                        setEditingToken(token);
                        setModalOpen(true);
                      },
                    });
                    actions.push({
                      id: "revoke",
                      label: t("integrations.tokens.revoke"),
                      icon: Ban,
                      severity: "critical",
                      onSelect: () => setRevokingToken(token),
                    });
                  }

                  return (
                    <tr key={token.id} className="hover:bg-gray-50/60 dark:hover:bg-gray-900/30 transition">
                      <td className="py-3 pl-4 pr-3">
                        <div className="font-semibold text-gray-900 dark:text-gray-100">{token.name}</div>
                        {token.description && (
                          <div className="text-[11px] text-gray-500 dark:text-gray-400 max-w-xs truncate">
                            {token.description}
                          </div>
                        )}
                      </td>
                      <td className="px-3 py-3 font-mono text-[11px] text-gray-600 dark:text-gray-300">
                        {token.token_prefix ? `${token.token_prefix}...` : "—"}
                      </td>
                      <td className="px-3 py-3">
                        <div className="flex flex-wrap gap-1 max-w-xs">
                          {token.abilities.slice(0, 3).map((ab) => (
                            <span
                              key={ab}
                              className="px-1.5 py-0.5 rounded bg-gray-100 dark:bg-gray-800 font-mono text-[10px] text-gray-700 dark:text-gray-300"
                            >
                              {ab}
                            </span>
                          ))}
                          {token.abilities.length > 3 && (
                            <span className="px-1.5 py-0.5 rounded bg-purple-500/10 text-purple-600 dark:text-purple-400 font-mono text-[10px]">
                              +{token.abilities.length - 3}
                            </span>
                          )}
                        </div>
                      </td>
                      <td className="px-3 py-3 font-mono text-gray-700 dark:text-gray-300">
                        {token.rate_limit_per_minute}/min
                      </td>
                      <td className="px-3 py-3">{renderStatusBadge(token.status)}</td>
                      <td className="px-3 py-3 text-gray-500 dark:text-gray-400">
                        {token.last_used_at
                          ? new Date(token.last_used_at).toLocaleString()
                          : t("integrations.tokens.neverUsed")}
                      </td>
                      <StickyActionsTd>
                        <RowActions actions={actions} />
                      </StickyActionsTd>
                    </tr>
                  );
                })
              )}
            </tbody>
          </table>
        </div>
      </div>

      <ServiceTokenModal
        key={`${modalOpen ? "open" : "closed"}-${editingToken?.id ?? "new"}`}
        isOpen={modalOpen}
        editingToken={editingToken}
        onClose={() => setModalOpen(false)}
        onSubmitCreate={onCreate}
        onSubmitUpdate={onUpdate}
      />

      <ConfirmModal
        isOpen={revokingToken !== null}
        title={t("integrations.tokens.revokeTitle")}
        message={t("integrations.tokens.revokeConfirm")}
        confirmText={t("integrations.tokens.revoke")}
        variant="danger"
        isLoading={isRevoking}
        onClose={() => setRevokingToken(null)}
        onConfirm={async () => {
          if (!revokingToken) return;
          setIsRevoking(true);
          try {
            await onRevoke(revokingToken.id);
            setRevokingToken(null);
          } finally {
            setIsRevoking(false);
          }
        }}
      />
    </div>
  );
}
