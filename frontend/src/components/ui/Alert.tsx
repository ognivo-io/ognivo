import React from "react";
import { AlertCircle, AlertTriangle, CheckCircle2, Info } from "lucide-react";

export type AlertVariant = "error" | "warning" | "success" | "info";

export interface AlertProps {
  variant?: AlertVariant;
  title?: React.ReactNode;
  icon?: React.ReactNode | false;
  size?: "sm" | "md";
  className?: string;
  children?: React.ReactNode;
}

const VARIANT_CLASSES: Record<AlertVariant, string> = {
  error:
    "bg-red-500/10 border border-red-500/25 text-red-700 dark:text-red-400",
  warning:
    "bg-amber-500/10 border border-amber-500/25 text-amber-800 dark:text-amber-300",
  success:
    "bg-emerald-500/10 border border-emerald-500/25 text-emerald-700 dark:text-emerald-300",
  info:
    "bg-blue-500/10 border border-blue-500/25 text-blue-700 dark:text-blue-300",
};

const DEFAULT_ICONS: Record<AlertVariant, React.ReactNode> = {
  error: <AlertCircle className="w-4 h-4 shrink-0 mt-0.5" />,
  warning: <AlertTriangle className="w-4 h-4 shrink-0 mt-0.5" />,
  success: <CheckCircle2 className="w-4 h-4 shrink-0 mt-0.5" />,
  info: <Info className="w-4 h-4 shrink-0 mt-0.5" />,
};

export function Alert({
  variant = "info",
  title,
  icon,
  size = "sm",
  className = "",
  children,
}: AlertProps) {
  if (!title && (children === null || children === undefined || children === false || children === "")) {
    return null;
  }

  const padding = size === "md" ? "p-3.5" : "p-3";
  const resolvedIcon = icon === false ? null : (icon ?? DEFAULT_ICONS[variant]);

  return (
    <div
      role={variant === "error" ? "alert" : "status"}
      className={`rounded-xl text-xs leading-relaxed ${padding} ${VARIANT_CLASSES[variant]} ${className}`.trim()}
    >
      <div className="flex items-start gap-2">
        {resolvedIcon}
        <div className="min-w-0 flex-1 space-y-0.5">
          {title && <p className="font-semibold">{title}</p>}
          {children && <div>{children}</div>}
        </div>
      </div>
    </div>
  );
}
