"use client";

import React, { useState, useEffect, useCallback } from "react";
import { X, ShieldCheck, CheckCircle2, XCircle, AlertTriangle, RefreshCw, Loader2 } from "lucide-react";
import { api, IpPool, PreflightCheck } from "@/lib/api";
import { useI18n } from "@/lib/i18n/I18nContext";
import { useModalEscape } from "@/lib/hooks/useModalEscape";

interface PreflightModalProps {
  pool: IpPool;
  onClose: () => void;
}

export function PreflightModal({ pool, onClose }: PreflightModalProps) {
  const { t } = useI18n();

  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [result, setResult] = useState<{ ok: boolean; checks: PreflightCheck[] } | null>(null);

  useModalEscape(onClose, !loading);

  const runPreflight = useCallback(async () => {
    try {
      setLoading(true);
      setError(null);
      const res = await api.adminPreflightIpPool(pool.id);
      setResult(res);
    } catch (err: unknown) {
      if (err instanceof Error) {
        setError(err.message);
      } else {
        setError(t("preflightGenericError"));
      }
    } finally {
      setLoading(false);
    }
  }, [pool.id, t]);

  useEffect(() => {
    let ignore = false;
    queueMicrotask(() => {
      if (!ignore) {
        void runPreflight();
      }
    });
    return () => {
      ignore = true;
    };
  }, [runPreflight]);

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/60 backdrop-blur-sm animate-fadeIn">
      <div className="relative w-full max-w-lg bg-white dark:bg-gray-900 border border-gray-200 dark:border-gray-800 rounded-3xl shadow-2xl flex flex-col overflow-hidden max-h-[90vh] transition-colors">
        <div className="flex-shrink-0 flex items-center justify-between px-6 sm:px-8 pt-6 sm:pt-8 pb-4 border-b border-gray-100 dark:border-gray-800">
          <div className="flex items-center space-x-3">
            <div className="p-2.5 rounded-2xl bg-teal-500/10 text-teal-600 dark:text-teal-400">
              <ShieldCheck className="w-6 h-6" />
            </div>
            <div>
              <h2 className="text-xl font-bold text-gray-900 dark:text-white tracking-tight">{t("preflightTitle")}</h2>
              <p className="text-xs text-gray-500 dark:text-gray-400">
                {pool.name} ({pool.cidr || pool.subnet})
              </p>
            </div>
          </div>
          <button
            onClick={onClose}
            className="p-2 rounded-xl text-gray-400 hover:text-gray-600 dark:hover:text-gray-200 hover:bg-gray-100 dark:hover:bg-gray-800 transition"
          >
            <X className="w-5 h-5" />
          </button>
        </div>

        <div className="flex-1 min-h-0 overflow-y-auto px-6 sm:px-8 pb-6 sm:pb-8 pt-6">
        {error && (
          <div className="mb-5 p-3.5 rounded-xl bg-red-500/10 border border-red-500/20 text-xs text-red-600 dark:text-red-400">
            {error}
          </div>
        )}

        {loading ? (
          <div className="py-12 text-center">
            <Loader2 className="w-8 h-8 text-teal-500 animate-spin mx-auto mb-3" />
            <p className="text-sm font-medium text-gray-700 dark:text-gray-300">
              {t("preflightRunning")}
            </p>
            <p className="text-xs text-gray-400 mt-1">{t("preflightVerifyingHostSubtitle")}</p>
          </div>
        ) : result ? (
          <div className="space-y-4">
            {/* Status Banner */}
            <div
              className={`p-4 rounded-2xl border flex items-center space-x-3 ${
                result.ok
                  ? "bg-emerald-500/10 border-emerald-500/20 text-emerald-700 dark:text-emerald-300"
                  : "bg-red-500/10 border-red-500/20 text-red-700 dark:text-red-300"
              }`}
            >
              {result.ok ? (
                <CheckCircle2 className="w-5 h-5 text-emerald-500 flex-shrink-0" />
              ) : (
                <XCircle className="w-5 h-5 text-red-500 flex-shrink-0" />
              )}
              <div>
                <p className="text-sm font-semibold">
                  {result.ok ? t("preflightPassed") : t("preflightFailed")}
                </p>
                <p className="text-xs opacity-90 mt-0.5">
                  {result.ok
                    ? result.checks.some((c) => c.advisory)
                      ? t("preflightPassedWithAdvisories")
                      : t("preflightPassedDesc")
                    : t("preflightFailedDesc")}
                </p>
              </div>
            </div>

            {/* Checklist */}
            <div className="space-y-2.5">
              {result.checks.map((chk, idx) => {
                const isAdvisory = Boolean(chk.advisory);
                return (
                  <div
                    key={idx}
                    className={`p-3.5 rounded-xl border ${
                      isAdvisory
                        ? "bg-amber-500/10 border-amber-500/30"
                        : "bg-gray-50 dark:bg-gray-800/40 border-gray-200 dark:border-gray-700/60"
                    }`}
                  >
                    <div className="flex items-start space-x-3">
                      {isAdvisory ? (
                        <AlertTriangle className="w-4 h-4 text-amber-500 flex-shrink-0 mt-0.5" />
                      ) : chk.ok ? (
                        <CheckCircle2 className="w-4 h-4 text-emerald-500 flex-shrink-0 mt-0.5" />
                      ) : (
                        <XCircle className="w-4 h-4 text-red-500 flex-shrink-0 mt-0.5" />
                      )}
                      <div className="flex-1">
                        <div className="flex items-center justify-between gap-2">
                          <span className="text-xs font-semibold text-gray-900 dark:text-white">{chk.name}</span>
                          {isAdvisory ? (
                            <span className="text-[10px] px-2 py-0.5 rounded-full font-mono font-semibold uppercase bg-amber-500/15 text-amber-700 dark:text-amber-300 border border-amber-500/30">
                              {t("preflightAdvisoryBadge")}
                            </span>
                          ) : (
                            <span
                              className={`text-[10px] px-2 py-0.5 rounded-full font-mono font-medium ${
                                chk.ok
                                  ? "bg-emerald-500/10 text-emerald-600 dark:text-emerald-400"
                                  : "bg-red-500/10 text-red-600 dark:text-red-400"
                              }`}
                            >
                              {chk.ok ? t("preflightPassBadge") : t("preflightFailBadge")}
                            </span>
                          )}
                        </div>
                        <p
                          className={`text-[11px] mt-1 leading-relaxed ${
                            isAdvisory
                              ? "text-amber-800 dark:text-amber-200/90"
                              : "text-gray-500 dark:text-gray-400"
                          }`}
                        >
                          {chk.hint}
                        </p>
                      </div>
                    </div>
                  </div>
                );
              })}
            </div>
          </div>
        ) : null}

        <div className="flex items-center justify-between pt-5 mt-6 border-t border-gray-100 dark:border-gray-800">
          <button
            type="button"
            onClick={runPreflight}
            disabled={loading}
            className="flex items-center space-x-1.5 px-3.5 py-2 rounded-xl text-xs font-medium text-gray-700 dark:text-gray-300 hover:bg-gray-100 dark:hover:bg-gray-800 transition disabled:opacity-50"
          >
            <RefreshCw className={`w-3.5 h-3.5 ${loading ? "animate-spin" : ""}`} />
            <span>{t("preflightRerun")}</span>
          </button>

          <button
            type="button"
            onClick={onClose}
            className="px-5 py-2 rounded-xl bg-gray-200 dark:bg-gray-800 text-gray-800 dark:text-gray-200 text-xs font-semibold hover:bg-gray-300 dark:hover:bg-gray-700 transition"
          >
            {t("cancel")}
          </button>
        </div>
        </div>
      </div>
    </div>
  );
}
