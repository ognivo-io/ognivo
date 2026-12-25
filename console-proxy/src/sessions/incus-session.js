'use strict';

const { URL } = require('url');
const { WebSocket } = require('ws');
const {
  CLIENT_BUFFER_HIGH_WATER_BYTES,
  CLIENT_BUFFER_MAX_BYTES,
  MAX_PENDING_CLIENT_MESSAGES,
  MAX_PENDING_CLIENT_BYTES,
  UPSTREAM_HANDSHAKE_TIMEOUT_MS,
} = require('../config');
const { buildIncusTlsOptions, cancelIncusOperation } = require('../tls-pinning');
const { createSessionLifecycle } = require('../session-lifecycle');

function handleIncusSession(clientWs, payload) {
  const hostEndpoint = payload.host_endpoint || '';
  const wsPath = payload.websocket_path || '';

  const parsedHost = new URL(hostEndpoint);
  const targetProtocol = parsedHost.protocol === 'https:' ? 'wss:' : 'ws:';
  const targetUrl = `${targetProtocol}//${parsedHost.host}${wsPath}`;

  const bufferHighWaterBytes = parseInt(payload.client_buffer_high_water_bytes, 10) || CLIENT_BUFFER_HIGH_WATER_BYTES;
  const bufferMaxBytes = parseInt(payload.client_buffer_max_bytes, 10) || CLIENT_BUFFER_MAX_BYTES;
  const maxPendingMessages = parseInt(payload.max_pending_client_messages, 10) || MAX_PENDING_CLIENT_MESSAGES;
  const maxPendingBytes = parseInt(payload.max_pending_client_bytes, 10) || MAX_PENDING_CLIENT_BYTES;
  const handshakeTimeoutMs = parseInt(payload.upstream_handshake_timeout_ms, 10) || UPSTREAM_HANDSHAKE_TIMEOUT_MS;

  const options = {
    ...buildIncusTlsOptions(payload, targetProtocol),
    handshakeTimeout: handshakeTimeoutMs,
  };

  let controlWs = null;
  let incusWs = null;
  let terminalWidth = parseInt(payload.width, 10) || 80;
  let terminalHeight = parseInt(payload.height, 10) || 24;
  const pendingClientMessages = [];
  let pendingClientBytes = 0;
  let upstreamPaused = false;
  let drainTimer = null;

  function clearDrainTimer() {
    if (drainTimer) {
      clearInterval(drainTimer);
      drainTimer = null;
    }
  }

  function resumeUpstream() {
    clearDrainTimer();
    if (!upstreamPaused) return;
    upstreamPaused = false;
    if (incusWs && incusWs._socket && typeof incusWs._socket.resume === 'function') {
      try { incusWs._socket.resume(); } catch {}
    }
  }

  function pauseUpstream() {
    if (upstreamPaused) return;
    if (!incusWs || !incusWs._socket || typeof incusWs._socket.pause !== 'function') return;
    upstreamPaused = true;
    try { incusWs._socket.pause(); } catch {}

    const lowWaterBytes = Math.floor(bufferHighWaterBytes / 2);
    drainTimer = setInterval(() => {
      if (lifecycle.isCleanedUp() || clientWs.readyState !== WebSocket.OPEN) {
        clearDrainTimer();
        return;
      }
      const buffered = typeof clientWs.bufferedAmount === 'number' ? clientWs.bufferedAmount : 0;
      if (buffered >= bufferMaxBytes) {
        clearDrainTimer();
        try {
          clientWs.close(4001, 'Client output buffer exceeded');
        } catch {}
        lifecycle.teardown(true);
        return;
      }
      if (buffered <= lowWaterBytes) {
        resumeUpstream();
      }
    }, 25);
    if (typeof drainTimer.unref === 'function') drainTimer.unref();
  }

  const lifecycle = createSessionLifecycle(clientWs, payload, {
    terminateRemoteOnShutdown: true,
    onTeardown: (terminateRemoteProcess) => {
      clearDrainTimer();
      pendingClientMessages.length = 0;
      pendingClientBytes = 0;

      if (terminateRemoteProcess) {
        if (controlWs && controlWs.readyState === WebSocket.OPEN) {
          try {
            controlWs.send(JSON.stringify({ command: 'signal', signal: 1 }));
          } catch {}
          try {
            controlWs.send(JSON.stringify({ command: 'signal', signal: 15 }));
          } catch {}
        }
        cancelIncusOperation(payload, options);
      }

      if (incusWs && (incusWs.readyState === WebSocket.OPEN || incusWs.readyState === WebSocket.CONNECTING)) {
        try { incusWs.close(); } catch {}
      }
      if (controlWs && (controlWs.readyState === WebSocket.OPEN || controlWs.readyState === WebSocket.CONNECTING)) {
        try { controlWs.close(); } catch {}
      }
    },
  });

  if (
    typeof payload.control_path === 'string' &&
    payload.control_path.trim() !== ''
  ) {
    const ctrlUrl = `${targetProtocol}//${parsedHost.host}${payload.control_path}`;
    controlWs = new WebSocket(ctrlUrl, options);
    controlWs.on('open', () => {
      controlWs.send(
        JSON.stringify({
          command: 'window-resize',
          args: { width: String(terminalWidth), height: String(terminalHeight) },
        })
      );
    });
    controlWs.on('error', (err) => {
      console.warn(`[console-proxy] Incus control socket error: ${err.message}`);
    });
  }

  incusWs = new WebSocket(targetUrl, options);
  let incusReady = false;

  incusWs.on('open', () => {
    incusReady = true;
    while (pendingClientMessages.length > 0) {
      const buf = pendingClientMessages.shift();
      pendingClientBytes -= buf.length;
      if (incusWs.readyState === WebSocket.OPEN) {
        incusWs.send(buf, { binary: true });
      }
    }
    pendingClientBytes = 0;
  });

  clientWs.on('message', (msg, isBinary) => {
    if (lifecycle.isCleanedUp()) return;
    if (!lifecycle.enforceMaxBytes(msg)) return;

    lifecycle.resetIdleTimer(true);

    // Check if this is a resize control message from client
    if (!isBinary) {
      const text = typeof msg === 'string' ? msg : msg.toString('utf8');
      try {
        const parsed = JSON.parse(text);
        if (parsed && typeof parsed === 'object' && parsed.type === 'resize') {
          const width = parseInt(parsed.cols || parsed.width || 80, 10) || 80;
          const height = parseInt(parsed.rows || parsed.height || 24, 10) || 24;
          terminalWidth = width;
          terminalHeight = height;
          if (controlWs && controlWs.readyState === WebSocket.OPEN) {
            controlWs.send(
              JSON.stringify({
                command: 'window-resize',
                args: { width: String(width), height: String(height) },
              })
            );
          }
          return;
        }
      } catch {
        // Not a JSON message, pass through to incusWs
      }
    }

    const buf = Buffer.isBuffer(msg) ? msg : Buffer.from(msg);

    if (incusReady && incusWs.readyState === WebSocket.OPEN) {
      incusWs.send(buf, { binary: true });
    } else if (!incusReady && incusWs.readyState === WebSocket.CONNECTING) {
      if (
        pendingClientMessages.length >= maxPendingMessages ||
        pendingClientBytes + buf.length > maxPendingBytes
      ) {
        if (clientWs.readyState === WebSocket.OPEN) {
          try {
            clientWs.close(1009, 'Pending message buffer exceeded');
          } catch {}
        }
        lifecycle.teardown(true);
        return;
      }
      pendingClientMessages.push(buf);
      pendingClientBytes += buf.length;
    }
  });

  incusWs.on('message', (msg, isBinary) => {
    if (lifecycle.isCleanedUp()) return;
    lifecycle.resetIdleTimer(true);
    if (clientWs.readyState !== WebSocket.OPEN) return;

    const bufferedBefore = typeof clientWs.bufferedAmount === 'number' ? clientWs.bufferedAmount : 0;
    if (bufferedBefore >= bufferMaxBytes) {
      try {
        clientWs.close(4001, 'Client output buffer exceeded');
      } catch {}
      lifecycle.teardown(true);
      return;
    }

    clientWs.send(msg, { binary: isBinary });

    const bufferedAfter = typeof clientWs.bufferedAmount === 'number' ? clientWs.bufferedAmount : 0;
    if (bufferedAfter >= bufferMaxBytes) {
      try {
        clientWs.close(4001, 'Client output buffer exceeded');
      } catch {}
      lifecycle.teardown(true);
      return;
    }
    if (bufferedAfter >= bufferHighWaterBytes) {
      pauseUpstream();
    }
  });

  incusWs.on('error', (err) => {
    console.error(`[console-proxy] Incus upstream socket error: ${err.message}`);
    if (clientWs.readyState === WebSocket.OPEN) {
      clientWs.send('\r\n\x1b[31m[Console Error: Hypervisor upstream connection failed]\x1b[0m\r\n');
      clientWs.close(1011, 'Hypervisor connection error');
    }
    lifecycle.teardown(false);
  });

  incusWs.on('close', () => {
    if (clientWs.readyState === WebSocket.OPEN) {
      clientWs.close();
    }
    lifecycle.teardown(false);
  });

  clientWs.on('close', () => {
    lifecycle.teardown(true);
  });

  clientWs.on('error', () => {
    lifecycle.teardown(true);
  });
}

module.exports = {
  handleIncusSession,
};
