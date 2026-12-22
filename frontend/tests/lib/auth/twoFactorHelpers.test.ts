import { describe, it } from "node:test";
import assert from "node:assert/strict";
import {
  normalizeOtpCode,
  normalizeRecoveryCode,
  computeCooldownSeconds,
  isChallengeExpiredCode,
  isEmailSendFailedCode,
  isSmtpDisableConfirmationRequired,
} from "../../../src/lib/auth/twoFactorHelpers.ts";

describe("twoFactorHelpers", () => {
  it("normalizes 6-digit OTP input by stripping spaces, dashes, and non-digits", () => {
    assert.equal(normalizeOtpCode(" 123-456 "), "123456");
    assert.equal(normalizeOtpCode("ab12 34cd5678"), "123456");
  });

  it("normalizes recovery codes to uppercase alphanumeric up to 12 chars", () => {
    assert.equal(normalizeRecoveryCode("abcd-efgh-jkmn"), "ABCDEFGHJKMN");
    assert.equal(normalizeRecoveryCode("  ab cd ef gh  "), "ABCDEFGH");
  });

  it("computes remaining cooldown seconds safely", () => {
    const now = Date.parse("2026-12-22T12:00:00Z");
    assert.equal(computeCooldownSeconds("2026-12-22T12:00:45Z", now), 45);
    assert.equal(computeCooldownSeconds("2026-12-22T11:59:00Z", now), 0);
    assert.equal(computeCooldownSeconds(null, now), 0);
    assert.equal(computeCooldownSeconds("invalid-date", now), 0);
  });

  it("classifies 2FA API error codes accurately", () => {
    assert.equal(isChallengeExpiredCode("two_factor_challenge_expired"), true);
    assert.equal(isChallengeExpiredCode("other"), false);
    assert.equal(isEmailSendFailedCode("two_factor_email_send_failed"), true);
    assert.equal(isSmtpDisableConfirmationRequired("smtp_disable_requires_confirmation"), true);
  });
});
