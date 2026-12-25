import test from "node:test";
import assert from "node:assert/strict";
import {
  hasPartialVolumeQuota,
  isVolumeQuotaEnabled,
  quotaFormValueToPayload,
  quotaRecordToFormValue,
  shouldShowStorageMenu,
} from "../../../src/components/quotas/quotaLimitsForm.ts";

test("quotaRecordToFormValue defaults omitted volume quotas to 0 (disabled)", () => {
  const val = quotaRecordToFormValue({
    max_vms: 2,
    max_cpu_cores: 4,
    max_ram_mb: 4096,
    max_storage_gb: 80,
    max_ips: 1,
    max_snapshots: 3,
  });

  assert.equal(val.unlimitedVolumes, false);
  assert.equal(val.maxVolumes, 0);
  assert.equal(val.unlimitedVolumeStorage, false);
  assert.equal(val.maxVolumeStorageGb, 0);
});

test("quotaRecordToFormValue preserves 0, positive, and -1 volume quota values", () => {
  const zero = quotaRecordToFormValue(
    { max_volumes: 0, max_volume_storage_gb: 0 },
    { maxVolumes: 5, maxVolumeStorageGb: 100 }
  );
  assert.equal(zero.unlimitedVolumes, false);
  assert.equal(zero.maxVolumes, 0);
  assert.equal(zero.unlimitedVolumeStorage, false);
  assert.equal(zero.maxVolumeStorageGb, 0);

  const positive = quotaRecordToFormValue({ max_volumes: 4, max_volume_storage_gb: 250 });
  assert.equal(positive.unlimitedVolumes, false);
  assert.equal(positive.maxVolumes, 4);
  assert.equal(positive.unlimitedVolumeStorage, false);
  assert.equal(positive.maxVolumeStorageGb, 250);

  const unlimited = quotaRecordToFormValue({ max_volumes: -1, max_volume_storage_gb: -1 });
  assert.equal(unlimited.unlimitedVolumes, true);
  assert.equal(unlimited.unlimitedVolumeStorage, true);
});

test("quotaFormValueToPayload outputs 0, positive, and -1 for volume quota fields", () => {
  const disabled = quotaFormValueToPayload(
    quotaRecordToFormValue({ max_volumes: 0, max_volume_storage_gb: 0 })
  );
  assert.equal(disabled.max_volumes, 0);
  assert.equal(disabled.max_volume_storage_gb, 0);

  const positive = quotaFormValueToPayload(
    quotaRecordToFormValue({ max_volumes: 3, max_volume_storage_gb: 120 })
  );
  assert.equal(positive.max_volumes, 3);
  assert.equal(positive.max_volume_storage_gb, 120);

  const unlimited = quotaFormValueToPayload(
    quotaRecordToFormValue({ max_volumes: -1, max_volume_storage_gb: -1 })
  );
  assert.equal(unlimited.max_volumes, -1);
  assert.equal(unlimited.max_volume_storage_gb, -1);
});

test("hasPartialVolumeQuota detects mismatched volume count and storage enablement", () => {
  assert.equal(
    hasPartialVolumeQuota(quotaRecordToFormValue({ max_volumes: 0, max_volume_storage_gb: 0 })),
    false
  );
  assert.equal(
    hasPartialVolumeQuota(quotaRecordToFormValue({ max_volumes: 5, max_volume_storage_gb: 0 })),
    true
  );
  assert.equal(
    hasPartialVolumeQuota(quotaRecordToFormValue({ max_volumes: 0, max_volume_storage_gb: -1 })),
    true
  );
  assert.equal(
    hasPartialVolumeQuota(quotaRecordToFormValue({ max_volumes: 5, max_volume_storage_gb: 100 })),
    false
  );
  assert.equal(
    hasPartialVolumeQuota(quotaRecordToFormValue({ max_volumes: -1, max_volume_storage_gb: -1 })),
    false
  );
});

test("isVolumeQuotaEnabled requires both max_volumes and max_volume_storage_gb to be non-zero", () => {
  assert.equal(isVolumeQuotaEnabled(null), false);
  assert.equal(isVolumeQuotaEnabled({ max_volumes: 0, max_volume_storage_gb: 0 }), false);
  assert.equal(isVolumeQuotaEnabled({ max_volumes: 5, max_volume_storage_gb: 0 }), false);
  assert.equal(isVolumeQuotaEnabled({ max_volumes: 0, max_volume_storage_gb: 100 }), false);
  assert.equal(isVolumeQuotaEnabled({ max_volumes: 5, max_volume_storage_gb: 100 }), true);
  assert.equal(isVolumeQuotaEnabled({ max_volumes: -1, max_volume_storage_gb: -1 }), true);
  assert.equal(isVolumeQuotaEnabled({ max_volumes: -1, max_volume_storage_gb: 50 }), true);
});

test("shouldShowStorageMenu always shows for admins and checks quota or existing volumes for customers", () => {
  // Admins always see Storage
  assert.equal(shouldShowStorageMenu(true, null), true);
  assert.equal(
    shouldShowStorageMenu(true, {
      quota: { max_volumes: 0, max_volume_storage_gb: 0 },
      usage: { volumes: 0 },
    }),
    true
  );

  // Customers without loaded quota or with disabled quota and 0 volumes
  assert.equal(shouldShowStorageMenu(false, null), false);
  assert.equal(
    shouldShowStorageMenu(false, {
      quota: { max_volumes: 0, max_volume_storage_gb: 0 },
      usage: { volumes: 0 },
    }),
    false
  );
  assert.equal(
    shouldShowStorageMenu(false, {
      quota: { max_volumes: 5, max_volume_storage_gb: 0 },
      usage: { volumes: 0 },
    }),
    false
  );

  // Customers with enabled quota (finite or unlimited)
  assert.equal(
    shouldShowStorageMenu(false, {
      quota: { max_volumes: 5, max_volume_storage_gb: 100 },
      usage: { volumes: 0 },
    }),
    true
  );
  assert.equal(
    shouldShowStorageMenu(false, {
      quota: { max_volumes: -1, max_volume_storage_gb: -1 },
      usage: { volumes: 0 },
    }),
    true
  );

  // Customers with disabled or partial quota who still have existing volumes
  assert.equal(
    shouldShowStorageMenu(false, {
      quota: { max_volumes: 0, max_volume_storage_gb: 0 },
      usage: { volumes: 1 },
    }),
    true
  );
  assert.equal(
    shouldShowStorageMenu(false, {
      quota: { max_volumes: 0, max_volume_storage_gb: 100 },
      usage: { volumes: 2 },
    }),
    true
  );
});
