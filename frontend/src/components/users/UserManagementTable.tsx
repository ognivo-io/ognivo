"use client";

import React from "react";
import { UserPlus, Sliders, Edit2, Trash2, Shield, ShieldCheck, ShieldOff, User, Layers, Sparkles, PauseCircle, PlayCircle, CheckCircle2, Ban, Clock, Loader2, AlertTriangle, LogIn } from "lucide-react";
import { AdminUserItem } from "@/lib/api";
import { useI18n } from "@/lib/i18n/I18nContext";
import { formatPlanRam } from "@/components/plans/VpsPlanCard";
import { isVolumeQuotaEnabled } from "@/components/quotas/quotaLimitsForm";
import { PaginationBar } from "@/components/ui/PaginationBar";
import { RowActions } from "@/components/ui/rowActions/RowActions";
import { type RowAction } from "@/components/ui/rowActions/types";
import { StickyActionsTh, StickyActionsTd } from "@/components/ui/rowActions/StickyActionsCell";

interface UserManagementTableProps {
  users: AdminUserItem[];
  currentUserId?: number;
  registrationEnabled?: boolean;
  onToggleRegistration?: (enabled: boolean) => void;
  onCreateUser: () => void;
  onEditUser: (user: AdminUserItem) => void;
  onDeleteUser: (userId: number, name: string) => void;
  onToggleUserStatus?: (user: AdminUserItem, nextStatus: "active" | "suspended") => void;
  onResetUserTwoFactor?: (user: AdminUserItem) => void;
  onImpersonateUser?: (user: AdminUserItem) => void;
  onOpenDefaultQuota: () => void;
  onOpenQuotaGroups: () => void;
  onAssignQuotaGroup: (user: AdminUserItem) => void;
  pagination?: {
    currentPage: number;
    lastPage: number;
    perPage: number;
    total: number;
    onPageChange: (page: number) => void;
    onPerPageChange?: (perPage: number) => void;
  };
}

