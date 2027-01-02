"use client";

import React, { useSyncExternalStore } from "react";
import Link from "next/link";
import { usePathname } from "next/navigation";
import {
  Server,
  Globe,
  Layers,
  Sliders,
  Shield,
  LogOut,
  X,
  UserCog,
  Settings,
  Activity,
  Camera,
  HardDrive,
  Package,
  KeyRound,
  Plug,
  ShieldAlert,
  Sparkles,
} from "lucide-react";
import { User } from "@/lib/api";
import { useI18n } from "@/lib/i18n/I18nContext";
import { OgnivoLogo } from "@/components/ui/OgnivoLogo";
import {
  getNavigationItems,
  subscribeNavigationRegistry,
} from "@/lib/registry/navigationRegistry";
import { TabType } from "./useDashboardNavigation";

interface SidebarProps {
  user: User | null;
  roles: string[];
  activeTab: TabType;
  onTabChange: (tab: TabType) => void;
  showStorage?: boolean;
  showSetupWizard?: boolean;
  counts: {
    vms: number;
    volumes?: number;
    snapshots?: number;
    ips: number;
    pools: number;
    users: number;
    quotaGroups?: number;
    nodes?: number;
    pendingStoragePools?: number;
    drifts?: number;
    criticalDrifts?: number;
  };
  isOpen: boolean;
  onClose: () => void;
  onOpenProfile: () => void;
  onOpenQuotaGroups: () => void;
  onOpenDefaultQuota: () => void;
  onOpenImages?: () => void;
  onOpenSettings?: () => void;
  onLogout: () => void;
}

