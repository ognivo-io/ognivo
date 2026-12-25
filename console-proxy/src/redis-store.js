'use strict';

const Redis = require('ioredis');
const {
  REDIS_HOST,
  REDIS_PORT,
  REDIS_PASSWORD,
  REDIS_PREFIX,
  DEFAULT_IDLE_TIMEOUT_SECONDS,
} = require('./config');
const { TICKET_REGEX } = require('./security');

const redis = new Redis({
  host: REDIS_HOST,
  port: REDIS_PORT,
  password: REDIS_PASSWORD,
  lazyConnect: true,
  maxRetriesPerRequest: 3,
});

redis.on('error', () => {
  // Prevent unhandled error event when Redis is offline or restarting
});

redis.connect().catch((err) => {
  console.warn(`[console-proxy] Redis initial connection failed: ${err.message}. Will retry on request.`);
});

function getRedisPrefixes() {
  const prefixes = [
    REDIS_PREFIX,
    'ognivo-database-',
    'ognivo-dev-database-',
    'laravel-database-',
    '',
  ].filter((p) => p !== null && p !== undefined);

  return [...new Set(prefixes)];
}

async function redeemTicket(ticket) {
  if (!ticket || !TICKET_REGEX.test(ticket)) {
    return null;
  }

  // Deterministic candidate keys; never perform full-keyspace glob scans
  const uniqueCandidates = getRedisPrefixes().map((prefix) => `${prefix}console:ticket:${ticket}`);

  for (const k of uniqueCandidates) {
    try {
      const res = await redis.call('GETDEL', k);
      if (res) return res;
    } catch {
      const res = await redis.eval(
        "local v = redis.call('get', KEYS[1]); if v then redis.call('del', KEYS[1]); end; return v",
        1,
        k
      );
      if (res) return res;
    }
  }

  return null;
}

const TOUCH_SESSION_LUA = `
local raw = redis.call('HGET', KEYS[1], ARGV[1])
if not raw then return 0 end
local ok, data = pcall(cjson.decode, raw)
if not ok or type(data) ~= 'table' then return 0 end
local now = tonumber(ARGV[2])
data['last_activity_at'] = now
if ARGV[3] == '1' and (not data['redeemed_at'] or data['redeemed_at'] == cjson.null) then
  data['redeemed_at'] = now
end
redis.call('HSET', KEYS[1], ARGV[1], cjson.encode(data))
local ttl = tonumber(ARGV[4])
if ttl and ttl > 0 then
  redis.call('EXPIRE', KEYS[1], ttl)
end
return 1
`.trim();

/**
 * Update last_activity_at (and optionally redeemed_at) for an active session in Redis
 * and refresh the VM session hash TTL.
 */
async function touchRedisSession(payload, markRedeemed = false) {
  if (!payload || !payload.session_id || !payload.virtual_machine_id) {
    return false;
  }

  if (redis.status && redis.status !== 'ready') {
    return false;
  }

  const sid = String(payload.session_id);
  const vmId = String(payload.virtual_machine_id);
  const nowSec = Date.now() / 1000;
  const idleTimeoutSec = parseInt(payload.idle_timeout_seconds, 10) || DEFAULT_IDLE_TIMEOUT_SECONDS;
  const ttlSec = idleTimeoutSec + 60;
  const uniquePrefixes = getRedisPrefixes();

  for (const prefix of uniquePrefixes) {
    const vmKey = `${prefix}console:vm_sessions:${vmId}`;
    if (typeof redis.eval === 'function') {
      try {
        const res = await redis.eval(
          TOUCH_SESSION_LUA,
          1,
          vmKey,
          sid,
          String(nowSec),
          markRedeemed ? '1' : '0',
          String(ttlSec)
        );
        if (res === 1 || res === '1') {
          return true;
        }
        continue;
      } catch {
        // Fallback when redis.eval fails or Lua cjson is unavailable
      }
    }

    try {
      const raw = await redis.hget(vmKey, sid);
      if (!raw) {
        continue;
      }
      const data = JSON.parse(raw);
      if (!data || typeof data !== 'object' || Array.isArray(data)) {
        continue;
      }
      data.last_activity_at = nowSec;
      if (markRedeemed && (data.redeemed_at === undefined || data.redeemed_at === null)) {
        data.redeemed_at = nowSec;
      }
      await redis.hset(vmKey, sid, JSON.stringify(data));
      if (ttlSec > 0) {
        await redis.expire(vmKey, ttlSec);
      }
      return true;
    } catch {
      // Ignore errors so proxy never crashes
    }
  }

  return false;
}

function cleanupRedisSession(payload) {
  if (!payload || !payload.session_id || !payload.virtual_machine_id) {
    return;
  }

  if (redis.status && redis.status !== 'ready') {
    return;
  }

  const sid = String(payload.session_id);
  const vmId = String(payload.virtual_machine_id);
  const uniquePrefixes = getRedisPrefixes();

  for (const prefix of uniquePrefixes) {
    const vmKey = `${prefix}console:vm_sessions:${vmId}`;
    const idxKey = `${prefix}console:session_index`;
    try {
      redis.hdel(vmKey, sid).catch(() => {});
      redis.hdel(idxKey, sid).catch(() => {});
    } catch {
      // Ignore errors if Redis is disconnected in unit tests
    }
  }
}

module.exports = {
  redis,
  getRedisPrefixes,
  redeemTicket,
  touchRedisSession,
  cleanupRedisSession,
};