export function UserManagementTable({
  users,
  currentUserId,
  onCreateUser,
  onEditUser,
  onDeleteUser,
  onToggleUserStatus,
  onResetUserTwoFactor,
  onImpersonateUser,
  onOpenDefaultQuota,
  onOpenQuotaGroups,
  onAssignQuotaGroup,
  pagination,
}: UserManagementTableProps) {
  const { t } = useI18n();

  const formatQuotaLimit = (val: number | undefined, unit: string = "") => {
    if (val === undefined) return "—";
    if (val === -1) return "∞";
    return `${val} ${unit}`.trim();
  };

  return (
    <div className="space-y-4 animate-fadeIn">
      {/* Top action header */}
      <div className="flex flex-col sm:flex-row items-start sm:items-center justify-between gap-4">
        <div>
          <h2 className="text-lg font-bold text-gray-900 dark:text-white tracking-tight">
            {t("usersManagement")}
          </h2>
          <p className="text-xs text-gray-500 dark:text-gray-400 mt-0.5">
            {t("usersSubtitle")}
          </p>
        </div>

        <div className="flex items-center flex-wrap gap-2.5">
          <button
            onClick={onOpenQuotaGroups}
            className="flex items-center space-x-2 px-3.5 py-2 rounded-xl bg-indigo-500/10 hover:bg-indigo-500/20 text-indigo-600 dark:text-indigo-400 border border-indigo-500/30 text-xs font-semibold transition"
          >
            <Layers className="w-3.5 h-3.5" />
            <span>{t("manageQuotaGroups")}</span>
          </button>

          <button
            onClick={onOpenDefaultQuota}
            className="flex items-center space-x-2 px-3.5 py-2 rounded-xl bg-gray-100 hover:bg-gray-200 dark:bg-gray-800 dark:hover:bg-gray-700 text-gray-700 dark:text-gray-200 text-xs font-medium transition"
          >
            <Sliders className="w-3.5 h-3.5" />
            <span>{t("defaultQuotas")}</span>
          </button>

          <button
            onClick={onCreateUser}
            className="flex items-center space-x-2 px-4 py-2 rounded-xl bg-blue-600 hover:bg-blue-500 text-white text-xs font-semibold shadow-md shadow-blue-500/20 transition"
          >
            <UserPlus className="w-3.5 h-3.5" />
            <span>{t("createUser")}</span>
          </button>
        </div>
      </div>

      {/* Users table */}
      <div className="bg-white dark:bg-gray-900/60 border border-gray-200 dark:border-gray-800 rounded-2xl overflow-hidden backdrop-blur-sm shadow-sm dark:shadow-none transition-colors">
        <div className="overflow-x-auto relative">
          <table className="w-full text-left text-sm text-gray-600 dark:text-gray-300">
            <thead className="bg-gray-50 dark:bg-gray-950/60 text-xs uppercase text-gray-500 dark:text-gray-400 border-b border-gray-200 dark:border-gray-800 font-semibold tracking-wider">
              <tr>
                <th scope="col" className="px-4 sm:px-5 lg:px-6 py-3.5">{t("fullName")}</th>
                <th scope="col" className="px-4 sm:px-5 lg:px-6 py-3.5">{t("colStatus")}</th>
                <th scope="col" className="px-4 sm:px-5 lg:px-6 py-3.5">{t("colRoles")}</th>
                <th scope="col" className="px-4 sm:px-5 lg:px-6 py-3.5">{t("twoFactorColHeader")}</th>
                <th scope="col" className="px-4 sm:px-5 lg:px-6 py-3.5">{t("quotaGroup")}</th>
                <th scope="col" className="px-4 sm:px-5 lg:px-6 py-3.5">{t("colWorkloadsCount")}</th>
                <th scope="col" className="px-4 sm:px-5 lg:px-6 py-3.5">{t("colIpsCount")}</th>
                <th scope="col" className="px-4 sm:px-5 lg:px-6 py-3.5">{t("colQuotas")}</th>
                <StickyActionsTh>{t("colActions")}</StickyActionsTh>
              </tr>
            </thead>
            <tbody className="divide-y divide-gray-200 dark:divide-gray-800/60">
              {users.length === 0 ? (
                <tr>
                  <td colSpan={9} className="px-6 py-10 text-center text-xs text-gray-500 dark:text-gray-400">
                    {t("noUsersFound")}
                  </td>
                </tr>
              ) : (
              users.map((u) => {
                const isAdminUser = u.roles.some((r) => r.name === "admin");
                const isCurrent = u.id === currentUserId;
                const quota = u.quota;
                const group = u.quota_group;
                const userStatus = u.status || "active";

                const actions: RowAction[] = [
                  {
                    id: "edit",
                    icon: Edit2,
                    label: t("editUser"),
                    severity: "safe",
                    tone: "neutral",
                    disabled: userStatus === "deleting",
                    onSelect: () => onEditUser(u),
                  },
                  {
                    id: "impersonate",
                    icon: LogIn,
                    label: t("impersonateUser"),
                    severity: "caution",
                    tone: "accent",
                    hidden: !(onImpersonateUser && !isAdminUser && !isCurrent && userStatus === "active"),
                    onSelect: () => onImpersonateUser?.(u),
                  },
                  {
                    id: "activate",
                    icon: PlayCircle,
                    label: t("activateUser"),
                    severity: "caution",
                    tone: "success",
                    hidden: !(onToggleUserStatus && (userStatus === "suspended" || userStatus === "inactive")),
                    disabled: isCurrent,
                    onSelect: () => onToggleUserStatus?.(u, "active"),
                  },
                  {
                    id: "suspend",
                    icon: PauseCircle,
                    label: t("suspendUser"),
                    severity: "disruptive",
                    tone: "neutral",
                    hidden: !(onToggleUserStatus && userStatus === "active"),
                    disabled: isCurrent,
                    onSelect: () => onToggleUserStatus?.(u, "suspended"),
                  },
                  {
                    id: "reset-2fa",
                    icon: ShieldOff,
                    label: t("twoFactorAdminResetAction"),
                    severity: "disruptive",
                    tone: "neutral",
                    hidden: !(onResetUserTwoFactor && !isCurrent && u.two_factor_enabled),
                    onSelect: () => onResetUserTwoFactor?.(u),
                  },
                  {
                    id: "delete",
                    icon: Trash2,
                    label: t("deleteUser"),
                    severity: "critical",
                    tone: "neutral",
                    disabled: isCurrent || userStatus === "deleting",
                    onSelect: () => onDeleteUser(u.id, u.name),
                  },
                ];

                return (
                  <tr key={u.id} className="hover:bg-gray-50 dark:hover:bg-gray-800/40 transition group">
                    <td className="px-4 sm:px-5 lg:px-6 py-3.5">
                      <div className="font-semibold text-gray-900 dark:text-white flex items-center space-x-2">
                        <span>{u.name}</span>
                        {isCurrent && (
                          <span className="text-[10px] px-2 py-0.5 rounded-full bg-blue-500/10 text-blue-600 dark:text-blue-400 font-medium">
                            You
                          </span>
                        )}
                      </div>
                      <div className="text-xs text-gray-500 dark:text-gray-400 mt-0.5">{u.email}</div>
                      {u.project_name ? (
                        <div className="mt-1 font-mono text-[10px] text-indigo-600 dark:text-indigo-400 bg-indigo-50 dark:bg-indigo-950/60 px-1.5 py-0.5 rounded inline-block">
                          Project: {u.project_name}
                        </div>
                      ) : (
                        <div className="mt-1 font-mono text-[10px] text-gray-400 dark:text-gray-500">
                          Project: Not assigned yet
                        </div>
                      )}
                    </td>

                    <td className="px-4 sm:px-5 lg:px-6 py-3.5 whitespace-nowrap">
                      {userStatus === "pending" ? (
                        <span className="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-amber-500/10 text-amber-600 dark:text-amber-400 border border-amber-500/20">
                          <Clock className="w-3 h-3 mr-1" />
                          {t("statusPending")}
                        </span>
                      ) : userStatus === "suspended" ? (
                        <div className="flex flex-col items-start gap-1">
                          <span
                            className="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-red-500/10 text-red-600 dark:text-red-400 border border-red-500/20"
                            title={
                              [
                                u.status_reason ? `${t("suspensionReasonLabel")}: ${u.status_reason}` : null,
                                u.status_changed_by_source
                                  ? `${t("suspensionSourceLabel")}: ${u.status_changed_by_source}`
                                  : null,
                                u.status_note ? `${t("suspensionNoteDisplayLabel")}: ${u.status_note}` : null,
                              ]
                                .filter(Boolean)
                                .join(" | ") || undefined
                            }
                          >
                            <Ban className="w-3 h-3 mr-1" />
                            {t("statusSuspended")}
                          </span>
                          {u.status_reason && (
                            <span className="text-[10px] font-mono text-red-500/90 dark:text-red-400/90 px-1.5 py-0.5 rounded bg-red-500/5 border border-red-500/15">
                              {u.status_reason}
                            </span>
                          )}
                        </div>
                      ) : userStatus === "deleting" ? (
                        <span className="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-amber-500/10 text-amber-600 dark:text-amber-400 border border-amber-500/20">
                          <Loader2 className="w-3 h-3 mr-1 animate-spin" />
                          {t("statusDeleting") || "Deleting"}
                        </span>
                      ) : userStatus === "deletion_failed" ? (
                        <span className="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-rose-500/10 text-rose-600 dark:text-rose-400 border border-rose-500/20">
                          <AlertTriangle className="w-3 h-3 mr-1" />
                          {t("statusDeletionFailed") || "Deletion Failed"}
                        </span>
                      ) : userStatus === "inactive" ? (
                        <span className="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-gray-500/10 text-gray-600 dark:text-gray-400 border border-gray-500/20">
                          <Clock className="w-3 h-3 mr-1" />
                          {t("statusInactive")}
                        </span>
                      ) : (
                        <span className="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-emerald-500/10 text-emerald-600 dark:text-emerald-400 border border-emerald-500/20">
                          <CheckCircle2 className="w-3 h-3 mr-1" />
                          {t("statusActive")}
                        </span>
                      )}
                    </td>

                    <td className="px-4 sm:px-5 lg:px-6 py-3.5 whitespace-nowrap">
                      {isAdminUser ? (
                        <span className="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-purple-500/10 text-purple-600 dark:text-purple-400 border border-purple-500/20">
                          <Shield className="w-3 h-3 mr-1" />
                          {t("roleAdmin")}
                        </span>
                      ) : (
                        <span className="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-blue-500/10 text-blue-600 dark:text-blue-400 border border-blue-500/20">
                          <User className="w-3 h-3 mr-1" />
                          {t("roleCustomer")}
                        </span>
                      )}
                    </td>

                    {/* 2FA Status Column */}
                    <td className="px-4 sm:px-5 lg:px-6 py-3.5 whitespace-nowrap">
                      {u.two_factor_enabled ? (
                        <span className="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-emerald-500/10 text-emerald-600 dark:text-emerald-400 border border-emerald-500/20">
                          <ShieldCheck className="w-3 h-3 mr-1" />
                          {u.two_factor_method === "email"
                            ? t("twoFactorMethodEmailShort")
                            : t("twoFactorMethodTotpShort")}
                        </span>
                      ) : (
                        <span className="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-gray-500/10 text-gray-500 dark:text-gray-400 border border-gray-500/20">
                          {t("twoFactorStatusDisabled")}
                        </span>
                      )}
                    </td>

                    {/* Quota Group Column */}
                    <td className="px-4 sm:px-5 lg:px-6 py-3.5 whitespace-nowrap">
                      <button
                        onClick={() => onAssignQuotaGroup(u)}
                        title={t("assignQuotaGroup")}
                        className="inline-flex items-center space-x-1.5 px-2.5 py-1 rounded-xl text-xs font-semibold bg-gray-100 hover:bg-indigo-500/10 dark:bg-gray-800 dark:hover:bg-indigo-500/20 text-gray-800 hover:text-indigo-600 dark:text-gray-200 dark:hover:text-indigo-400 border border-gray-200 dark:border-gray-700/80 hover:border-indigo-400 dark:hover:border-indigo-500/40 transition cursor-pointer"
                      >
                        <Layers className="w-3 h-3 text-indigo-500" />
                        <span>{group ? group.name : t("noQuotaGroup")}</span>
                        {group?.is_default && (
                          <Sparkles className="w-2.5 h-2.5 text-amber-500 ml-0.5" />
                        )}
                      </button>
                    </td>

                    <td className="px-4 sm:px-5 lg:px-6 py-3.5 font-mono text-xs whitespace-nowrap">
                      <span className="px-2 py-1 rounded-lg bg-gray-100 dark:bg-gray-800 font-semibold text-gray-900 dark:text-white">
                        {u.virtual_machines_count ?? 0}
                      </span>
                    </td>

                    <td className="px-4 sm:px-5 lg:px-6 py-3.5 font-mono text-xs whitespace-nowrap">
                      <span className="px-2 py-1 rounded-lg bg-gray-100 dark:bg-gray-800 font-semibold text-gray-900 dark:text-white">
                        {u.ip_allocations_count ?? 0}
                      </span>
                    </td>

                    <td className="px-4 sm:px-5 lg:px-6 py-3.5 text-xs whitespace-nowrap">
                      <div className="flex items-center space-x-2 text-gray-600 dark:text-gray-300">
                        <span title="Max VMs" className="font-semibold text-blue-600 dark:text-blue-400">
                          {formatQuotaLimit(quota?.max_vms)} VMs
                        </span>
                        <span className="text-gray-300 dark:text-gray-700">|</span>
                        <span title="Max vCPU">
                          {formatQuotaLimit(quota?.max_cpu_cores)} vCPU
                        </span>
                        <span className="text-gray-300 dark:text-gray-700">|</span>
                        <span title="Max RAM">
                          {quota?.max_ram_mb === -1 ? "∞" : formatPlanRam(quota?.max_ram_mb || 0)}
                        </span>
                        <span className="text-gray-300 dark:text-gray-700">|</span>
                        <span title="Max Disk">
                          {formatQuotaLimit(quota?.max_storage_gb, "GiB")}
                        </span>
                        <span className="text-gray-300 dark:text-gray-700">|</span>
                        {isVolumeQuotaEnabled(quota) ? (
                          <span title={t("storageVolumes")}>
                            {formatQuotaLimit(quota?.max_volumes ?? 0)} Vols /{" "}
                            {formatQuotaLimit(quota?.max_volume_storage_gb ?? 0, "GiB")}
                          </span>
                        ) : (
                          <span
                            title={t("storageVolumes")}
                            className="text-gray-400 dark:text-gray-500"
                          >
                            Vols: {t("quotaDisabled")}
                          </span>
                        )}
                        <span className="text-gray-300 dark:text-gray-700">|</span>
                        <span title="Max IPs">
                          {formatQuotaLimit(quota?.max_ips)} IPs
                        </span>
                        <span className="text-gray-300 dark:text-gray-700">|</span>
                        <span title="Max Snapshots">
                          {formatQuotaLimit(quota?.max_snapshots)} Snaps
                        </span>
                      </div>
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
        {pagination && (
          <PaginationBar
            currentPage={pagination.currentPage}
            lastPage={pagination.lastPage}
            perPage={pagination.perPage}
            total={pagination.total}
            onPageChange={pagination.onPageChange}
            onPerPageChange={pagination.onPerPageChange}
          />
        )}
      </div>
    </div>
  );
}
