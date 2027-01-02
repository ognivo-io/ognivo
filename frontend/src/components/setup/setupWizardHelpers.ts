/**
 * Pure helper utilities for the 6-step first-run GUI setup wizard.
 */

export type SetupWizardStepId =
  | "platform"
  | "smtp"
  | "images"
  | "node"
  | "quota"
  | "summary";

export const SETUP_WIZARD_STEP_ORDER: ReadonlyArray<SetupWizardStepId> = [
  "platform",
  "smtp",
  "images",
  "node",
  "quota",
  "summary",
];

export interface SetupWizardStepCompletion {
  platform_settings: boolean;
  smtp: boolean;
  images: boolean;
  compute_node: boolean;
  default_quota_group: boolean;
}

/**
 * Resolves the first incomplete step index to resume on when opening the wizard.
 */
export function resolveInitialWizardStepIndex(
  steps: SetupWizardStepCompletion,
  isFinished: boolean
): number {
  if (isFinished) {
    return 0;
  }
  if (!steps.platform_settings) return 0;
  if (!steps.smtp) return 1;
  if (!steps.images) return 2;
  if (!steps.compute_node) return 3;
  if (!steps.default_quota_group) return 4;
  return 5;
}

/**
 * Determines whether the SMTP-missing warning should be shown when email verification is enabled.
 */
export function shouldWarnMissingSmtp(
  registrationVerificationEnabled: boolean,
  smtpHost: string | null | undefined
): boolean {
  return Boolean(registrationVerificationEnabled && !smtpHost?.trim());
}

/**
 * Maps a step completion boolean and active index to a Stepper status.
 */
export function getWizardStepStatus(
  stepId: SetupWizardStepId,
  stepIndex: number,
  currentStepIndex: number,
  completion: SetupWizardStepCompletion,
  skippedSteps: ReadonlySet<SetupWizardStepId>
): "done" | "current" | "pending" | "skipped" {
  if (stepIndex === currentStepIndex) {
    return "current";
  }

  const isDone =
    stepId === "platform"
      ? completion.platform_settings
      : stepId === "smtp"
        ? completion.smtp
        : stepId === "images"
          ? completion.images
          : stepId === "node"
            ? completion.compute_node
            : stepId === "quota"
              ? completion.default_quota_group
              : false;

  if (isDone) {
    return "done";
  }
  if (skippedSteps.has(stepId)) {
    return "skipped";
  }
  return "pending";
}
