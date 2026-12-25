'use strict';

const { WebSocket } = require('ws');
const {
  DEFAULT_MAX_PAYLOAD,
  DEFAULT_IDLE_TIMEOUT_SECONDS,
  DEFAULT_ACTIVITY_REFRESH_INTERVAL_MS,
} = require('./config');
const { scheduleSessionExpiryTimer } = require('./security');
const { touchRedisSession, cleanupRedisSession } = require('./redis-store');

const activeSessions = new Set();

function getMessageByteLength(msg) {
  if (Buffer.isBuffer(msg)) {
    return msg.length;
  }
  if (typeof msg === 'string') {
    return Buffer.byteLength(msg);
  }
  return Buffer.from(msg).length;
}

/**
 * Shared lifecycle manager for terminal sessions (idle timeout, session expiry,
 * throttled Redis activity updates, max message size checks, and idempotent teardown).
 */
function createSessionLifecycle(clientWs, payload, { onTeardown, terminateRemoteOnShutdown = false } = {}) {
  const maxBytes = parseInt(payload.max_message_bytes, 10) || DEFAULT_MAX_PAYLOAD;
  const idleTimeoutMs = parseInt(payload.idle_timeout_ms, 10) ||
    ((parseInt(payload.idle_timeout_seconds, 10) || DEFAULT_IDLE_TIMEOUT_SECONDS) * 1000);
  const activityRefreshIntervalMs = parseInt(payload.activity_refresh_interval_ms, 10) ||
    DEFAULT_ACTIVITY_REFRESH_INTERVAL_MS;

  let cleanedUp = false;
  let idleTimer = null;
  let clearExpiryTimer = null;
  let lastActivityTouchMs = Date.now();

  const sessionHandle = {
    close(code = 1001, reason = 'Server shutting down') {
      if (cleanedUp) return;
      if (clientWs.readyState === WebSocket.OPEN) {
        try {
          clientWs.close(code, reason);
        } catch {}
      }
      teardown(terminateRemoteOnShutdown);
    },
  };
  activeSessions.add(sessionHandle);

  touchRedisSession(payload, true).catch(() => {});

  function teardown(terminateRemoteProcess = false) {
    if (cleanedUp) return;
    cleanedUp = true;
    activeSessions.delete(sessionHandle);

    if (idleTimer) {
      clearTimeout(idleTimer);
      idleTimer = null;
    }
    if (clearExpiryTimer) {
      clearExpiryTimer();
      clearExpiryTimer = null;
    }
    if (typeof onTeardown === 'function') {
      onTeardown(terminateRemoteProcess);
    }

    cleanupRedisSession(payload);
  }

  function recordActivity() {
    if (cleanedUp) return;
    const nowMs = Date.now();
    if (nowMs - lastActivityTouchMs >= activityRefreshIntervalMs) {
      lastActivityTouchMs = nowMs;
      touchRedisSession(payload, false).catch(() => {});
    }
  }

  function resetIdleTimer(isActivity = false) {
    if (cleanedUp) return;
    if (idleTimer) {
      clearTimeout(idleTimer);
      idleTimer = null;
    }
    if (isActivity) {
      recordActivity();
    }
    if (idleTimeoutMs > 0 && !cleanedUp) {
      idleTimer = setTimeout(() => {
        if (clientWs.readyState === WebSocket.OPEN) {
          try {
            clientWs.send('\r\n\x1b[33m[Console session closed due to inactivity]\x1b[0m\r\n');
          } catch {}
          try {
            clientWs.close(4000, 'Idle timeout exceeded');
          } catch {}
        }
        teardown(true);
      }, idleTimeoutMs);
      if (typeof idleTimer.unref === 'function') idleTimer.unref();
    }
  }

  function enforceMaxBytes(msg) {
    if (getMessageByteLength(msg) > maxBytes) {
      if (clientWs.readyState === WebSocket.OPEN) {
        try {
          clientWs.close(1009, 'Message too big');
        } catch {}
      }
      teardown(true);
      return false;
    }
    return true;
  }

  resetIdleTimer(false);

  clearExpiryTimer = scheduleSessionExpiryTimer(payload.session_expires_at, () => {
    if (cleanedUp) return;
    if (clientWs.readyState === WebSocket.OPEN) {
      try {
        clientWs.close(1008, 'Session expired');
      } catch {}
    }
    teardown(true);
  });

  return {
    isCleanedUp: () => cleanedUp,
    resetIdleTimer,
    enforceMaxBytes,
    teardown,
  };
}

module.exports = {
  activeSessions,
  getMessageByteLength,
  createSessionLifecycle,
};
