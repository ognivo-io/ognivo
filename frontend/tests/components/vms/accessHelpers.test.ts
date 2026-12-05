import assert from "node:assert/strict";
import test from "node:test";
import {
  getAccessFailureGuidance,
  shouldShowPendingPasswordNotice,
} from "../../../src/components/vms/accessHelpers.ts";

test("shouldShowPendingPasswordNotice returns true only when non-replay password has pending accessStatus", () => {
  assert.equal(
    shouldShowPendingPasswordNotice({
      generatedPassword: "SecretPassword123456",
      passwordAlreadyRevealed: false,
      accessStatus: "pending",
    }),
    true
  );

  assert.equal(
    shouldShowPendingPasswordNotice({
      generatedPassword: "SecretPassword123456",
      passwordAlreadyRevealed: false,
      accessStatus: "applied",
    }),
    false
  );

  assert.equal(
    shouldShowPendingPasswordNotice({
      generatedPassword: null,
      passwordAlreadyRevealed: true,
      accessStatus: "pending",
    }),
    false
  );

  assert.equal(shouldShowPendingPasswordNotice(null), false);
});

test("getAccessFailureGuidance points to reset when canResetPassword is true and reinstall otherwise", () => {
  assert.deepEqual(
    getAccessFailureGuidance("ACCESS_MATERIAL_EXPIRED", true),
    { isMaterialExpired: true, actionHint: "reset" }
  );

  assert.deepEqual(
    getAccessFailureGuidance("ACCESS_MATERIAL_EXPIRED", false),
    { isMaterialExpired: true, actionHint: "reinstall" }
  );

  assert.deepEqual(
    getAccessFailureGuidance("access_material_expired", false),
    { isMaterialExpired: true, actionHint: "reinstall" }
  );

  assert.deepEqual(
    getAccessFailureGuidance("agent_unavailable", true),
    { isMaterialExpired: false, actionHint: null }
  );
});
