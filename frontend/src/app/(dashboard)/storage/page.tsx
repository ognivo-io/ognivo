"use client";

import React from "react";
import { useAuth } from "@/lib/auth/AuthContext";
import { useDashboard } from "@/components/layout/DashboardContext";
import { StorageVolumesTab } from "@/components/storage/StorageVolumesTab";

export default function StoragePage() {
  const { user } = useAuth();
  const { hosts, vms } = useDashboard();

  return (
    <StorageVolumesTab
      userId={user?.id}
      hosts={hosts}
      vms={vms}
    />
  );
}
