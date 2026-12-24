import { describe, it } from "node:test";
import assert from "node:assert/strict";
import {
  DEFAULT_COPY_FEEDBACK_MS,
  DEFAULT_COPY_KEY,
  createCopyFeedbackController,
  type CopyFeedbackTimerScheduler,
} from "../../../src/lib/hooks/useCopyFeedback.ts";

interface ScheduledTask {
  id: number;
  delayMs: number;
  callback: () => void;
  cleared: boolean;
}

function createFakeScheduler() {
  let nextId = 1;
  const tasks = new Map<number, ScheduledTask>();

  const scheduler: CopyFeedbackTimerScheduler = {
    setTimeout: (callback, delayMs) => {
      const id = nextId++;
      tasks.set(id, { id, delayMs, callback, cleared: false });
      return id;
    },
    clearTimeout: (handle) => {
      const task = tasks.get(handle as number);
      if (task) {
        task.cleared = true;
        tasks.delete(handle as number);
      }
    },
  };

  const fire = (id: number) => {
    const task = tasks.get(id);
    if (!task || task.cleared) return false;
    tasks.delete(id);
    task.callback();
    return true;
  };

  return {
    scheduler,
    tasks,
    activeCount: () => tasks.size,
    fire,
    lastId: () => nextId - 1,
  };
}

describe("useCopyFeedback controller", () => {
  it("supports boolean mode with default key and resets after durationMs", () => {
    const fake = createFakeScheduler();
    const changes: Array<string | null> = [];
    const controller = createCopyFeedbackController({
      onChange: (key) => changes.push(key),
      scheduler: fake.scheduler,
    });

    controller.markCopied();
    assert.equal(controller.getCopiedKey(), DEFAULT_COPY_KEY);
    assert.deepEqual(changes, [DEFAULT_COPY_KEY]);
    assert.equal(fake.activeCount(), 1);
    assert.equal(fake.tasks.get(fake.lastId())?.delayMs, DEFAULT_COPY_FEEDBACK_MS);

    fake.fire(fake.lastId());
    assert.equal(controller.getCopiedKey(), null);
    assert.deepEqual(changes, [DEFAULT_COPY_KEY, null]);
    assert.equal(fake.activeCount(), 0);
  });

  it("cancels the previous timer when switching from key A to key B", () => {
    const fake = createFakeScheduler();
    const changes: Array<string | null> = [];
    const controller = createCopyFeedbackController({
      durationMs: 1500,
      onChange: (key) => changes.push(key),
      scheduler: fake.scheduler,
    });

    controller.markCopied("10.0.0.1");
    const firstTimerId = fake.lastId();

    controller.markCopied("10.0.0.2");
    const secondTimerId = fake.lastId();

    assert.equal(controller.getCopiedKey(), "10.0.0.2");
    assert.equal(fake.activeCount(), 1);
    assert.equal(fake.fire(firstTimerId), false);
    assert.equal(controller.getCopiedKey(), "10.0.0.2");

    assert.equal(fake.fire(secondTimerId), true);
    assert.equal(controller.getCopiedKey(), null);
    assert.deepEqual(changes, ["10.0.0.1", "10.0.0.2", null]);
  });

  it("resets timer on rapid re-trigger of the same key without duplicate onChange", () => {
    const fake = createFakeScheduler();
    const changes: Array<string | null> = [];
    const controller = createCopyFeedbackController({
      onChange: (key) => changes.push(key),
      scheduler: fake.scheduler,
    });

    controller.markCopied("row-1");
    const firstTimerId = fake.lastId();

    controller.markCopied("row-1");
    const secondTimerId = fake.lastId();

    assert.equal(fake.activeCount(), 1);
    assert.equal(fake.fire(firstTimerId), false);
    assert.equal(controller.getCopiedKey(), "row-1");
    assert.deepEqual(changes, ["row-1"]);

    assert.equal(fake.fire(secondTimerId), true);
    assert.equal(controller.getCopiedKey(), null);
    assert.deepEqual(changes, ["row-1", null]);
  });

  it("clears pending timer and resets state on reset()", () => {
    const fake = createFakeScheduler();
    const changes: Array<string | null> = [];
    const controller = createCopyFeedbackController({
      onChange: (key) => changes.push(key),
      scheduler: fake.scheduler,
    });

    controller.markCopied("secret");
    const timerId = fake.lastId();

    controller.reset();
    assert.equal(controller.getCopiedKey(), null);
    assert.equal(fake.activeCount(), 0);
    assert.equal(fake.fire(timerId), false);
    assert.deepEqual(changes, ["secret", null]);
  });

  it("clears pending timer and ignores subsequent calls after dispose()", () => {
    const fake = createFakeScheduler();
    const changes: Array<string | null> = [];
    const controller = createCopyFeedbackController({
      onChange: (key) => changes.push(key),
      scheduler: fake.scheduler,
    });

    controller.markCopied("secret");
    const timerId = fake.lastId();

    controller.dispose();
    assert.equal(fake.activeCount(), 0);
    assert.equal(controller.getCopiedKey(), null);
    assert.equal(fake.fire(timerId), false);

    controller.markCopied("after-dispose");
    assert.equal(fake.activeCount(), 0);
    assert.equal(controller.getCopiedKey(), null);
    assert.deepEqual(changes, ["secret"]);
  });
});
