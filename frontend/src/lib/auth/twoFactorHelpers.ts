/**
 * Pure helper utilities for two-factor authentication flows.
 * Intentionally free of path aliases so Node's native test runner can import it directly.
 */

export function normalizeOtpCode(raw: string): string {
  return raw.replace(/[\s-]+/g, "").replace(/\D+/g, "").slice(0, 6);
}

export function normalizeRecoveryCode(raw: string): string {
  return raw.replace(/[\s-]+/g, "").toUpperCase().slice(0, 12);
}

export function computeCooldownSeconds(resendAvailableAt: string | null | undefined, nowMs = Date.now()): number {
  if (!resendAvailableAt) {
    return 0;
  }

  const targetMs = Date.parse(resendAvailableAt);
  if (!Number.isFinite(targetMs)) {
    return 0;
  }

  return Math.max(0, Math.ceil((targetMs - nowMs) / 1000));
}

export function isChallengeExpiredCode(code: string | null | undefined): boolean {
  return code === "two_factor_challenge_expired";
}

export function isEmailSendFailedCode(code: string | null | undefined): boolean {
  return code === "two_factor_email_send_failed";
}

export function isSmtpDisableConfirmationRequired(code: string | null | undefined): boolean {
  return code === "smtp_disable_requires_confirmation";
}
