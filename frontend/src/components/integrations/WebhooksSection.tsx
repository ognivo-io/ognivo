"use client";

import React, { useState } from "react";
import { Edit2, History, Loader2, Plus, RefreshCw, Send, Trash2, Webhook, X } from "lucide-react";
import { useI18n } from "@/lib/i18n/I18nContext";
import { ConfirmModal } from "@/components/ui/ConfirmModal";
import { RowActions } from "@/components/ui/rowActions/RowActions";
import type { RowAction } from "@/components/ui/rowActions/types";
import { StickyActionsTd, StickyActionsTh } from "@/components/ui/rowActions/StickyActionsCell";
import { api } from "@/lib/api";
import type {
  CreateWebhookEndpointPayload,
  UpdateWebhookEndpointPayload,
  WebhookDeliveryItem,
  WebhookEndpointItem,
} from "@/lib/api/types";

interface WebhooksSectionProps {
  endpoints: WebhookEndpointItem[];
  loading: boolean;
  onCreate: (payload: CreateWebhookEndpointPayload) => Promise<void>;
  onUpdate: (id: number, payload: UpdateWebhookEndpointPayload) => Promise<void>;
  onDelete: (id: number) => Promise<void>;
  onRotateSecret: (id: number) => Promise<void>;
  onTestPing: (id: number) => Promise<void>;
}

