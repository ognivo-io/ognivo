"use client";

import React from "react";
import { useAuth } from "@/lib/auth/AuthContext";
import { useDashboard } from "@/components/layout/DashboardContext";
import { StorageVolumesTab } from "@/components/storage/StorageVolumesTab";
import { isVolumeQuotaEnabled } from "@/components/quotas/quotaLimitsForm";

export default function StoragePage() {
  const { user, isAdmin } = useAuth();
  const { hosts, vms, quotaData } = useDashboard();
  const canCreate = isAdmin || quotaData === null || isVolumeQuotaEnabled(quotaData.quota);

  return (
    <StorageVolumesTab
      isAdmin={isAdmin}
      userId={user?.id}
      hosts={hosts}
      vms={vms}
      canCreate={canCreate}
    />
  );
}
