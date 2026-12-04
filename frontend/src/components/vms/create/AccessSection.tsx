"use client";

import React from "react";
import { KeyRound } from "lucide-react";
import type { SshKeyItem } from "@/lib/api";
import { useI18n } from "@/lib/i18n/I18nContext";
import { CollapsibleSection } from "./CollapsibleSection";
import { AccessCredentialsControl } from "./AccessCredentialsControl";
import type { AccessMethod, PasswordSubMode } from "./createVmHelpers";

export interface AccessSectionProps {
  isOpen: boolean;
  onToggle: () => void;
  summary: string;
  hasError: boolean;
  sectionRef?: React.RefObject<HTMLDivElement | null>;
  effectiveInstanceType: "virtual-machine" | "container";
  effectiveDefaultUser: string | null;
  isSshServerAbsent: boolean;
  effectiveAccessMethod: AccessMethod;
  onSelectAccessMethod: (method: AccessMethod) => void;
  passwordSubMode: PasswordSubMode;
  onToggleCustomPasswordMode: (useCustom: boolean) => void;
  customPassword: string;
  onCustomPasswordChange: (val: string) => void;
  showCustomPassword: boolean;
  onToggleShowCustomPassword: () => void;
  passwordFieldError: string | null;
  showRootPasswordWarning: boolean;
  sshKeys: SshKeyItem[];
  sshKeysLoading: boolean;
  sshKeysLoadError: string | null;
  activeSshKeyIds: number[];
  onToggleSshKey: (keyId: number) => void;
  onSshKeyCreated: (sshKey: SshKeyItem) => void;
  sshKeyFieldError: string | null;
}

/**
 * Collapsible Access & Credentials section with two-card login-method selector and inline SSH key management.
 */
export function AccessSection({
  isOpen,
  onToggle,
  summary,
  hasError,
  sectionRef,
  effectiveInstanceType,
  effectiveDefaultUser,
  isSshServerAbsent,
  effectiveAccessMethod,
  onSelectAccessMethod,
  passwordSubMode,
  onToggleCustomPasswordMode,
  customPassword,
  onCustomPasswordChange,
  showCustomPassword,
  onToggleShowCustomPassword,
  passwordFieldError,
  showRootPasswordWarning,
  sshKeys,
  sshKeysLoading,
  sshKeysLoadError,
  activeSshKeyIds,
  onToggleSshKey,
  onSshKeyCreated,
  sshKeyFieldError,
}: AccessSectionProps) {
  const { t } = useI18n();

  return (
    <CollapsibleSection
      title={t("accessSectionTitle")}
      subtitle={t("accessSectionSubtitle")}
      icon={<KeyRound className="w-4 h-4 text-blue-500" />}
      summary={summary}
      isOpen={isOpen}
      onToggle={onToggle}
      hasError={hasError}
      testId="create-vm-access-section"
      sectionRef={sectionRef}
    >
      <AccessCredentialsControl
        testIdPrefix="create-vm"
        effectiveInstanceType={effectiveInstanceType}
        effectiveDefaultUser={effectiveDefaultUser}
        isSshServerAbsent={isSshServerAbsent}
        effectiveAccessMethod={effectiveAccessMethod}
        onSelectAccessMethod={onSelectAccessMethod}
        passwordSubMode={passwordSubMode}
        onToggleCustomPasswordMode={onToggleCustomPasswordMode}
        customPassword={customPassword}
        onCustomPasswordChange={onCustomPasswordChange}
        showCustomPassword={showCustomPassword}
        onToggleShowCustomPassword={onToggleShowCustomPassword}
        passwordFieldError={passwordFieldError}
        showRootPasswordWarning={showRootPasswordWarning}
        sshKeys={sshKeys}
        sshKeysLoading={sshKeysLoading}
        sshKeysLoadError={sshKeysLoadError}
        activeSshKeyIds={activeSshKeyIds}
        onToggleSshKey={onToggleSshKey}
        onSshKeyCreated={onSshKeyCreated}
        sshKeyFieldError={sshKeyFieldError}
      />
    </CollapsibleSection>
  );
}
