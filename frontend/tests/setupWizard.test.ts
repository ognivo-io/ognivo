import { describe, it } from "node:test";
import assert from "node:assert/strict";
import {
  resolveInitialWizardStepIndex,
  shouldWarnMissingSmtp,
  getWizardStepStatus,
  type SetupWizardStepCompletion,
} from "../src/components/setup/setupWizardHelpers.ts";

const emptySteps: SetupWizardStepCompletion = {
  platform_settings: false,
  smtp: false,
  images: false,
  compute_node: false,
  default_quota_group: false,
};

describe("resolveInitialWizardStepIndex", () => {
  it("resumes at the first incomplete step when setup is not finished", () => {
    assert.equal(resolveInitialWizardStepIndex(emptySteps, false), 0);
    assert.equal(
      resolveInitialWizardStepIndex({ ...emptySteps, platform_settings: true }, false),
      1
    );
    assert.equal(
      resolveInitialWizardStepIndex(
        {
          ...emptySteps,
          platform_settings: true,
          smtp: true,
          images: true,
        },
        false
      ),
      3
    );
    assert.equal(
      resolveInitialWizardStepIndex(
        {
          platform_settings: true,
          smtp: true,
          images: true,
          compute_node: true,
          default_quota_group: true,
        },
        false
      ),
      5
    );
  });

  it("starts at step 0 when reopening a finished wizard", () => {
    assert.equal(resolveInitialWizardStepIndex(emptySteps, true), 0);
  });
});

describe("shouldWarnMissingSmtp", () => {
  it("warns only when email verification is enabled and smtp host is empty", () => {
    assert.equal(shouldWarnMissingSmtp(true, ""), true);
    assert.equal(shouldWarnMissingSmtp(true, "   "), true);
    assert.equal(shouldWarnMissingSmtp(true, null), true);
    assert.equal(shouldWarnMissingSmtp(true, "smtp.example.org"), false);
    assert.equal(shouldWarnMissingSmtp(false, ""), false);
  });
});

describe("getWizardStepStatus", () => {
  it("returns current, done, skipped, or pending accurately", () => {
    const skipped = new Set<"smtp">(["smtp"]);
    const completion: SetupWizardStepCompletion = {
      ...emptySteps,
      platform_settings: true,
    };

    assert.equal(getWizardStepStatus("platform", 0, 2, completion, skipped), "done");
    assert.equal(getWizardStepStatus("smtp", 1, 2, completion, skipped), "skipped");
    assert.equal(getWizardStepStatus("images", 2, 2, completion, skipped), "current");
    assert.equal(getWizardStepStatus("node", 3, 2, completion, skipped), "pending");
  });
});
