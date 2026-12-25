import { type LucideIcon } from "lucide-react";
import {
  type RowActionSeverity,
  type SplittableAction,
} from "./splitRowActions";

export type { RowActionSeverity, SplittableAction };

export type RowActionTone = "neutral" | "info" | "accent" | "success";

export type RowActionBadgeTone = "amber" | "red" | "blue";

export interface RowAction extends SplittableAction {
  label: string;
  icon: LucideIcon;
  onSelect: () => void;
  tone?: RowActionTone;
  badge?: number | string;
  badgeTone?: RowActionBadgeTone;
  disabled?: boolean;
  disabledReason?: string;
  loading?: boolean;
}
