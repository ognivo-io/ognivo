/**
 * Unified API Client for LXD / Incus Control Plane.
 *
 * Provides a modular, domain-driven API structure while preserving
 * seamless backward compatibility for existing component imports.
 */

import { authApi } from "./auth";
import { vmsApi } from "./vms";
import { snapshotsApi } from "./snapshots";
import { networkingApi } from "./networking";
import { quotasApi } from "./quotas";
import { hostsApi } from "./hosts";
import { adminApi } from "./admin";
import { imagesApi } from "./images";
import { auditApi } from "./audit";
import { vpsPlansApi } from "./vpsPlans";
import { sshKeysApi } from "./sshKeys";
import { integrationsApi } from "./integrations";
import { driftApi } from "./drift";
import { storagePoolsApi } from "./storagePools";
import { volumesApi } from "./volumes";
import { setupApi } from "./setup";

export * from "./types";
export * from "./client";
export * from "./auth";
export * from "./vms";
export * from "./snapshots";
export * from "./networking";
export * from "./quotas";
export * from "./hosts";
export * from "./admin";
export * from "./images";
export * from "./audit";
export * from "./vpsPlans";
export * from "./sshKeys";
export * from "./integrations";
export * from "./drift";
export * from "./storagePools";
export * from "./volumes";
export * from "./setup";

/**
 * Global API Client object maintaining complete backward compatibility.
 */
export const api = {
  ...authApi,
  ...vmsApi,
  ...snapshotsApi,
  ...networkingApi,
  ...quotasApi,
  ...hostsApi,
  ...adminApi,
  ...imagesApi,
  ...auditApi,
  ...vpsPlansApi,
  ...sshKeysApi,
  ...integrationsApi,
  ...driftApi,
  ...storagePoolsApi,
  ...volumesApi,
  ...setupApi,
};
