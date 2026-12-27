"use client";

import React, { useState, useEffect } from "react";
import { X, UserCheck, Shield, User, Mail, Lock, Loader2, CheckCircle2, Layers, Sparkles, Eye, EyeOff } from "lucide-react";
import { api, AdminUserItem, QuotaGroup, type UserStatusReason } from "@/lib/api";
import { useI18n } from "@/lib/i18n/I18nContext";
import { useModalEscape } from "@/lib/hooks/useModalEscape";
import {
  QuotaLimitsFormSection,
  QuotaLimitsFormValue,
  quotaFormValueToPayload,
  quotaRecordToFormValue,
} from "../quotas/QuotaLimitsFormSection";

interface EditUserModalProps {
  user: AdminUserItem;
  quotaGroups?: QuotaGroup[];
  onClose: () => void;
  onSuccess: (updatedUser: AdminUserItem) => void;
}

type EditableUserStatus = NonNullable<AdminUserItem["status"]>;

const ALLOWED_STATUS_OPTIONS: Record<EditableUserStatus, EditableUserStatus[]> = {
  pending: ["pending", "active", "suspended", "inactive"],
  active: ["active", "suspended", "inactive"],
  suspended: ["suspended", "active", "inactive"],
  inactive: ["inactive", "active", "suspended"],
  deleting: ["deleting"],
  deletion_failed: ["deletion_failed", "inactive", "suspended"],
};

const USER_QUOTA_DEFAULTS: Partial<QuotaLimitsFormValue> = {
  maxVms: 2,
  maxCpu: 4,
  maxRamGb: 4,
  maxStorageGb: 80,
  maxIps: 1,
  maxSnapshots: 3,
};

const PRESET_SELECT_DEFAULTS: Partial<QuotaLimitsFormValue> = {
  maxVms: 1,
  maxCpu: 1,
  maxRamGb: 1,
  maxStorageGb: 10,
  maxIps: 1,
  maxSnapshots: 3,
};

