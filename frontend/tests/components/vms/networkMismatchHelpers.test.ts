import { describe, it } from "node:test";
import assert from "node:assert/strict";
import {
  formatMismatchTooltip,
  resolveObservedAddress,
} from "../../../src/components/vms/networkMismatchHelpers.ts";

describe("networkMismatchHelpers", () => {
  it("resolves observed address from entry, primary, or top-level field", () => {
    assert.equal(
      resolveObservedAddress({ entryObserved: "10.241.79.40", primaryObserved: "10.241.79.41", topLevelObserved: "10.241.79.42" }),
      "10.241.79.40"
    );
    assert.equal(
      resolveObservedAddress({ entryObserved: null, primaryObserved: "10.241.79.41", topLevelObserved: "10.241.79.42" }),
      "10.241.79.41"
    );
    assert.equal(
      resolveObservedAddress({ entryObserved: undefined, primaryObserved: "", topLevelObserved: "10.241.79.42" }),
      "10.241.79.42"
    );
    assert.equal(
      resolveObservedAddress({ entryObserved: null, primaryObserved: null, topLevelObserved: null }),
      null
    );
  });

  it("formats mismatch tooltip with expected and observed addresses when available", () => {
    const template = "Expected {expected}, observed {observed}.";
    const fallback = "Reported address does not match allocated IP.";

    assert.equal(
      formatMismatchTooltip("10.241.79.50", "10.241.79.40", template, fallback),
      "Expected 10.241.79.50, observed 10.241.79.40."
    );
    assert.equal(
      formatMismatchTooltip("10.241.79.50", null, template, fallback),
      fallback
    );
  });
});
