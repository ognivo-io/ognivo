"use client";

import React, { useEffect } from "react";
import { useRouter } from "next/navigation";
import { useAuth } from "@/lib/auth/AuthContext";
import { SetupWizardView } from "@/components/setup/SetupWizardView";

export default function AdminSetupPage() {
  const router = useRouter();
  const { authLoading, isAdmin, user, showSetupWizardNav } = useAuth();

  useEffect(() => {
    if (!authLoading && user && (!isAdmin || !showSetupWizardNav)) {
      router.replace("/instances");
    }
  }, [authLoading, user, isAdmin, showSetupWizardNav, router]);

  if (authLoading || !user || !isAdmin || !showSetupWizardNav) {
    return null;
  }

  return <SetupWizardView />;
}
