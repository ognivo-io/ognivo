'use strict';

const PORT = parseInt(process.env.PORT || '8085', 10);
const REDIS_HOST = process.env.REDIS_HOST || '127.0.0.1';
const REDIS_PORT = parseInt(process.env.REDIS_PORT || '6379', 10);
const REDIS_PASSWORD = process.env.REDIS_PASSWORD || undefined;
const REDIS_PREFIX = process.env.REDIS_PREFIX || null;
const CLIENT_CERT_PATH = process.env.CLIENT_CERT_PATH || null;
const CLIENT_KEY_PATH = process.env.CLIENT_KEY_PATH || null;
const DEFAULT_MAX_PAYLOAD = parseInt(process.env.MAX_MESSAGE_BYTES || '65536', 10);
const DEFAULT_IDLE_TIMEOUT_SECONDS = parseInt(process.env.IDLE_TIMEOUT_SECONDS || '900', 10);
const DEFAULT_ACTIVITY_REFRESH_INTERVAL_MS = parseInt(process.env.ACTIVITY_REFRESH_INTERVAL_MS || '30000', 10);
const CLIENT_BUFFER_HIGH_WATER_BYTES = parseInt(process.env.CLIENT_BUFFER_HIGH_WATER_BYTES || '1048576', 10);
const CLIENT_BUFFER_MAX_BYTES = parseInt(process.env.CLIENT_BUFFER_MAX_BYTES || '4194304', 10);
const MAX_PENDING_CLIENT_MESSAGES = parseInt(process.env.MAX_PENDING_CLIENT_MESSAGES || '64', 10);
const MAX_PENDING_CLIENT_BYTES = parseInt(process.env.MAX_PENDING_CLIENT_BYTES || '262144', 10);
const UPSTREAM_HANDSHAKE_TIMEOUT_MS = parseInt(process.env.UPSTREAM_HANDSHAKE_TIMEOUT_MS || '10000', 10);

function isFakeDriverAllowed() {
  const allowFake = (process.env.ALLOW_FAKE_DRIVER || '').toLowerCase();
  if (allowFake === 'true' || allowFake === '1') {
    return true;
  }
  if (allowFake === 'false' || allowFake === '0') {
    return false;
  }
  return (process.env.NODE_ENV || 'development').toLowerCase() !== 'production';
}

module.exports = {
  PORT,
  REDIS_HOST,
  REDIS_PORT,
  REDIS_PASSWORD,
  REDIS_PREFIX,
  CLIENT_CERT_PATH,
  CLIENT_KEY_PATH,
  DEFAULT_MAX_PAYLOAD,
  DEFAULT_IDLE_TIMEOUT_SECONDS,
  DEFAULT_ACTIVITY_REFRESH_INTERVAL_MS,
  CLIENT_BUFFER_HIGH_WATER_BYTES,
  CLIENT_BUFFER_MAX_BYTES,
  MAX_PENDING_CLIENT_MESSAGES,
  MAX_PENDING_CLIENT_BYTES,
  UPSTREAM_HANDSHAKE_TIMEOUT_MS,
  isFakeDriverAllowed,
};
