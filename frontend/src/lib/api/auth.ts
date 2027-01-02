import { request } from "./client";
import type {
  TwoFactorLoginResponse,
  TwoFactorMethod,
  TwoFactorStatusResponse,
  User,
} from "./types";

export interface ImpersonationStatus {
  active: true;
  impersonator_id: number;
  impersonator_name: string;
  expires_at: string;
}

export interface MeResponse {
  user: User;
  roles: string[];
  impersonation: ImpersonationStatus | null;
  session_expires_at: string | null;
  setup_required?: boolean;
  show_setup_wizard_nav?: boolean;
}

/**
 * Authentication and User Profile API Methods.
 */
export const authApi = {
  async register(
    name: string,
    email: string,
    password: string,
    passwordConfirmation: string
  ): Promise<{ user: User; message?: string }> {
    return request<{ user: User; message?: string }>("/register", {
      method: "POST",
      body: JSON.stringify({
        name,
        email,
        password,
        password_confirmation: passwordConfirmation,
      }),
    });
  },

  async login(email: string, password: string): Promise<TwoFactorLoginResponse> {
    return request<TwoFactorLoginResponse>("/login", {
      method: "POST",
      body: JSON.stringify({ email, password }),
    });
  },

  async verifyTwoFactorLogin(params: {
    code?: string;
    recovery_code?: string;
  }): Promise<{ two_factor_required: false; user: User; recovery_codes_remaining: number }> {
    return request<{ two_factor_required: false; user: User; recovery_codes_remaining: number }>(
      "/login/two-factor",
      {
        method: "POST",
        body: JSON.stringify(params),
      }
    );
  },

  async resendTwoFactorLoginEmail(): Promise<{
    masked_email: string | null;
    expires_at: string | null;
    resend_available_at: string | null;
  }> {
    return request<{
      masked_email: string | null;
      expires_at: string | null;
      resend_available_at: string | null;
    }>("/login/two-factor/resend", { method: "POST" });
  },

  async cancelTwoFactorLogin(): Promise<{ message: string }> {
    return request<{ message: string }>("/login/two-factor/cancel", {
      method: "POST",
    });
  },

  async getTwoFactorStatus(): Promise<TwoFactorStatusResponse> {
    return request<TwoFactorStatusResponse>("/me/two-factor");
  },

  async startTotpSetup(currentPassword: string): Promise<{
    manual_key: string;
    otpauth_uri: string;
    qr_svg_data_uri: string;
  }> {
    return request("/me/two-factor/totp/setup", {
      method: "POST",
      body: JSON.stringify({ current_password: currentPassword }),
    });
  },

  async confirmTotpSetup(code: string): Promise<{
    enabled: true;
    method: "totp";
    recovery_codes: string[];
    recovery_codes_remaining: number;
  }> {
    return request("/me/two-factor/totp/confirm", {
      method: "POST",
      body: JSON.stringify({ code }),
    });
  },

  async startEmailTwoFactorSetup(currentPassword: string): Promise<{
    method: "email";
    masked_email: string | null;
    expires_at: string | null;
    resend_available_at: string | null;
  }> {
    return request("/me/two-factor/email/setup", {
      method: "POST",
      body: JSON.stringify({ current_password: currentPassword }),
    });
  },

  async resendEmailTwoFactorSetup(): Promise<{
    masked_email: string | null;
    expires_at: string | null;
    resend_available_at: string | null;
  }> {
    return request("/me/two-factor/email/resend", { method: "POST" });
  },

  async confirmEmailTwoFactorSetup(code: string): Promise<{
    enabled: true;
    method: "email";
    recovery_codes: string[];
    recovery_codes_remaining: number;
  }> {
    return request("/me/two-factor/email/confirm", {
      method: "POST",
      body: JSON.stringify({ code }),
    });
  },

  async requestSensitiveActionEmailCode(): Promise<{
    masked_email: string | null;
    expires_at: string | null;
    resend_available_at: string | null;
  }> {
    return request("/me/two-factor/challenge/email", { method: "POST" });
  },

  async disableTwoFactor(params: {
    current_password: string;
    code?: string;
    recovery_code?: string;
  }): Promise<{ enabled: false; method: null; recovery_codes_remaining: number }> {
    return request("/me/two-factor/disable", {
      method: "POST",
      body: JSON.stringify(params),
    });
  },

  async startTwoFactorSwitch(params: {
    target_method: TwoFactorMethod;
    current_password: string;
    code?: string;
    recovery_code?: string;
  }): Promise<{
    target_method: TwoFactorMethod;
    manual_key?: string;
    otpauth_uri?: string;
    qr_svg_data_uri?: string;
    masked_email?: string | null;
    expires_at?: string | null;
    resend_available_at?: string | null;
  }> {
    return request("/me/two-factor/switch/start", {
      method: "POST",
      body: JSON.stringify(params),
    });
  },

  async confirmTwoFactorSwitch(code: string): Promise<{
    enabled: true;
    method: TwoFactorMethod;
  }> {
    return request("/me/two-factor/switch/confirm", {
      method: "POST",
      body: JSON.stringify({ code }),
    });
  },

  async cancelPendingTwoFactor(): Promise<{ message: string }> {
    return request("/me/two-factor/pending", { method: "DELETE" });
  },

  async regenerateRecoveryCodes(params: {
    current_password: string;
    code?: string;
    recovery_code?: string;
  }): Promise<{ recovery_codes: string[]; recovery_codes_remaining: number }> {
    return request("/me/two-factor/recovery-codes/regenerate", {
      method: "POST",
      body: JSON.stringify(params),
    });
  },

  async logout(): Promise<void> {
    try {
      await request<{ message: string }>("/logout", {
        method: "POST",
      });
    } catch {
      // Ignore network errors or unauthenticated state on logout
    }
  },

  async getMe(): Promise<MeResponse> {
    return request<MeResponse>("/me");
  },

  async stopImpersonation(): Promise<{ user: User; message?: string }> {
    return request<{ user: User; message?: string }>("/impersonation/stop", {
      method: "POST",
    });
  },

  async forgotPassword(email: string): Promise<{ message: string }> {
    return request<{ message: string }>("/forgot-password", {
      method: "POST",
      body: JSON.stringify({ email }),
    });
  },

  async resetPassword(params: {
    token: string;
    email: string;
    password: string;
    password_confirmation: string;
  }): Promise<{ message: string }> {
    return request<{ message: string }>("/reset-password", {
      method: "POST",
      body: JSON.stringify(params),
    });
  },

  async verifyEmail(params: {
    id: number;
    hash: string;
    expires: number;
    signature: string;
  }): Promise<{ message: string }> {
    return request<{ message: string }>("/email/verify", {
      method: "POST",
      body: JSON.stringify(params),
    });
  },

  async resendVerificationEmail(email: string): Promise<{ message: string }> {
    return request<{ message: string }>("/email/resend-verification", {
      method: "POST",
      body: JSON.stringify({ email }),
    });
  },

  async updateProfile(params: {
    name: string;
    email: string;
    current_password?: string;
    password?: string;
    password_confirmation?: string;
    two_factor_code?: string;
    recovery_code?: string;
  }): Promise<{ message: string; user: User }> {
    return request<{ message: string; user: User }>("/me", {
      method: "PUT",
      body: JSON.stringify(params),
    });
  },
};
