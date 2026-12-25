'use strict';

const crypto = require('crypto');
const { URL } = require('url');

const TICKET_REGEX = /^[A-Za-z0-9_-]{16,128}$/;
const TICKET_HKDF_INFO = 'ognivo-console-ticket-v1';

let cachedKeySignature = null;
let cachedDerivedKeys = null;

/**
 * Normalize an origin string to lowercase `scheme://host[:port]` without path or trailing slash.
 * Returns null for invalid or wildcard origins.
 */
function normalizeOrigin(rawOrigin) {
  if (typeof rawOrigin !== 'string') {
    return null;
  }
  const trimmed = rawOrigin.trim();
  if (!trimmed || trimmed.includes('*')) {
    return null;
  }
  let parsed;
  try {
    parsed = new URL(trimmed);
  } catch {
    return null;
  }
  if (parsed.protocol !== 'http:' && parsed.protocol !== 'https:') {
    return null;
  }
  if (parsed.username || parsed.password) {
    return null;
  }
  return parsed.origin.toLowerCase();
}

/**
 * Parse comma-separated CONSOLE_ALLOWED_ORIGINS into normalized exact origins.
 * Fails closed in production if empty or containing '*'.
 */
function parseAllowedOrigins(rawOrigins, nodeEnv = process.env.NODE_ENV) {
  const isProduction = String(nodeEnv || '').toLowerCase() === 'production';
  const entries = typeof rawOrigins === 'string'
    ? rawOrigins.split(',').map((entry) => entry.trim()).filter(Boolean)
    : [];

  if (entries.some((entry) => entry === '*')) {
    throw new Error(
      isProduction
        ? 'CONSOLE_ALLOWED_ORIGINS must not contain "*" in production'
        : 'CONSOLE_ALLOWED_ORIGINS must not contain "*"'
    );
  }

  if (entries.length === 0) {
    if (isProduction) {
      throw new Error('CONSOLE_ALLOWED_ORIGINS must be configured with at least one origin in production');
    }
    return ['http://localhost'];
  }

  const normalized = [];
  for (const entry of entries) {
    const origin = normalizeOrigin(entry);
    if (!origin) {
      throw new Error(`Invalid origin in CONSOLE_ALLOWED_ORIGINS: "${entry}"`);
    }
    normalized.push(origin);
  }

  return [...new Set(normalized)];
}

/**
 * Validate an incoming HTTP Origin header against the normalized allowlist.
 */
function isOriginAllowed(originHeader, allowedOrigins) {
  if (typeof originHeader !== 'string' || originHeader !== originHeader.trim() || originHeader === '' || originHeader.endsWith('/')) {
    return false;
  }
  let parsed;
  try {
    parsed = new URL(originHeader);
  } catch {
    return false;
  }
  if (parsed.protocol !== 'http:' && parsed.protocol !== 'https:') {
    return false;
  }
  if (parsed.username || parsed.password || parsed.pathname !== '/' || parsed.search || parsed.hash) {
    return false;
  }
  const normalized = parsed.origin.toLowerCase();
  return allowedOrigins instanceof Set && allowedOrigins.has(normalized);
}

function hasValidSessionExpiry(payload, nowSeconds = Math.floor(Date.now() / 1000)) {
  if (!payload || typeof payload !== 'object') {
    return false;
  }
  const expiresAt = payload.session_expires_at;
  if (typeof expiresAt !== 'number' || !Number.isFinite(expiresAt)) {
    return false;
  }
  return expiresAt > nowSeconds;
}

function scheduleSessionExpiryTimer(sessionExpiresAt, onExpire) {
  if (typeof sessionExpiresAt !== 'number' || !Number.isFinite(sessionExpiresAt)) {
    return null;
  }
  const MAX_TIMEOUT_MS = 2147483647;
  let timer = null;
  let cancelled = false;

  function arm() {
    if (cancelled) return;
    const remainingMs = Math.max(0, sessionExpiresAt * 1000 - Date.now());
    if (remainingMs > MAX_TIMEOUT_MS) {
      timer = setTimeout(arm, MAX_TIMEOUT_MS);
    } else {
      timer = setTimeout(() => {
        if (!cancelled) {
          onExpire();
        }
      }, remainingMs);
    }
    if (typeof timer.unref === 'function') {
      timer.unref();
    }
  }

  arm();

  return () => {
    cancelled = true;
    if (timer) {
      clearTimeout(timer);
      timer = null;
    }
  };
}

