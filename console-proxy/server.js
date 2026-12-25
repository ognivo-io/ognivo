'use strict';

const http = require('http');
const { URL } = require('url');
const { WebSocket, WebSocketServer } = require('ws');
const { PORT, DEFAULT_MAX_PAYLOAD, isFakeDriverAllowed } = require('./src/config');
const {
  TICKET_REGEX,
  normalizeOrigin,
  parseAllowedOrigins,
  isOriginAllowed,
  hasValidSessionExpiry,
  extractTicket,
  decryptTicketPayload,
} = require('./src/security');
const {
  redis,
  redeemTicket,
  touchRedisSession,
  cleanupRedisSession,
} = require('./src/redis-store');
const { PinnedHttpsAgent } = require('./src/tls-pinning');
const { activeSessions } = require('./src/session-lifecycle');
const { handleIncusSession } = require('./src/sessions/incus-session');
const { handleFakeSession } = require('./src/sessions/fake-session');

const ALLOWED_ORIGINS = parseAllowedOrigins(process.env.CONSOLE_ALLOWED_ORIGINS, process.env.NODE_ENV);
const ALLOWED_ORIGIN_SET = new Set(ALLOWED_ORIGINS);

const server = http.createServer((req, res) => {
  const url = new URL(req.url, `http://${req.headers.host || 'localhost'}`);
  if (url.pathname === '/health') {
    res.writeHead(200, { 'Content-Type': 'application/json' });
    res.end(JSON.stringify({ status: 'ok', service: 'console-proxy' }));
    return;
  }

  res.writeHead(404, { 'Content-Type': 'text/plain' });
  res.end('Not Found');
});

const wss = new WebSocketServer({
  noServer: true,
  maxPayload: DEFAULT_MAX_PAYLOAD,
  handleProtocols: (protocols) => {
    if (protocols.has('ognivo-terminal')) {
      return 'ognivo-terminal';
    }
    for (const proto of protocols) {
      if (!proto.startsWith('ticket.')) {
        return proto;
      }
    }
    return false;
  },
});

server.on('upgrade', async (req, socket, head) => {
  const url = new URL(req.url, `http://${req.headers.host || 'localhost'}`);
  if (url.pathname !== '/console') {
    socket.write('HTTP/1.1 404 Not Found\r\n\r\n');
    socket.destroy();
    return;
  }

  if (!isOriginAllowed(req.headers['origin'], ALLOWED_ORIGIN_SET)) {
    socket.write('HTTP/1.1 403 Forbidden\r\n\r\n');
    socket.destroy();
    return;
  }

  const ticket = extractTicket(req);
  if (!ticket) {
    socket.write('HTTP/1.1 401 Unauthorized\r\n\r\n');
    socket.destroy();
    return;
  }

  if (!TICKET_REGEX.test(ticket)) {
    socket.write('HTTP/1.1 400 Bad Request\r\n\r\n');
    socket.destroy();
    return;
  }

  try {
    const rawPayload = await redeemTicket(ticket);

    if (!rawPayload) {
      socket.write('HTTP/1.1 403 Forbidden\r\n\r\n');
      socket.destroy();
      return;
    }

    let payload;
    try {
      payload = decryptTicketPayload(rawPayload, ticket);
    } catch (decryptErr) {
      console.error(`[console-proxy] Ticket decryption failed: ${decryptErr.message}`);
      socket.write('HTTP/1.1 403 Forbidden\r\n\r\n');
      socket.destroy();
      return;
    }

    if (!hasValidSessionExpiry(payload)) {
      socket.write('HTTP/1.1 403 Forbidden\r\n\r\n');
      socket.destroy();
      return;
    }

    wss.handleUpgrade(req, socket, head, (clientWs) => {
      wss.emit('connection', clientWs, req, payload);
    });
  } catch (err) {
    console.error(`[console-proxy] Handshake error: ${err.message}`);
    socket.write('HTTP/1.1 500 Internal Server Error\r\n\r\n');
    socket.destroy();
  }
});

wss.on('connection', (clientWs, req, payload) => {
  // If hypervisor driver is fake, provide interactive mock terminal when allowed
  if (payload.host_driver === 'fake') {
    if (!isFakeDriverAllowed()) {
      console.error('[console-proxy] Rejected fake hypervisor session: fake driver is disabled in production.');
      cleanupRedisSession(payload);
      if (clientWs.readyState === WebSocket.OPEN) {
        try {
          clientWs.close(1008, 'Fake hypervisor driver is disabled');
        } catch {}
      }
      return;
    }
    handleFakeSession(clientWs, payload);
    return;
  }

  handleIncusSession(clientWs, payload);
});

let isShuttingDown = false;

function gracefulShutdown(signal = 'SIGTERM', { exit = false } = {}) {
  if (isShuttingDown) return;
  isShuttingDown = true;

  console.log(`[console-proxy] Received ${signal}. Shutting down gracefully...`);

  for (const session of [...activeSessions]) {
    session.close(1001, 'Server shutting down');
  }

  if (server.listening) {
    server.close();
  }
  if (typeof server.closeAllConnections === 'function') {
    server.closeAllConnections();
  }

  try {
    redis.disconnect();
  } catch {}

  if (exit) {
    process.exit(0);
  }
}

process.once('SIGTERM', () => gracefulShutdown('SIGTERM', { exit: true }));
process.once('SIGINT', () => gracefulShutdown('SIGINT', { exit: true }));

server.listen(PORT, '0.0.0.0', () => {
  console.log(`[console-proxy] Listening on port ${PORT}`);
});

module.exports = {
  server,
  redis,
  activeSessions,
  gracefulShutdown,
  redeemTicket,
  extractTicket,
  TICKET_REGEX,
  normalizeOrigin,
  parseAllowedOrigins,
  isOriginAllowed,
  hasValidSessionExpiry,
  PinnedHttpsAgent,
  handleIncusSession,
  handleFakeSession,
  touchRedisSession,
  isFakeDriverAllowed,
  decryptTicketPayload,
};