export function WebhooksSection({
  endpoints,
  loading,
  onCreate,
  onUpdate,
  onDelete,
  onRotateSecret,
  onTestPing,
}: WebhooksSectionProps) {
  const { t } = useI18n();
  const [modalOpen, setModalOpen] = useState(false);
  const [editing, setEditing] = useState<WebhookEndpointItem | null>(null);
  const [name, setName] = useState("");
  const [description, setDescription] = useState("");
  const [url, setUrl] = useState("");
  const [eventsText, setEventsText] = useState("instance.*, host.*");
  const [isActive, setIsActive] = useState(true);
  const [saving, setSaving] = useState(false);
  const [formError, setFormError] = useState<string | null>(null);

  const [deleting, setDeleting] = useState<WebhookEndpointItem | null>(null);
  const [rotating, setRotating] = useState<WebhookEndpointItem | null>(null);
  const [confirmBusy, setConfirmBusy] = useState(false);

  const [deliveriesTarget, setDeliveriesTarget] = useState<WebhookEndpointItem | null>(null);
  const [deliveries, setDeliveries] = useState<WebhookDeliveryItem[]>([]);
  const [deliveriesLoading, setDeliveriesLoading] = useState(false);

  const openCreate = () => {
    setEditing(null);
    setName("");
    setDescription("");
    setUrl("");
    setEventsText("instance.*, host.*");
    setIsActive(true);
    setFormError(null);
    setModalOpen(true);
  };

  const openEdit = (ep: WebhookEndpointItem) => {
    setEditing(ep);
    setName(ep.name ?? "");
    setDescription(ep.description ?? "");
    setUrl(ep.url);
    setEventsText(ep.subscribed_events.join(", "));
    setIsActive(ep.is_active);
    setFormError(null);
    setModalOpen(true);
  };

  const openDeliveries = async (ep: WebhookEndpointItem) => {
    setDeliveriesTarget(ep);
    setDeliveriesLoading(true);
    try {
      const res = await api.getWebhookDeliveries(ep.id);
      setDeliveries(res.data);
    } finally {
      setDeliveriesLoading(false);
    }
  };

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    const subscribedEvents = eventsText
      .split(",")
      .map((s) => s.trim())
      .filter(Boolean);

    if (subscribedEvents.length === 0) {
      setFormError("Provide at least one subscribed event pattern.");
      return;
    }

    setSaving(true);
    setFormError(null);
    try {
      if (editing) {
        await onUpdate(editing.id, {
          name: name.trim() || null,
          description: description.trim() || null,
          url: url.trim(),
          subscribed_events: subscribedEvents,
          is_active: isActive,
        });
      } else {
        await onCreate({
          name: name.trim() || null,
          description: description.trim() || null,
          url: url.trim(),
          subscribed_events: subscribedEvents,
        });
      }
      setModalOpen(false);
    } catch (err) {
      setFormError(err instanceof Error ? err.message : "Failed to save webhook endpoint.");
    } finally {
      setSaving(false);
    }
  };

  return (
    <div className="space-y-4">
      <div className="flex items-center justify-end">
        <button
          type="button"
          onClick={openCreate}
          className="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl text-xs font-semibold bg-purple-600 hover:bg-purple-500 text-white shadow-sm transition"
        >
          <Plus className="w-3.5 h-3.5" />
          <span>{t("integrations.webhooks.create")}</span>
        </button>
      </div>

      <div className="bg-white dark:bg-[#0e131f] border border-gray-200 dark:border-gray-800 rounded-2xl shadow-sm overflow-hidden">
        <div className="overflow-x-auto">
          <table className="w-full text-left border-collapse text-xs">
            <thead>
              <tr className="border-b border-gray-200 dark:border-gray-800 text-[11px] font-bold uppercase tracking-wider text-gray-500 dark:text-gray-400 bg-gray-50/70 dark:bg-gray-900/40">
                <th className="py-3 pl-4 pr-3">{t("integrations.webhooks.name")}</th>
                <th className="px-3 py-3">{t("integrations.webhooks.url")}</th>
                <th className="px-3 py-3">{t("integrations.webhooks.events")}</th>
                <th className="px-3 py-3">Status</th>
                <th className="px-3 py-3">{t("integrations.webhooks.failures")}</th>
                <StickyActionsTh />
              </tr>
            </thead>
            <tbody className="divide-y divide-gray-100 dark:divide-gray-800/70">
              {loading ? (
                <tr>
                  <td colSpan={6} className="py-10 text-center text-gray-400">
                    Loading...
                  </td>
                </tr>
              ) : endpoints.length === 0 ? (
                <tr>
                  <td colSpan={6} className="py-10 text-center text-gray-400">
                    <div className="flex flex-col items-center gap-2">
                      <Webhook className="w-6 h-6 text-gray-400/60" />
                      <span>{t("integrations.webhooks.empty")}</span>
                    </div>
                  </td>
                </tr>
              ) : (
                endpoints.map((ep) => {
                  const actions: RowAction[] = [
                    {
                      id: "test",
                      label: t("integrations.webhooks.testPing"),
                      icon: Send,
                      severity: "safe",
                      onSelect: () => void onTestPing(ep.id),
                    },
                    {
                      id: "deliveries",
                      label: t("integrations.webhooks.deliveries"),
                      icon: History,
                      severity: "safe",
                      onSelect: () => void openDeliveries(ep),
                    },
                    {
                      id: "edit",
                      label: t("integrations.webhooks.edit"),
                      icon: Edit2,
                      severity: "safe",
                      onSelect: () => openEdit(ep),
                    },
                    {
                      id: "rotate",
                      label: t("integrations.webhooks.rotateSecret"),
                      icon: RefreshCw,
                      severity: "critical",
                      onSelect: () => setRotating(ep),
                    },
                    {
                      id: "delete",
                      label: t("integrations.webhooks.delete"),
                      icon: Trash2,
                      severity: "critical",
                      onSelect: () => setDeleting(ep),
                    },
                  ];

                  return (
                    <tr key={ep.id} className="hover:bg-gray-50/60 dark:hover:bg-gray-900/30 transition">
                      <td className="py-3 pl-4 pr-3">
                        <div className="font-semibold text-gray-900 dark:text-gray-100">
                          {ep.name || `Endpoint #${ep.id}`}
                        </div>
                        {ep.description && (
                          <div className="text-[11px] text-gray-500 dark:text-gray-400 max-w-xs truncate">
                            {ep.description}
                          </div>
                        )}
                      </td>
                      <td className="px-3 py-3 font-mono text-[11px] text-gray-700 dark:text-gray-300 max-w-xs truncate">
                        {ep.url}
                      </td>
                      <td className="px-3 py-3">
                        <div className="flex flex-wrap gap-1 max-w-xs">
                          {ep.subscribed_events.map((ev) => (
                            <span
                              key={ev}
                              className="px-1.5 py-0.5 rounded bg-gray-100 dark:bg-gray-800 font-mono text-[10px] text-gray-700 dark:text-gray-300"
                            >
                              {ev}
                            </span>
                          ))}
                        </div>
                      </td>
                      <td className="px-3 py-3">
                        {ep.is_active ? (
                          <span className="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-medium bg-emerald-500/10 text-emerald-600 dark:text-emerald-400 border border-emerald-500/20">
                            {t("integrations.webhooks.active")}
                          </span>
                        ) : (
                          <span className="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-medium bg-amber-500/10 text-amber-600 dark:text-amber-400 border border-amber-500/20">
                            {t("integrations.webhooks.paused")}
                          </span>
                        )}
                      </td>
                      <td className="px-3 py-3 font-mono text-gray-600 dark:text-gray-400">
                        {ep.failure_count}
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

      {modalOpen && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/60 backdrop-blur-sm p-4">
          <div className="w-full max-w-lg bg-white dark:bg-[#0e131f] border border-gray-200 dark:border-gray-800 rounded-2xl shadow-2xl overflow-hidden">
            <div className="flex items-center justify-between px-5 py-4 border-b border-gray-200 dark:border-gray-800">
              <h3 className="text-sm font-bold text-gray-900 dark:text-gray-100">
                {editing ? t("integrations.webhooks.edit") : t("integrations.webhooks.create")}
              </h3>
              <button
                type="button"
                onClick={() => setModalOpen(false)}
                className="p-1.5 rounded-lg text-gray-400 hover:text-gray-600 dark:hover:text-gray-200"
              >
                <X className="w-4 h-4" />
              </button>
            </div>
            <form onSubmit={handleSubmit} className="p-5 space-y-4">
              {formError && (
                <div className="p-3 rounded-xl bg-rose-500/10 border border-rose-500/20 text-xs text-rose-600 dark:text-rose-400">
                  {formError}
                </div>
              )}
              <div>
                <label className="block text-xs font-semibold text-gray-700 dark:text-gray-300 mb-1">
                  {t("integrations.webhooks.name")}
                </label>
                <input
                  type="text"
                  maxLength={100}
                  value={name}
                  onChange={(e) => setName(e.target.value)}
                  className="w-full px-3 py-2 rounded-xl bg-gray-50 dark:bg-gray-900/60 border border-gray-200 dark:border-gray-700 text-xs text-gray-900 dark:text-gray-100"
                />
              </div>
              <div>
                <label className="block text-xs font-semibold text-gray-700 dark:text-gray-300 mb-1">
                  {t("integrations.webhooks.url")}
                </label>
                <input
                  type="url"
                  required
                  value={url}
                  onChange={(e) => setUrl(e.target.value)}
                  placeholder="https://billing.example.com/webhooks/ognivo"
                  className="w-full px-3 py-2 rounded-xl bg-gray-50 dark:bg-gray-900/60 border border-gray-200 dark:border-gray-700 text-xs text-gray-900 dark:text-gray-100 font-mono"
                />
              </div>
              <div>
                <label className="block text-xs font-semibold text-gray-700 dark:text-gray-300 mb-1">
                  {t("integrations.webhooks.events")}
                </label>
                <input
                  type="text"
                  required
                  value={eventsText}
                  onChange={(e) => setEventsText(e.target.value)}
                  className="w-full px-3 py-2 rounded-xl bg-gray-50 dark:bg-gray-900/60 border border-gray-200 dark:border-gray-700 text-xs text-gray-900 dark:text-gray-100 font-mono"
                />
              </div>
              {editing && (
                <label className="flex items-center gap-2 text-xs text-gray-700 dark:text-gray-300 cursor-pointer">
                  <input
                    type="checkbox"
                    checked={isActive}
                    onChange={(e) => setIsActive(e.target.checked)}
                    className="rounded border-gray-300 dark:border-gray-700 text-purple-600"
                  />
                  <span>{t("integrations.webhooks.active")}</span>
                </label>
              )}
              <div className="flex items-center justify-end gap-2 pt-2 border-t border-gray-200 dark:border-gray-800">
                <button
                  type="button"
                  onClick={() => setModalOpen(false)}
                  className="px-4 py-2 rounded-xl text-xs font-semibold text-gray-600 dark:text-gray-300"
                >
                  {t("cancel")}
                </button>
                <button
                  type="submit"
                  disabled={saving}
                  className="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl text-xs font-semibold bg-purple-600 hover:bg-purple-500 text-white"
                >
                  {saving && <Loader2 className="w-3.5 h-3.5 animate-spin" />}
                  <span>{t("save")}</span>
                </button>
              </div>
            </form>
          </div>
        </div>
      )}

      {deliveriesTarget && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/60 backdrop-blur-sm p-4">
          <div className="w-full max-w-2xl bg-white dark:bg-[#0e131f] border border-gray-200 dark:border-gray-800 rounded-2xl shadow-2xl overflow-hidden max-h-[80vh] flex flex-col">
            <div className="flex items-center justify-between px-5 py-4 border-b border-gray-200 dark:border-gray-800">
              <h3 className="text-sm font-bold text-gray-900 dark:text-gray-100">
                {t("integrations.webhooks.deliveries")} — {deliveriesTarget.name || deliveriesTarget.url}
              </h3>
              <button
                type="button"
                onClick={() => setDeliveriesTarget(null)}
                className="p-1.5 rounded-lg text-gray-400 hover:text-gray-600 dark:hover:text-gray-200"
              >
                <X className="w-4 h-4" />
              </button>
            </div>
            <div className="p-5 overflow-y-auto">
              {deliveriesLoading ? (
                <div className="py-8 text-center text-xs text-gray-400">Loading...</div>
              ) : deliveries.length === 0 ? (
                <div className="py-8 text-center text-xs text-gray-400">No deliveries recorded yet.</div>
              ) : (
                <table className="w-full text-left text-xs">
                  <thead>
                    <tr className="border-b border-gray-200 dark:border-gray-800 text-[11px] text-gray-500">
                      <th className="py-2">Event</th>
                      <th className="py-2">Status</th>
                      <th className="py-2">HTTP</th>
                      <th className="py-2">Attempt</th>
                      <th className="py-2">Duration</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-gray-100 dark:divide-gray-800">
                    {deliveries.map((d) => (
                      <tr key={d.id}>
                        <td className="py-2 font-mono">{d.event_name}</td>
                        <td className="py-2">{d.status}</td>
                        <td className="py-2 font-mono">{d.response_status ?? "—"}</td>
                        <td className="py-2 font-mono">{d.attempt}</td>
                        <td className="py-2 font-mono">{d.duration_ms !== null ? `${d.duration_ms}ms` : "—"}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              )}
            </div>
          </div>
        </div>
      )}

      <ConfirmModal
        isOpen={rotating !== null}
        title={t("integrations.webhooks.rotateSecret")}
        message={t("integrations.webhooks.rotateConfirm")}
        confirmText={t("integrations.webhooks.rotateSecret")}
        variant="warning"
        isLoading={confirmBusy}
        onClose={() => setRotating(null)}
        onConfirm={async () => {
          if (!rotating) return;
          setConfirmBusy(true);
          try {
            await onRotateSecret(rotating.id);
            setRotating(null);
          } finally {
            setConfirmBusy(false);
          }
        }}
      />

      <ConfirmModal
        isOpen={deleting !== null}
        title={t("integrations.webhooks.delete")}
        message={t("integrations.webhooks.deleteConfirm")}
        confirmText={t("integrations.webhooks.delete")}
        variant="danger"
        isLoading={confirmBusy}
        onClose={() => setDeleting(null)}
        onConfirm={async () => {
          if (!deleting) return;
          setConfirmBusy(true);
          try {
            await onDelete(deleting.id);
            setDeleting(null);
          } finally {
            setConfirmBusy(false);
          }
        }}
      />
    </div>
  );
}