export function EditUserModal({ user, quotaGroups = [], onClose, onSuccess }: EditUserModalProps) {
  const { t } = useI18n();

  const [name, setName] = useState(user.name);
  const [email, setEmail] = useState(user.email);
  const [password, setPassword] = useState("");
  const [showPassword, setShowPassword] = useState(false);

  const initialRole = user.roles.some((r) => r.name === "admin") ? "admin" : "customer";
  const [role, setRole] = useState<"customer" | "admin">(initialRole);
  const [status, setStatus] = useState<EditableUserStatus>(user.status ?? "inactive");
  const [statusReason, setStatusReason] = useState<UserStatusReason | "">(user.status_reason ?? "");
  const [statusNote, setStatusNote] = useState<string>(user.status_note ?? "");

  const [selectedGroupId, setSelectedGroupId] = useState<number | "custom">(
    user.quota_group_id || "custom"
  );

  const [quotaLimits, setQuotaLimits] = useState<QuotaLimitsFormValue>(() =>
    quotaRecordToFormValue(user.quota, USER_QUOTA_DEFAULTS)
  );

  const [loading, setLoading] = useState(false);
  const [error, setError] = useState<string | null>(null);

  useModalEscape(onClose, !loading);

  useEffect(() => {
    queueMicrotask(() => {
      setName(user.name);
      setEmail(user.email);
      setPassword("");
      setShowPassword(false);
      const newRole = user.roles.some((r) => r.name === "admin") ? "admin" : "customer";
      setRole(newRole);
      setStatus(user.status ?? "inactive");
      setStatusReason(user.status_reason ?? "");
      setStatusNote(user.status_note ?? "");
      setSelectedGroupId(user.quota_group_id || "custom");
      setQuotaLimits(quotaRecordToFormValue(user.quota, USER_QUOTA_DEFAULTS));
      setError(null);
      setLoading(false);
    });
  }, [user]);

  const handleGroupSelect = (val: string) => {
    if (val === "custom") {
      setSelectedGroupId("custom");
      return;
    }

    const gId = parseInt(val, 10);
    setSelectedGroupId(gId);

    const group = quotaGroups.find((g) => g.id === gId);
    if (group) {
      setQuotaLimits(quotaRecordToFormValue(group, PRESET_SELECT_DEFAULTS));
    }
  };

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    setError(null);

    try {
      setLoading(true);

      const quotaPayload = quotaFormValueToPayload(quotaLimits);

      const res = await api.adminUpdateUser(user.id, {
        name,
        email,
        password: password || undefined,
        role,
        status: status === "deleting" || status === "deletion_failed" ? undefined : status,
        status_reason: status === "suspended" && statusReason !== "" ? statusReason : null,
        status_note: status === "suspended" && statusNote.trim() !== "" ? statusNote.trim() : null,
        quota_group_id: selectedGroupId === "custom" ? null : selectedGroupId,
        quota: quotaPayload,
      });

      onSuccess(res.user);
      onClose();
    } catch (err: unknown) {
      if (err instanceof Error) {
        setError(err.message);
      } else {
        setError("Failed to update user.");
      }
    } finally {
      setLoading(false);
    }
  };

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/60 backdrop-blur-sm animate-fadeIn">
      <div className="relative w-full max-w-4xl bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-800 rounded-3xl shadow-2xl max-h-[90vh] flex flex-col overflow-hidden transition-colors">
        <div className="flex items-center justify-between px-6 sm:px-7 pt-5 pb-4 border-b border-gray-100 dark:border-gray-800 flex-shrink-0">
          <div className="flex items-center space-x-3">
            <div className="p-2.5 rounded-2xl bg-purple-500/10 text-purple-600 dark:text-purple-400">
              <UserCheck className="w-6 h-6" />
            </div>
            <div>
              <h2 className="text-xl font-bold text-gray-900 dark:text-white tracking-tight">{t("editUser")}</h2>
              <p className="text-xs text-gray-500 dark:text-gray-400">{t("usersSubtitle")}</p>
            </div>
          </div>
          <button
            onClick={onClose}
            className="p-2 rounded-xl text-gray-400 hover:text-gray-600 dark:hover:text-gray-200 hover:bg-gray-100 dark:hover:bg-gray-800 transition"
          >
            <X className="w-5 h-5" />
          </button>
        </div>

        <div className="flex-1 min-h-0 overflow-y-auto px-6 sm:px-7 py-5">
          {error && (
          <div className="mb-4 p-3 rounded-xl bg-red-500/10 border border-red-500/20 text-xs text-red-600 dark:text-red-400">
            {error}
          </div>
        )}

        <form onSubmit={handleSubmit} className="space-y-4">
          <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div>
              <label className="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1.5">
                {t("fullName")}
              </label>
              <div className="relative">
                <input
                  type="text"
                  required
                  value={name}
                  onChange={(e) => setName(e.target.value)}
                  className="w-full pl-10 pr-4 py-2.5 rounded-xl bg-gray-50 dark:bg-gray-800/60 border border-gray-200 dark:border-gray-700 text-sm text-gray-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-blue-500/50"
                />
                <User className="w-4 h-4 text-gray-400 absolute left-3.5 top-3" />
              </div>
            </div>

            <div>
              <label className="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1.5">
                {t("emailAddress")}
              </label>
              <div className="relative">
                <input
                  type="email"
                  required
                  value={email}
                  onChange={(e) => setEmail(e.target.value)}
                  className="w-full pl-10 pr-4 py-2.5 rounded-xl bg-gray-50 dark:bg-gray-800/60 border border-gray-200 dark:border-gray-700 text-sm text-gray-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-blue-500/50"
                />
                <Mail className="w-4 h-4 text-gray-400 absolute left-3.5 top-3" />
              </div>
            </div>
          </div>

          <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
            <div>
              <label className="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1.5">
                {t("newPassword")} (leave blank to keep current)
              </label>
              <div className="relative">
                <input
                  type={showPassword ? "text" : "password"}
                  placeholder="••••••••"
                  value={password}
                  onChange={(e) => setPassword(e.target.value)}
                  className="w-full pl-10 pr-10 py-2.5 rounded-xl bg-gray-50 dark:bg-gray-800/60 border border-gray-200 dark:border-gray-700 text-sm text-gray-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-blue-500/50"
                />
                <Lock className="w-4 h-4 text-gray-400 absolute left-3.5 top-3" />
                <button
                  type="button"
                  onClick={() => setShowPassword(!showPassword)}
                  title={showPassword ? t("hidePassword") : t("showPassword")}
                  className="p-1 rounded-lg text-gray-400 hover:text-gray-600 dark:hover:text-gray-200 absolute right-2.5 top-2.5 transition"
                >
                  {showPassword ? <EyeOff className="w-4 h-4" /> : <Eye className="w-4 h-4" />}
                </button>
              </div>
            </div>

            <div>
              <label className="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1.5">
                {t("role")}
              </label>
              <div className="relative">
                <select
                  value={role}
                  onChange={(e) => setRole(e.target.value as "customer" | "admin")}
                  className="w-full pl-10 pr-4 py-2.5 rounded-xl bg-gray-50 dark:bg-gray-800/60 border border-gray-200 dark:border-gray-700 text-sm text-gray-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-blue-500/50 appearance-none"
                >
                  <option value="customer">{t("roleCustomer")}</option>
                  <option value="admin">{t("roleAdmin")}</option>
                </select>
                <Shield className="w-4 h-4 text-gray-400 absolute left-3.5 top-3 pointer-events-none" />
              </div>
            </div>

            <div>
              <label className="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1.5">
                {t("userStatus")}
              </label>
              <div className="relative">
                <select
                  value={status}
                  onChange={(e) => setStatus(e.target.value as EditableUserStatus)}
                  disabled={user.status === "deleting"}
                  className="w-full pl-10 pr-4 py-2.5 rounded-xl bg-gray-50 dark:bg-gray-800/60 border border-gray-200 dark:border-gray-700 text-sm text-gray-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-blue-500/50 appearance-none disabled:opacity-60 disabled:cursor-not-allowed"
                >
                  {(ALLOWED_STATUS_OPTIONS[user.status ?? "inactive"] ?? [user.status ?? "inactive"]).map((opt) => {
                    const labelMap: Record<EditableUserStatus, string> = {
                      active: t("statusActive"),
                      pending: t("statusPending"),
                      suspended: t("statusSuspended"),
                      inactive: t("statusInactive"),
                      deleting: t("statusDeleting"),
                      deletion_failed: t("statusDeletionFailed"),
                    };
                    return (
                      <option key={opt} value={opt}>
                        {labelMap[opt]}
                      </option>
                    );
                  })}
                </select>
                <CheckCircle2 className="w-4 h-4 text-gray-400 absolute left-3.5 top-3 pointer-events-none" />
              </div>
            </div>
          </div>

          {status === "suspended" && (
            <div className="p-3.5 rounded-2xl bg-amber-500/10 border border-amber-500/25 space-y-3">
              {user.status !== "suspended" && (
                <div className="text-xs text-amber-700 dark:text-amber-400">
                  {t("confirmSuspendUserVmsNotice")}
                </div>
              )}
              <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                  <label className="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1">
                    {t("userStatusReasonLabel")}
                  </label>
                  <select
                    value={statusReason}
                    onChange={(e) => setStatusReason(e.target.value as UserStatusReason | "")}
                    className="w-full px-3 py-2 rounded-xl bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-700 text-xs text-gray-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-amber-500/40"
                  >
                    <option value="">—</option>
                    <option value="unpaid">{t("suspensionReasonUnpaid")}</option>
                    <option value="abuse">{t("suspensionReasonAbuse")}</option>
                    <option value="security">{t("suspensionReasonSecurity")}</option>
                    <option value="manual">{t("suspensionReasonManual")}</option>
                  </select>
                </div>
                {user.status_changed_by_source && (
                  <div className="flex flex-col justify-end text-[11px] text-gray-600 dark:text-gray-400 pb-2">
                    <span>
                      {t("userStatusChangedByLabel")}:{" "}
                      <span className="font-mono font-semibold">{user.status_changed_by_source}</span>
                    </span>
                  </div>
                )}
              </div>
              <div>
                <label className="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1">
                  {t("userStatusNoteLabel")}
                </label>
                <textarea
                  value={statusNote}
                  onChange={(e) => setStatusNote(e.target.value)}
                  maxLength={1000}
                  rows={2}
                  placeholder={t("userStatusNotePlaceholder")}
                  className="w-full px-3 py-2 rounded-xl bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-700 text-xs text-gray-900 dark:text-white placeholder:text-gray-400 focus:outline-none focus:ring-2 focus:ring-amber-500/40 resize-none"
                />
              </div>
            </div>
          )}

          {/* Quota Group Preset Selection */}
          {quotaGroups.length > 0 && (
            <div>
              <label className="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1.5">
                {t("quotaGroup")}
              </label>
              <div className="relative">
                <select
                  value={selectedGroupId}
                  onChange={(e) => handleGroupSelect(e.target.value)}
                  className="w-full pl-10 pr-4 py-2.5 rounded-xl bg-indigo-50/50 dark:bg-indigo-950/20 border border-indigo-200 dark:border-indigo-800 text-sm text-gray-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-indigo-500/50 appearance-none font-medium"
                >
                  {quotaGroups.map((g) => (
                    <option key={g.id} value={g.id}>
                      {g.name} {g.is_default ? `(${t("defaultGroupBadge")})` : ""}
                    </option>
                  ))}
                  <option value="custom">-- {t("noQuotaGroup")} --</option>
                </select>
                <Layers className="w-4 h-4 text-indigo-500 absolute left-3.5 top-3 pointer-events-none" />
              </div>
            </div>
          )}

          {/* Quotas Box */}
          <div className="p-3.5 rounded-2xl bg-gray-50 dark:bg-gray-800/40 border border-gray-200 dark:border-gray-700/60 space-y-3">
            <div className="flex items-center justify-between">
              <h3 className="text-xs font-bold uppercase tracking-wider text-gray-700 dark:text-gray-300">
                {t("customQuotas")}
              </h3>
              <span className="text-[11px] text-gray-500 dark:text-gray-400">
                Check ∞ for infinite / unrestricted quota
              </span>
            </div>

            {selectedGroupId !== "custom" ? (
              <div className="p-2.5 rounded-xl bg-amber-500/10 border border-amber-500/20 text-xs text-amber-700 dark:text-amber-400 flex items-center space-x-2">
                <Lock className="w-4 h-4 flex-shrink-0" />
                <span>{t("quotasLockedNotice")}</span>
              </div>
            ) : (
              <div className="p-2.5 rounded-xl bg-blue-500/10 border border-blue-500/20 text-xs text-blue-700 dark:text-blue-400 flex items-center space-x-2">
                <Sparkles className="w-4 h-4 flex-shrink-0" />
                <span>{t("customQuotaNotice")}</span>
              </div>
            )}

            <QuotaLimitsFormSection
              value={quotaLimits}
              onChange={setQuotaLimits}
              disabled={selectedGroupId !== "custom"}
              columns={4}
            />
          </div>

          <div className="flex items-center justify-end space-x-3 pt-3">
            <button
              type="button"
              onClick={onClose}
              className="px-4 py-2.5 rounded-xl border border-gray-200 dark:border-gray-700 text-xs font-semibold text-gray-700 dark:text-gray-300 hover:bg-gray-50 dark:hover:bg-gray-800 transition"
            >
              {t("cancel")}
            </button>
            <button
              type="submit"
              disabled={loading}
              className="px-5 py-2.5 rounded-xl bg-blue-600 hover:bg-blue-500 text-white text-xs font-semibold shadow-md shadow-blue-500/20 transition flex items-center space-x-2 disabled:opacity-50"
            >
              {loading ? (
                <>
                  <Loader2 className="w-4 h-4 animate-spin" />
                  <span>{t("saving")}</span>
                </>
              ) : (
                <>
                  <CheckCircle2 className="w-4 h-4" />
                  <span>{t("saveUser")}</span>
                </>
              )}
            </button>
          </div>
        </form>
        </div>
      </div>
    </div>
  );
}
