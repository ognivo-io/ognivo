"use client";

import React, { useCallback, useEffect, useState } from "react";
import { KeyRound, Plug, Webhook } from "lucide-react";
import { api } from "@/lib/api";
import type {
  CreateServiceTokenPayload,
  CreateWebhookEndpointPayload,
  ServiceTokenItem,
  UpdateServiceTokenPayload,
  UpdateWebhookEndpointPayload,
  WebhookEndpointItem,
} from "@/lib/api/types";
import { useI18n } from "@/lib/i18n/I18nContext";
import { ServiceTokensSection } from "./ServiceTokensSection";
import { WebhooksSection } from "./WebhooksSection";
import { OneTimeSecretRevealModal } from "./OneTimeSecretRevealModal";

export function IntegrationsTab() {
  const { t } = useI18n();
  const [activeSubTab, setActiveSubTab] = useState<"tokens" | "webhooks">("tokens");
  const [tokens, setTokens] = useState<ServiceTokenItem[]>([]);
  const [endpoints, setEndpoints] = useState<WebhookEndpointItem[]>([]);
  const [loading, setLoading] = useState(true);
  const [revealedSecret, setRevealedSecret] = useState<{ value: string; label?: string } | null>(null);

  const loadData = useCallback(async () => {
    setLoading(true);
    try {
      const [tokenRes, webhookRes] = await Promise.all([
        api.getServiceTokens(),
        api.getWebhookEndpoints(),
      ]);
      setTokens(tokenRes.data);
      setEndpoints(webhookRes.data);
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    let cancelled = false;
    void Promise.all([api.getServiceTokens(), api.getWebhookEndpoints()]).then(
      ([tokenRes, webhookRes]) => {
        if (cancelled) return;
        setTokens(tokenRes.data);
        setEndpoints(webhookRes.data);
        setLoading(false);
      },
      () => {
        if (!cancelled) setLoading(false);
      }
    );

    return () => {
      cancelled = true;
    };
  }, []);

  const handleCreateToken = async (payload: CreateServiceTokenPayload) => {
    const res = await api.createServiceToken(payload);
    setRevealedSecret({ value: res.plain_text_token, label: res.token.name });
    await loadData();
  };

  const handleUpdateToken = async (id: number, payload: UpdateServiceTokenPayload) => {
    await api.updateServiceToken(id, payload);
    await loadData();
  };

  const handleRevokeToken = async (id: number) => {
    await api.revokeServiceToken(id);
    await loadData();
  };

  const handleCreateWebhook = async (payload: CreateWebhookEndpointPayload) => {
    const res = await api.createWebhookEndpoint(payload);
    setRevealedSecret({ value: res.secret, label: res.data.name || res.data.url });
    await loadData();
  };

  const handleUpdateWebhook = async (id: number, payload: UpdateWebhookEndpointPayload) => {
    await api.updateWebhookEndpoint(id, payload);
    await loadData();
  };

  const handleDeleteWebhook = async (id: number) => {
    await api.deleteWebhookEndpoint(id);
    await loadData();
  };

  const handleRotateWebhookSecret = async (id: number) => {
    const res = await api.rotateWebhookSecret(id);
    setRevealedSecret({ value: res.secret, label: res.data.name || res.data.url });
  };

  const handleTestPing = async (id: number) => {
    await api.testWebhookEndpoint(id);
  };

  return (
    <div className="space-y-6">
      <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div className="flex items-start gap-3">
          <div className="p-2.5 rounded-2xl bg-purple-500/10 text-purple-600 dark:text-purple-400 border border-purple-500/20">
            <Plug className="w-5 h-5" />
          </div>
          <div>
            <h1 className="text-xl font-bold text-gray-900 dark:text-gray-100">
              {t("integrations.title")}
            </h1>
            <p className="text-xs text-gray-500 dark:text-gray-400 mt-0.5">
              {t("integrations.subtitle")}
            </p>
          </div>
        </div>

        <div className="inline-flex p-1 rounded-2xl bg-gray-100 dark:bg-gray-900/70 border border-gray-200 dark:border-gray-800">
          <button
            type="button"
            onClick={() => setActiveSubTab("tokens")}
            className={`inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl text-xs font-semibold transition ${
              activeSubTab === "tokens"
                ? "bg-white dark:bg-[#0e131f] text-purple-600 dark:text-purple-400 shadow-sm"
                : "text-gray-600 dark:text-gray-400 hover:text-gray-900 dark:hover:text-gray-200"
            }`}
          >
            <KeyRound className="w-3.5 h-3.5" />
            <span>{t("integrations.tabs.tokens")}</span>
          </button>
          <button
            type="button"
            onClick={() => setActiveSubTab("webhooks")}
            className={`inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl text-xs font-semibold transition ${
              activeSubTab === "webhooks"
                ? "bg-white dark:bg-[#0e131f] text-purple-600 dark:text-purple-400 shadow-sm"
                : "text-gray-600 dark:text-gray-400 hover:text-gray-900 dark:hover:text-gray-200"
            }`}
          >
            <Webhook className="w-3.5 h-3.5" />
            <span>{t("integrations.tabs.webhooks")}</span>
          </button>
        </div>
      </div>

      {activeSubTab === "tokens" ? (
        <ServiceTokensSection
          tokens={tokens}
          loading={loading}
          onCreate={handleCreateToken}
          onUpdate={handleUpdateToken}
          onRevoke={handleRevokeToken}
        />
      ) : (
        <WebhooksSection
          endpoints={endpoints}
          loading={loading}
          onCreate={handleCreateWebhook}
          onUpdate={handleUpdateWebhook}
          onDelete={handleDeleteWebhook}
          onRotateSecret={handleRotateWebhookSecret}
          onTestPing={handleTestPing}
        />
      )}

      <OneTimeSecretRevealModal
        key={revealedSecret?.value ?? "closed"}
        secret={revealedSecret?.value ?? null}
        label={revealedSecret?.label}
        onClose={() => setRevealedSecret(null)}
      />
    </div>
  );
}
