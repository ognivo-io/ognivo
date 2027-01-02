import { request } from "./client";
import type { SetupWizardStatusResponse } from "./types";

/**
 * Admin-only first-run setup wizard API client.
 */
export const setupApi = {
  async getAdminSetupStatus(): Promise<SetupWizardStatusResponse> {
    return request<SetupWizardStatusResponse>("/admin/setup");
  },

  async completeAdminSetup(): Promise<SetupWizardStatusResponse> {
    return request<SetupWizardStatusResponse>("/admin/setup/complete", {
      method: "POST",
    });
  },

  async dismissAdminSetup(): Promise<SetupWizardStatusResponse> {
    return request<SetupWizardStatusResponse>("/admin/setup/dismiss", {
      method: "POST",
    });
  },
};
