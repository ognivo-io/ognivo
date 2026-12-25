import test from "node:test";
import assert from "node:assert/strict";
import {
  buildRestoreConfirmMessage,
  getNewerSnapshotsToDiscard,
  isExperimentalLxdHost,
  isValidMountPath,
  isValidVolumeLabel,
  isVolumeEligibleHost,
  maxVolumeSizeForHost,
  requiresStopToResize,
} from "../../../src/lib/storage/volumeHelpers.ts";

test("isValidVolumeLabel validates lowercase alphanumeric labels with hyphens", () => {
  assert.equal(isValidVolumeLabel("data-vol-1"), true);
  assert.equal(isValidVolumeLabel("ab"), false);
  assert.equal(isValidVolumeLabel("-bad"), false);
  assert.equal(isValidVolumeLabel("bad-"), false);
  assert.equal(isValidVolumeLabel("bad_label"), false);
});

test("isValidMountPath rejects traversal and OS denylist paths", () => {
  assert.equal(isValidMountPath("/mnt/data"), true);
  assert.equal(isValidMountPath("/srv/app-data/"), true);
  assert.equal(isValidMountPath("relative/path"), false);
  assert.equal(isValidMountPath("/mnt/../etc"), false);
  assert.equal(isValidMountPath("/"), false);
  assert.equal(isValidMountPath("/etc"), false);
  assert.equal(isValidMountPath("/etc/ssh"), false);
  assert.equal(isValidMountPath("/var/run/docker"), false);
});

test("isVolumeEligibleHost and maxVolumeSizeForHost filter eligible nodes", () => {
  const host = {
    id: 1,
    name: "node-1",
    driver: "incus",
    is_active: true,
    status: "ok",
    volumes_supported: true,
    max_volume_gb: { block: 500, filesystem: 300 },
  };
  assert.equal(isVolumeEligibleHost(host), true);
  assert.equal(maxVolumeSizeForHost(host, "block"), 500);
  assert.equal(maxVolumeSizeForHost(host, "filesystem"), 300);
  assert.equal(isVolumeEligibleHost({ ...host, volumes_supported: false }), false);
});

test("requiresStopToResize enforces D11 for attached block volumes only", () => {
  assert.equal(requiresStopToResize("block", "running"), true);
  assert.equal(requiresStopToResize("block", "stopped"), false);
  assert.equal(requiresStopToResize("block", null), false);
  assert.equal(requiresStopToResize("filesystem", "running"), false);
});

test("isExperimentalLxdHost detects lxd driver", () => {
  assert.equal(isExperimentalLxdHost("lxd"), true);
  assert.equal(isExperimentalLxdHost("LXD"), true);
  assert.equal(isExperimentalLxdHost("incus"), false);
});

test("getNewerSnapshotsToDiscard returns newer snapshot names only when discard flag is true", () => {
  assert.deepEqual(getNewerSnapshotsToDiscard(null), []);
  assert.deepEqual(
    getNewerSnapshotsToDiscard({ will_discard_newer_snapshots: false, newer_snapshots_to_discard: ["snap-2"] }),
    []
  );
  assert.deepEqual(
    getNewerSnapshotsToDiscard({ will_discard_newer_snapshots: true, newer_snapshots_to_discard: ["snap-3", "snap-2"] }),
    ["snap-3", "snap-2"]
  );
});

test("buildRestoreConfirmMessage appends optional notices conditionally", () => {
  assert.equal(buildRestoreConfirmMessage("Base.", null), "Base.");
  assert.equal(buildRestoreConfirmMessage("Base.", null, undefined, "   "), "Base.");
  assert.equal(buildRestoreConfirmMessage("Base.", "Root-only notice."), "Base. Root-only notice.");
  assert.equal(
    buildRestoreConfirmMessage("Base.", "Root-only notice.", "Will delete: snap-2."),
    "Base. Root-only notice. Will delete: snap-2."
  );
  assert.equal(
    buildRestoreConfirmMessage("Base.", null, "Will delete: snap-2."),
    "Base. Will delete: snap-2."
  );
});
