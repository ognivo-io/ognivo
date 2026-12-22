"use client";

import React, { useState, useEffect } from "react";
import { X, User as UserIcon, Lock, Mail, Loader2, CheckCircle2, Eye, EyeOff, ShieldCheck } from "lucide-react";
import { api, User } from "@/lib/api";
import { useI18n } from "@/lib/i18n/I18nContext";
import { useModalEscape } from "@/lib/hooks/useModalEscape";
import { normalizeOtpCode, normalizeRecoveryCode } from "@/lib/auth/twoFactorHelpers";
import { TwoFactorSettingsSection } from "./twoFactor/TwoFactorSettingsSection";

interface ProfileModalProps {
  user: User;
  impersonating?: boolean;
  onClose: () => void;
  onSuccess: (updatedUser: User) => void;
}

export function ProfileModal({ user, impersonating = false, onClose, onSuccess }: ProfileModalProps) {
  const { t } = useI18n();

  const [activeTab, setActiveTab] = useState<"profile" | "security">("profile");
  const [name, setName] = useState(user.name);
  const [email, setEmail] = useState(user.email);
  const [currentPassword, setCurrentPassword] = useState("");
  const [password, setPassword] = useState("");
  const [passwordConfirmation, setPasswordConfirmation] = useState("");
  const [twoFactorCode, setTwoFactorCode] = useState("");
  const [useRecovery, setUseRecovery] = useState(false);
  const [sendingEmailCode, setSendingEmailCode] = useState(false);
  const [emailCodeNotice, setEmailCodeNotice] = useState<string | null>(null);
  const [showCurrentPassword, setShowCurrentPassword] = useState(false);
  const [showPassword, setShowPassword] = useState(false);
  const [showPasswordConfirmation, setShowPasswordConfirmation] = useState(false);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState<string | null>(null);

  useModalEscape(onClose, !loading);

  useEffect(() => {
    queueMicrotask(() => {
      setName(user.name);
      setEmail(user.email);
      setCurrentPassword("");
      setPassword("");
      setPasswordConfirmation("");
      setTwoFactorCode("");
      setUseRecovery(false);
      setEmailCodeNotice(null);
      setError(null);
      setLoading(false);
    });
  }, [user]);

  const emailChanged = email.trim().toLowerCase() !== user.email.trim().toLowerCase();
  const passwordChanged = password.length > 0;
  const requiresTwoFactor = !impersonating && Boolean(user.two_factor_enabled) && (emailChanged || passwordChanged);

  const handleSendEmailCode = async () => {
    setError(null);
    setEmailCodeNotice(null);
    setSendingEmailCode(true);
    try {
      await api.requestSensitiveActionEmailCode();
      setEmailCodeNotice(t("twoFactorCodeSent"));
    } catch (err: unknown) {
      setError(err instanceof Error ? err.message : t("twoFactorUnknownError"));
    } finally {
      setSendingEmailCode(false);
    }
  };

  const handleRefreshUser = async () => {
    try {
      const me = await api.getMe();
      onSuccess(me.user);
    } catch {
      // Ignore refresh errors; user state will update on next fetch
    }
  };

  const handleSubmit = async (e: React.FormEvent) => {
    e.preventDefault();
    setError(null);

    if (password && password !== passwordConfirmation) {
      setError("New passwords do not match.");
      return;
    }

    try {
      setLoading(true);
      const res = await api.updateProfile({
        name,
        email,
        current_password: currentPassword || undefined,
        password: password || undefined,
        password_confirmation: passwordConfirmation || undefined,
        ...(requiresTwoFactor
          ? useRecovery
            ? { recovery_code: normalizeRecoveryCode(twoFactorCode) }
            : { two_factor_code: normalizeOtpCode(twoFactorCode) }
          : {}),
      });

      onSuccess(res.user);
      onClose();
    } catch (err: unknown) {
      if (err instanceof Error) {
        setError(err.message);
      } else {
        setError("An unexpected error occurred while updating profile.");
      }
    } finally {
      setLoading(false);
    }
  };

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/60 backdrop-blur-sm animate-fadeIn">
      <div className="relative w-full max-w-lg bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-800 rounded-3xl p-6 sm:p-8 shadow-2xl overflow-y-auto max-h-[92vh] transition-colors">
        <div className="flex items-center justify-between pb-4 mb-4 border-b border-gray-100 dark:border-gray-800">
          <div className="flex items-center space-x-3">
            <div className="p-2.5 rounded-2xl bg-blue-500/10 text-blue-600 dark:text-blue-400">
              {activeTab === "security" ? <ShieldCheck className="w-6 h-6" /> : <UserIcon className="w-6 h-6" />}
            </div>
            <div>
              <h2 className="text-xl font-bold text-gray-900 dark:text-white tracking-tight">
                {activeTab === "security" ? t("twoFactorTitle") : t("editProfile")}
              </h2>
              <p className="text-xs text-gray-500 dark:text-gray-400">{t("profileSubtitle")}</p>
            </div>
          </div>
          <button
            onClick={onClose}
            className="p-2 rounded-xl text-gray-400 hover:text-gray-600 dark:hover:text-gray-200 hover:bg-gray-100 dark:hover:bg-gray-800 transition"
          >
            <X className="w-5 h-5" />
          </button>
        </div>

        {!impersonating && (
          <div className="flex border-b border-gray-100 dark:border-gray-800 mb-5">
            <button
              type="button"
              onClick={() => setActiveTab("profile")}
              className={`px-4 py-2.5 text-xs font-semibold border-b-2 transition cursor-pointer ${
                activeTab === "profile"
                  ? "border-blue-600 text-blue-600 dark:text-blue-400"
                  : "border-transparent text-gray-500 dark:text-gray-400 hover:text-gray-700 dark:hover:text-gray-200"
              }`}
            >
              {t("twoFactorProfileTabLabel")}
            </button>
            <button
              type="button"
              onClick={() => setActiveTab("security")}
              data-testid="profile-tab-security-2fa"
              className={`inline-flex items-center space-x-1.5 px-4 py-2.5 text-xs font-semibold border-b-2 transition cursor-pointer ${
                activeTab === "security"
                  ? "border-blue-600 text-blue-600 dark:text-blue-400"
                  : "border-transparent text-gray-500 dark:text-gray-400 hover:text-gray-700 dark:hover:text-gray-200"
              }`}
            >
              <ShieldCheck className="w-3.5 h-3.5" />
              <span>{t("twoFactorTabLabel")}</span>
            </button>
          </div>
        )}

        {activeTab === "security" && !impersonating ? (
          <TwoFactorSettingsSection onStatusChanged={() => void handleRefreshUser()} />
        ) : (
          <>
            {error && (
              <div className="mb-5 p-3.5 rounded-xl bg-red-500/10 border border-red-500/20 text-xs text-red-600 dark:text-red-400">
                {error}
              </div>
            )}

            <form onSubmit={handleSubmit} className="space-y-4">
              <div>
                <label className="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1.5">
                  {t("fullName")}
                </label>
                <div className="relative">
                  <input
                    type="text"
                    required
                    value={name}
                    onChange={(e) => setName(e.target.value)}
                    className="w-full pl-10 pr-4 py-2.5 rounded-xl bg-gray-50 dark:bg-gray-800/60 border border-gray-200 dark:border-gray-700 text-sm text-gray-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-blue-500/50"
                  />
                  <UserIcon className="w-4 h-4 text-gray-400 absolute left-3.5 top-3" />
                </div>
              </div>

              <div>
                <label className="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1.5">
                  {t("emailAddress")}
                </label>
                <div className="relative">
                  <input
                    type="email"
                    required
                    value={email}
                    onChange={(e) => setEmail(e.target.value)}
                    className="w-full pl-10 pr-4 py-2.5 rounded-xl bg-gray-50 dark:bg-gray-800/60 border border-gray-200 dark:border-gray-700 text-sm text-gray-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-blue-500/50"
                  />
                  <Mail className="w-4 h-4 text-gray-400 absolute left-3.5 top-3" />
                </div>
              </div>

              <div className="pt-2 border-t border-gray-100 dark:border-gray-800">
                <label className="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1.5">
                  {t("currentPassword")}
                </label>
                <div className="relative">
                  <input
                    type={showCurrentPassword ? "text" : "password"}
                    placeholder="••••••••"
                    value={currentPassword}
                    onChange={(e) => setCurrentPassword(e.target.value)}
                    className="w-full pl-10 pr-10 py-2.5 rounded-xl bg-gray-50 dark:bg-gray-800/60 border border-gray-200 dark:border-gray-700 text-sm text-gray-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-blue-500/50"
                  />
                  <Lock className="w-4 h-4 text-gray-400 absolute left-3.5 top-3" />
                  <button
                    type="button"
                    onClick={() => setShowCurrentPassword(!showCurrentPassword)}
                    title={showCurrentPassword ? t("hidePassword") : t("showPassword")}
                    className="p-1 rounded-lg text-gray-400 hover:text-gray-600 dark:hover:text-gray-200 absolute right-2.5 top-2.5 transition"
                  >
                    {showCurrentPassword ? <EyeOff className="w-4 h-4" /> : <Eye className="w-4 h-4" />}
                  </button>
                </div>
              </div>

              <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                  <label className="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1.5">
                    {t("newPassword")}
                  </label>
                  <div className="relative">
                    <input
                      type={showPassword ? "text" : "password"}
                      placeholder="••••••••"
                      value={password}
                      onChange={(e) => setPassword(e.target.value)}
                      className="w-full pl-3.5 pr-10 py-2.5 rounded-xl bg-gray-50 dark:bg-gray-800/60 border border-gray-200 dark:border-gray-700 text-sm text-gray-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-blue-500/50"
                    />
                    <button
                      type="button"
                      onClick={() => setShowPassword(!showPassword)}
                      title={showPassword ? t("hidePassword") : t("showPassword")}
                      className="p-1 rounded-lg text-gray-400 hover:text-gray-600 dark:hover:text-gray-200 absolute right-2.5 top-2.5 transition"
                    >
                      {showPassword ? <EyeOff className="w-4 h-4" /> : <Eye className="w-4 h-4" />}
                    </button>
                  </div>
                </div>

                <div>
                  <label className="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1.5">
                    {t("confirmPassword")}
                  </label>
                  <div className="relative">
                    <input
                      type={showPasswordConfirmation ? "text" : "password"}
                      placeholder="••••••••"
                      value={passwordConfirmation}
                      onChange={(e) => setPasswordConfirmation(e.target.value)}
                      className="w-full pl-3.5 pr-10 py-2.5 rounded-xl bg-gray-50 dark:bg-gray-800/60 border border-gray-200 dark:border-gray-700 text-sm text-gray-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-blue-500/50"
                    />
                    <button
                      type="button"
                      onClick={() => setShowPasswordConfirmation(!showPasswordConfirmation)}
                      title={showPasswordConfirmation ? t("hidePassword") : t("showPassword")}
                      className="p-1 rounded-lg text-gray-400 hover:text-gray-600 dark:hover:text-gray-200 absolute right-2.5 top-2.5 transition"
                    >
                      {showPasswordConfirmation ? <EyeOff className="w-4 h-4" /> : <Eye className="w-4 h-4" />}
                    </button>
                  </div>
                </div>
              </div>

              {requiresTwoFactor && (
                <div className="p-3.5 rounded-2xl border border-blue-500/30 bg-blue-500/5 space-y-2.5">
                  <div className="space-y-0.5">
                    <p className="text-xs font-semibold text-gray-900 dark:text-white">
                      {t("twoFactorProfileGuardTitle")}
                    </p>
                    <p className="text-[11px] text-gray-600 dark:text-gray-400">
                      {t("twoFactorProfileGuardHint")}
                    </p>
                  </div>
                  <div className="flex items-center justify-between">
                    <label className="text-xs font-medium text-gray-700 dark:text-gray-300">
                      {useRecovery ? t("twoFactorRecoveryCodeLabel") : t("twoFactorCodeLabel")}
                    </label>
                    <button
                      type="button"
                      onClick={() => {
                        setUseRecovery((prev) => !prev);
                        setTwoFactorCode("");
                      }}
                      className="text-[11px] text-blue-600 dark:text-blue-400 hover:underline cursor-pointer"
                    >
                      {useRecovery ? t("twoFactorUseVerificationCode") : t("twoFactorUseRecoveryCode")}
                    </button>
                  </div>
                  <input
                    type="text"
                    required
                    autoComplete="one-time-code"
                    value={twoFactorCode}
                    onChange={(e) => setTwoFactorCode(e.target.value)}
                    placeholder={useRecovery ? "XXXX-XXXX-XXXX" : "000000"}
                    className="w-full px-3.5 py-2 rounded-xl bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700 text-sm font-mono text-gray-900 dark:text-white"
                  />
                  {user.two_factor_method === "email" && !useRecovery && (
                    <button
                      type="button"
                      disabled={sendingEmailCode}
                      onClick={handleSendEmailCode}
                      className="inline-flex items-center space-x-1 text-[11px] text-blue-600 dark:text-blue-400 hover:underline cursor-pointer"
                    >
                      <Mail className="w-3 h-3" />
                      <span>{t("twoFactorSendEmailCodeButton")}</span>
                    </button>
                  )}
                  {emailCodeNotice && (
                    <p className="text-[11px] text-emerald-600 dark:text-emerald-400">{emailCodeNotice}</p>
                  )}
                </div>
              )}

              <div className="flex items-center justify-end space-x-3 pt-4 border-t border-gray-100 dark:border-gray-800">
                <button
                  type="button"
                  onClick={onClose}
                  disabled={loading}
                  className="px-4 py-2.5 rounded-xl text-xs font-medium text-gray-600 dark:text-gray-400 hover:bg-gray-100 dark:hover:bg-gray-800 transition"
                >
                  {t("cancel")}
                </button>
                <button
                  type="submit"
                  disabled={loading}
                  className="flex items-center space-x-2 px-5 py-2.5 rounded-xl bg-blue-600 hover:bg-blue-500 text-white text-xs font-semibold shadow-md shadow-blue-500/20 transition disabled:opacity-50"
                >
                  {loading ? <Loader2 className="w-4 h-4 animate-spin" /> : <CheckCircle2 className="w-4 h-4" />}
                  <span>{t("saveProfile")}</span>
                </button>
              </div>
            </form>
          </>
        )}
      </div>
    </div>
  );
}