export function Sidebar({
  user,
  roles,
  activeTab,
  onTabChange,
  showStorage = true,
  showSetupWizard = false,
  counts,
  isOpen,
  onClose,
  onOpenProfile,
  onOpenQuotaGroups,
  onOpenDefaultQuota,
  onOpenImages,
  onOpenSettings,
  onLogout,
}: SidebarProps) {
  const { t } = useI18n();
  const pathname = usePathname();
  const isAdmin = roles.includes("admin");
  const extensionItems = useSyncExternalStore(
    subscribeNavigationRegistry,
    () => getNavigationItems(roles),
    () => getNavigationItems(roles)
  );

  const handleNavClick = (tab: TabType) => {
    onTabChange(tab);
    onClose();
  };

  const primaryItemClass = (isActive: boolean) =>
    `cursor-pointer w-full flex items-center justify-between px-3.5 py-2 rounded-2xl text-xs font-semibold transition ${
      isActive
        ? "bg-blue-600 text-white shadow-md shadow-blue-600/25"
        : "text-gray-700 dark:text-gray-300 hover:bg-gray-100 dark:hover:bg-gray-900"
    }`;

  const iconClass = (isActive: boolean) =>
    isActive
      ? "w-4 h-4 text-white"
      : "w-4 h-4 text-gray-700 dark:text-white";

  const sectionHeaderClass =
    "px-3 mb-2 text-[10px] font-bold uppercase tracking-wider text-gray-400 dark:text-gray-400";

  const countBadgeClass = (isActive: boolean) =>
    `px-2 py-0.5 rounded-full text-[10px] font-mono ${
      isActive
        ? "bg-white/20 text-white font-bold"
        : "bg-gray-100 dark:bg-gray-800 text-gray-600 dark:text-gray-400"
    }`;

  return (
    <>
      {/* Mobile Backdrop Overlay */}
      {isOpen && (
        <div
          className="fixed inset-0 z-40 bg-black/60 backdrop-blur-sm lg:hidden animate-fadeIn"
          onClick={onClose}
          aria-hidden="true"
        />
      )}

      {/* Sidebar Container */}
      <aside
        className={`fixed inset-y-0 left-0 z-50 w-72 bg-white dark:bg-[#0b101b] border-r border-gray-200 dark:border-gray-800/80 flex flex-col justify-between transition-transform duration-300 ease-in-out lg:translate-x-0 ${
          isOpen ? "translate-x-0 shadow-2xl" : "-translate-x-full"
        }`}
      >
        {/* Top Header & Brand */}
        <div className="p-5 border-b border-gray-200 dark:border-gray-800/60">
          <div className="flex items-center justify-between">
            <div className="flex items-center space-x-3">
              <div className="flex items-center justify-center">
                <OgnivoLogo variant="mark" className="w-10 h-10" />
              </div>
              <div>
                <div className="flex items-center space-x-1.5">
                  <span className="font-extrabold text-sm text-gray-900 dark:text-white tracking-tight">
                    {t("platformTitle")}
                  </span>
                </div>
                <div className="flex items-center space-x-1 mt-0.5">
                  <span className="text-[10px] font-semibold px-1.5 py-0.2 rounded-md bg-blue-500/10 text-blue-600 dark:text-blue-400">
                    {t("tagline")}
                  </span>
                </div>
              </div>
            </div>

            {/* Mobile close button */}
            <button
              onClick={onClose}
              className="cursor-pointer lg:hidden p-1.5 rounded-xl text-gray-400 hover:text-gray-600 dark:hover:text-gray-200 hover:bg-gray-100 dark:hover:bg-gray-800 transition"
              aria-label={t("closeMenu")}
            >
              <X className="w-8 h-8" />
            </button>
          </div>
        </div>

        {/* Navigation Links Area */}
        <div className="flex-1 overflow-y-auto px-4 py-4 space-y-5">
          {!isAdmin ? (
            <>
              {/* Customer: Resources */}
              <div>
                <div className={sectionHeaderClass}>
                  {t("sidebarSectionResources")}
                </div>

                <nav className="space-y-1">
                  <Link
                    href="/instances"
                    onClick={() => handleNavClick("vms")}
                    className={primaryItemClass(activeTab === "vms")}
                  >
                    <div className="flex items-center space-x-3">
                      <Server className={iconClass(activeTab === "vms")} />
                      <span>{t("menuInstances")}</span>
                    </div>
                    <span className={countBadgeClass(activeTab === "vms")}>
                      {counts.vms}
                    </span>
                  </Link>

                  {showStorage && (
                    <Link
                      href="/storage"
                      onClick={() => handleNavClick("storage")}
                      className={primaryItemClass(activeTab === "storage")}
                    >
                      <div className="flex items-center space-x-3">
                        <HardDrive className={iconClass(activeTab === "storage")} />
                        <span>{t("menuStorage")}</span>
                      </div>
                      {typeof counts.volumes === "number" && (
                        <span className={countBadgeClass(activeTab === "storage")}>
                          {counts.volumes}
                        </span>
                      )}
                    </Link>
                  )}

                  <Link
                    href="/snapshots"
                    onClick={() => handleNavClick("snapshots")}
                    className={primaryItemClass(activeTab === "snapshots")}
                  >
                    <div className="flex items-center space-x-3">
                      <Camera className={iconClass(activeTab === "snapshots")} />
                      <span>{t("menuSnapshots")}</span>
                    </div>
                    {typeof counts.snapshots === "number" && (
                      <span className={countBadgeClass(activeTab === "snapshots")}>
                        {counts.snapshots}
                      </span>
                    )}
                  </Link>

                  <Link
                    href="/networking"
                    onClick={() => handleNavClick("networking")}
                    className={primaryItemClass(activeTab === "networking")}
                  >
                    <div className="flex items-center space-x-3">
                      <Globe className={iconClass(activeTab === "networking")} />
                      <span>{t("menuNetworking")}</span>
                    </div>
                    <span className={countBadgeClass(activeTab === "networking")}>
                      {counts.ips}
                    </span>
                  </Link>
                </nav>
              </div>

              {/* Customer: Account & Catalog */}
              <div>
                <div className={sectionHeaderClass}>
                  {t("sidebarSectionAccount")}
                </div>

                <nav className="space-y-1">
                  <Link
                    href="/plans"
                    onClick={() => handleNavClick("plans")}
                    className={primaryItemClass(activeTab === "plans")}
                  >
                    <div className="flex items-center space-x-3">
                      <Package className={iconClass(activeTab === "plans")} />
                      <span>{t("menuVpsPlans")}</span>
                    </div>
                  </Link>

                  <Link
                    href="/ssh-keys"
                    onClick={() => handleNavClick("sshKeys")}
                    className={primaryItemClass(activeTab === "sshKeys")}
                  >
                    <div className="flex items-center space-x-3">
                      <KeyRound className={iconClass(activeTab === "sshKeys")} />
                      <span>{t("menuSshKeys")}</span>
                    </div>
                  </Link>

                  <Link
                    href="/activity"
                    onClick={() => handleNavClick("activity")}
                    className={primaryItemClass(activeTab === "activity")}
                  >
                    <div className="flex items-center space-x-3">
                      <Activity className={iconClass(activeTab === "activity")} />
                      <span>{t("menuActivity")}</span>
                    </div>
                  </Link>
                </nav>
              </div>
            </>
          ) : (
            <>
              {/* Admin: Workloads */}
              <div>
                <div className={sectionHeaderClass}>
                  {t("sidebarSectionWorkloads")}
                </div>

                <nav className="space-y-1">
                  <Link
                    href="/instances"
                    onClick={() => handleNavClick("vms")}
                    className={primaryItemClass(activeTab === "vms")}
                  >
                    <div className="flex items-center space-x-3">
                      <Server className={iconClass(activeTab === "vms")} />
                      <span>{t("menuInstances")}</span>
                    </div>
                    <span className={countBadgeClass(activeTab === "vms")}>
                      {counts.vms}
                    </span>
                  </Link>

                  <Link
                    href="/storage"
                    onClick={() => handleNavClick("storage")}
                    className={primaryItemClass(activeTab === "storage")}
                  >
                    <div className="flex items-center space-x-3">
                      <HardDrive className={iconClass(activeTab === "storage")} />
                      <span>{t("menuStorage")}</span>
                    </div>
                    {typeof counts.volumes === "number" && (
                      <span className={countBadgeClass(activeTab === "storage")}>
                        {counts.volumes}
                      </span>
                    )}
                  </Link>

                  <Link
                    href="/snapshots"
                    onClick={() => handleNavClick("snapshots")}
                    className={primaryItemClass(activeTab === "snapshots")}
                  >
                    <div className="flex items-center space-x-3">
                      <Camera className={iconClass(activeTab === "snapshots")} />
                      <span>{t("menuSnapshots")}</span>
                    </div>
                    {typeof counts.snapshots === "number" && (
                      <span className={countBadgeClass(activeTab === "snapshots")}>
                        {counts.snapshots}
                      </span>
                    )}
                  </Link>

                  <Link
                    href="/ssh-keys"
                    onClick={() => handleNavClick("sshKeys")}
                    className={primaryItemClass(activeTab === "sshKeys")}
                  >
                    <div className="flex items-center space-x-3">
                      <KeyRound className={iconClass(activeTab === "sshKeys")} />
                      <span>{t("menuSshKeys")}</span>
                    </div>
                  </Link>
                </nav>
              </div>

              {/* Admin: Infrastructure */}
              <div>
                <div className={sectionHeaderClass}>
                  {t("sidebarSectionInfrastructure")}
                </div>

                <nav className="space-y-1">
                  <Link
                    href="/nodes"
                    onClick={() => handleNavClick("nodes")}
                    className={primaryItemClass(activeTab === "nodes")}
                  >
                    <div className="flex items-center space-x-3">
                      <Server className={iconClass(activeTab === "nodes")} />
                      <span>{t("menuNodes")}</span>
                    </div>
                    <div className="flex items-center space-x-2">
                      {(counts.pendingStoragePools ?? 0) > 0 && (
                        <span
                          data-testid="sidebar-pending-pools-badge"
                          className="px-1.5 py-0.5 rounded-full text-[10px] font-bold bg-amber-500 text-white"
                        >
                          {counts.pendingStoragePools}
                        </span>
                      )}
                      {counts.nodes !== undefined && (
                        <span className={countBadgeClass(activeTab === "nodes")}>
                          {counts.nodes}
                        </span>
                      )}
                    </div>
                  </Link>

                  <Link
                    href="/networking"
                    onClick={() => handleNavClick("networking")}
                    className={primaryItemClass(activeTab === "networking")}
                  >
                    <div className="flex items-center space-x-3">
                      <Globe className={iconClass(activeTab === "networking")} />
                      <span>{t("menuIpPools")}</span>
                    </div>
                    <span className={countBadgeClass(activeTab === "networking")}>
                      {counts.pools}
                    </span>
                  </Link>

                  <Link
                    href="/admin/plans"
                    onClick={() => handleNavClick("adminPlans")}
                    className={primaryItemClass(activeTab === "adminPlans")}
                  >
                    <div className="flex items-center space-x-3">
                      <Package className={iconClass(activeTab === "adminPlans")} />
                      <span>{t("menuManageVpsPlans")}</span>
                    </div>
                  </Link>

                  {onOpenImages && (
                    <button
                      onClick={() => {
                        onOpenImages();
                        onClose();
                      }}
                      className={primaryItemClass(false)}
                    >
                      <div className="flex items-center space-x-3">
                        <Layers className={iconClass(false)} />
                        <span>{t("menuOsImages")}</span>
                      </div>
                    </button>
                  )}

                  <Link
                    href="/admin/drift"
                    onClick={() => handleNavClick("adminDrift")}
                    className={primaryItemClass(activeTab === "adminDrift")}
                  >
                    <div className="flex items-center space-x-3">
                      <ShieldAlert className={iconClass(activeTab === "adminDrift")} />
                      <span>{t("menuDrift")}</span>
                    </div>
                    {(counts.drifts ?? 0) > 0 && (
                      <span
                        className={`px-2 py-0.5 rounded-full text-[10px] font-mono font-bold ${
                          activeTab === "adminDrift"
                            ? "bg-white/20 text-white"
                            : (counts.criticalDrifts ?? 0) > 0
                            ? "bg-red-500 text-white"
                            : "bg-amber-500/20 text-amber-700 dark:text-amber-300"
                        }`}
                      >
                        {counts.drifts}
                      </span>
                    )}
                  </Link>
                </nav>
              </div>

              {/* Admin: Tenants & Platform */}
              <div>
                <div className={sectionHeaderClass}>
                  {t("sidebarSectionPlatform")}
                </div>

                <nav className="space-y-1">
                  <Link
                    href="/users"
                    onClick={() => handleNavClick("users")}
                    className={primaryItemClass(activeTab === "users")}
                  >
                    <div className="flex items-center space-x-3">
                      <UserCog className={iconClass(activeTab === "users")} />
                      <span>{t("menuUsers")}</span>
                    </div>
                    <span className={countBadgeClass(activeTab === "users")}>
                      {counts.users}
                    </span>
                  </Link>

                  <button
                    onClick={() => {
                      onOpenQuotaGroups();
                      onClose();
                    }}
                    className={primaryItemClass(false)}
                  >
                    <div className="flex items-center space-x-3">
                      <Layers className={iconClass(false)} />
                      <span>{t("menuQuotaGroups")}</span>
                    </div>
                    {counts.quotaGroups !== undefined && (
                      <span className={countBadgeClass(false)}>
                        {counts.quotaGroups}
                      </span>
                    )}
                  </button>

                  <button
                    onClick={() => {
                      onOpenDefaultQuota();
                      onClose();
                    }}
                    className={primaryItemClass(false)}
                  >
                    <div className="flex items-center space-x-3">
                      <Sliders className={iconClass(false)} />
                      <span>{t("menuDefaultQuotas")}</span>
                    </div>
                  </button>

                  <Link
                    href="/integrations"
                    onClick={() => handleNavClick("integrations")}
                    className={primaryItemClass(activeTab === "integrations")}
                  >
                    <div className="flex items-center space-x-3">
                      <Plug className={iconClass(activeTab === "integrations")} />
                      <span>{t("nav.integrations")}</span>
                    </div>
                  </Link>

                  <Link
                    href="/audit"
                    onClick={() => handleNavClick("audit")}
                    className={primaryItemClass(activeTab === "audit")}
                  >
                    <div className="flex items-center space-x-3">
                      <Shield className={iconClass(activeTab === "audit")} />
                      <span>{t("menuAuditLog")}</span>
                    </div>
                  </Link>

                  {showSetupWizard && (
                    <Link
                      href="/admin/setup"
                      onClick={() => handleNavClick("adminSetup")}
                      className={primaryItemClass(activeTab === "adminSetup")}
                    >
                      <div className="flex items-center space-x-3">
                        <Sparkles className={iconClass(activeTab === "adminSetup")} />
                        <span>{t("setupWizardMenuLabel")}</span>
                      </div>
                    </Link>
                  )}

                  {onOpenSettings && (
                    <button
                      onClick={() => {
                        onOpenSettings();
                        onClose();
                      }}
                      className={primaryItemClass(false)}
                    >
                      <div className="flex items-center space-x-3">
                        <Settings className={iconClass(false)} />
                        <span>{t("menuSettings")}</span>
                      </div>
                    </button>
                  )}
                </nav>
              </div>
            </>
          )}

          {/* Extensions Section */}
          {extensionItems.length > 0 && (
            <div>
              <div className={sectionHeaderClass}>Extensions</div>

              <nav className="space-y-1">
                {extensionItems.map((item) => {
                  const Icon = item.icon;
                  const badgeValue =
                    typeof item.badge === "function" ? item.badge() : item.badge;
                  const isActive =
                    item.target !== "_blank" && pathname === item.href;

                  return (
                    <Link
                      key={item.id}
                      href={item.href}
                      target={item.target}
                      rel={
                        item.target === "_blank"
                          ? "noopener noreferrer"
                          : undefined
                      }
                      onClick={onClose}
                      className={primaryItemClass(isActive)}
                    >
                      <div className="flex items-center space-x-3">
                        {Icon && <Icon className={iconClass(isActive)} />}
                        <span>{item.label}</span>
                      </div>
                      {badgeValue !== undefined && (
                        <span className={countBadgeClass(isActive)}>
                          {badgeValue}
                        </span>
                      )}
                    </Link>
                  );
                })}
              </nav>
            </div>
          )}
        </div>

        {/* Footer Area: User Card & Sign Out */}
        <div className="p-4 border-t border-gray-200 dark:border-gray-800/80 space-y-3 bg-gray-50/50 dark:bg-gray-950/40">
          {/* User Profile Card */}
          {user && (
            <div className="p-3 rounded-2xl bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-800 flex items-center justify-between shadow-sm">
              <button
                onClick={() => {
                  onOpenProfile();
                  onClose();
                }}
                className="cursor-pointer flex items-center space-x-2.5 min-w-0 text-left hover:opacity-80 transition"
                title={t("myProfile")}
              >
                <div className="w-8 h-8 rounded-xl bg-blue-500/10 text-blue-600 dark:text-blue-400 flex items-center justify-center font-bold text-xs flex-shrink-0">
                  {user.name.charAt(0).toUpperCase()}
                </div>
                <div className="min-w-0">
                  <div className="text-xs font-bold text-gray-900 dark:text-white truncate">
                    {user.name}
                  </div>
                  <div className="text-[10px] text-gray-400 truncate">
                    {user.email}
                  </div>
                </div>
              </button>

              <button
                onClick={onLogout}
                title={t("signOut")}
                className="cursor-pointer p-1.5 rounded-xl hover:bg-red-500/10 text-gray-400 hover:text-red-500 transition"
              >
                <LogOut className="w-4 h-4" />
              </button>
            </div>
          )}
        </div>
      </aside>
    </>
  );
}
