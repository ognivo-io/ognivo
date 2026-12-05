export interface PasswordRevealNoticeInput {
  generatedPassword?: string | null;
  passwordAlreadyRevealed?: boolean;
  accessStatus?: string | null;
}

export interface AccessFailureGuidance {
  isMaterialExpired: boolean;
  actionHint: "reset" | "reinstall" | null;
}

export function shouldShowPendingPasswordNotice(
  data: PasswordRevealNoticeInput | null | undefined
): boolean {
  if (!data) return false;
  const isReplayOnly = !data.generatedPassword && Boolean(data.passwordAlreadyRevealed);
  return !isReplayOnly && data.accessStatus === "pending";
}

export function getAccessFailureGuidance(
  accessError: string | null | undefined,
  canResetPassword: boolean
): AccessFailureGuidance {
  const isMaterialExpired =
    accessError === "ACCESS_MATERIAL_EXPIRED" ||
    accessError === "access_material_expired";

  if (!isMaterialExpired) {
    return { isMaterialExpired: false, actionHint: null };
  }

  return {
    isMaterialExpired: true,
    actionHint: canResetPassword ? "reset" : "reinstall",
  };
}