function extractTicket(req) {
  if (req && req.headers) {
    const wsProtocol = req.headers['sec-websocket-protocol'];
    const rawProtocols = Array.isArray(wsProtocol)
      ? wsProtocol.join(',')
      : (typeof wsProtocol === 'string' ? wsProtocol : '');
    if (rawProtocols) {
      const parts = rawProtocols.split(',');
      for (const part of parts) {
        const trimmed = part.trim();
        if (trimmed.startsWith('ticket.')) {
          const ticket = trimmed.slice('ticket.'.length).trim();
          if (ticket) return ticket;
        }
      }
    }
  }

  return null;
}

function resolveTicketKeys() {
  const appKey = process.env.APP_KEY || '';
  const previousKeys = process.env.APP_PREVIOUS_KEYS || '';
  const signature = `${appKey}\0${previousKeys}`;

  if (cachedKeySignature === signature && cachedDerivedKeys !== null) {
    return cachedDerivedKeys;
  }

  const candidates = [
    appKey,
    ...previousKeys.split(','),
  ];
  const keys = [];
  for (const raw of candidates) {
    const keyStr = raw.trim();
    if (!keyStr) continue;
    const rawKeyBuf = keyStr.startsWith('base64:')
      ? Buffer.from(keyStr.slice(7), 'base64')
      : Buffer.from(keyStr, 'utf8');
    if (rawKeyBuf.length === 0) continue;
    const derived = Buffer.from(
      crypto.hkdfSync('sha256', rawKeyBuf, Buffer.alloc(0), Buffer.from(TICKET_HKDF_INFO, 'utf8'), 32)
    );
    keys.push(derived);
  }

  cachedKeySignature = signature;
  cachedDerivedKeys = keys;
  return keys;
}

function decryptTicketPayload(rawPayload, ticket) {
  const parsed = JSON.parse(rawPayload);
  if (
    !parsed ||
    typeof parsed !== 'object' ||
    parsed.v !== 1 ||
    typeof parsed.iv !== 'string' ||
    typeof parsed.tag !== 'string' ||
    typeof parsed.ct !== 'string'
  ) {
    throw new Error('Unencrypted or invalid ticket envelope');
  }

  const iv = Buffer.from(parsed.iv, 'base64');
  const tag = Buffer.from(parsed.tag, 'base64');
  const ct = Buffer.from(parsed.ct, 'base64');

  if (iv.length !== 12 || tag.length !== 16 || ct.length === 0) {
    throw new Error('Invalid ticket envelope parameters');
  }

  const keys = resolveTicketKeys();
  if (keys.length === 0) {
    throw new Error('APP_KEY is not configured for ticket decryption');
  }

  for (const derivedKey of keys) {
    try {
      const decipher = crypto.createDecipheriv('aes-256-gcm', derivedKey, iv, { authTagLength: 16 });
      decipher.setAuthTag(tag);
      decipher.setAAD(Buffer.from(String(ticket), 'utf8'));
      const plaintext = Buffer.concat([decipher.update(ct), decipher.final()]).toString('utf8');
      return JSON.parse(plaintext);
    } catch {
      // Try next key in case of APP_PREVIOUS_KEYS rotation
    }
  }

  throw new Error('Failed to decrypt or authenticate console ticket payload');
}

module.exports = {
  TICKET_REGEX,
  normalizeOrigin,
  parseAllowedOrigins,
  isOriginAllowed,
  hasValidSessionExpiry,
  scheduleSessionExpiryTimer,
  extractTicket,
  resolveTicketKeys,
  decryptTicketPayload,
};
