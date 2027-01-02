import { describe, it } from "node:test";
import assert from "node:assert/strict";
import {
  buildAutoSnapshotPayload,
  hasActiveAutoSnapshots,
  validateAutoSnapshotPolicy,
} from "../../../src/lib/plans/autoSnapshots.ts";

describe("autoSnapshots helpers", () => {
  it("returns null policy fields when disabled", () => {
    const result = validateAutoSnapshotPolicy({
      enabled: false,
      frequency: "daily",
      retention: "3",
    });

    assert.deepEqual(result, {
      valid: true,
      frequency: null,
      retention: null,
    });
    assert.deepEqual(
      buildAutoSnapshotPayload({ enabled: false, frequency: "daily", retention: 5 }),
      {
        auto_snapshot_frequency: null,
        auto_snapshot_retention: null,
      }
    );
  });

  it("validates daily and weekly policies within 1..14", () => {
    assert.deepEqual(
      validateAutoSnapshotPolicy({ enabled: true, frequency: "daily", retention: "1" }),
      { valid: true, frequency: "daily", retention: 1 }
    );
    assert.deepEqual(
      validateAutoSnapshotPolicy({ enabled: true, frequency: "weekly", retention: 14 }),
      { valid: true, frequency: "weekly", retention: 14 }
    );
  });

  it("rejects out-of-range retention and invalid frequency", () => {
    assert.deepEqual(
      validateAutoSnapshotPolicy({ enabled: true, frequency: "daily", retention: "0" }),
      { valid: false, reason: "retention" }
    );
    assert.deepEqual(
      validateAutoSnapshotPolicy({ enabled: true, frequency: "daily", retention: "15" }),
      { valid: false, reason: "retention" }
    );
    assert.deepEqual(
      validateAutoSnapshotPolicy({ enabled: true, frequency: "hourly", retention: "3" }),
      { valid: false, reason: "frequency" }
    );
  });

  it("detects active auto snapshot policies", () => {
    assert.equal(hasActiveAutoSnapshots(null), false);
    assert.equal(
      hasActiveAutoSnapshots({ auto_snapshot_frequency: null, auto_snapshot_retention: null }),
      false
    );
    assert.equal(
      hasActiveAutoSnapshots({ auto_snapshot_frequency: "daily", auto_snapshot_retention: 3 }),
      true
    );
  });
});
