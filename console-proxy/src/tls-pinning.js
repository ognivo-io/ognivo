'use strict';

const http = require('http');
const https = require('https');
const crypto = require('crypto');
const fs = require('fs');
const { URL } = require('url');
const { CLIENT_CERT_PATH, CLIENT_KEY_PATH } = require('./config');

class PinnedHttpsAgent extends https.Agent {
  constructor(expectedPin, options = {}) {
    super({
      maxCachedSessions: 0,
      ...options,
      checkServerIdentity: (hostname, cert) => this.checkServerIdentity(hostname, cert),
    });
    this.expectedPin = expectedPin;
  }

  checkServerIdentity(hostname, cert) {
    if (!this.expectedPin || typeof this.expectedPin !== 'string' || !this.expectedPin.trim()) {
      return new Error('Missing expected server public key pin');
    }

    if (!cert || !cert.raw) {
      return new Error('Missing peer certificate during TLS handshake');
    }

    try {
      const x509 = new crypto.X509Certificate(cert.raw);
      const spkiDer = x509.publicKey.export({ type: 'spki', format: 'der' });
      const computedPin = 'sha256//' + crypto.createHash('sha256').update(spkiDer).digest('base64');

      if (computedPin !== this.expectedPin.trim()) {
        console.error(`[console-proxy] PIN MISMATCH! Expected ${this.expectedPin}, got ${computedPin}`);
        return new Error(`Server public key pin mismatch: expected ${this.expectedPin}, got ${computedPin}`);
      }
    } catch (err) {
      return new Error(`Failed to parse certificate public key: ${err.message}`);
    }

    return undefined;
  }

  createConnection(options, callback) {
    const opts = {
      ...options,
      checkServerIdentity: (host, cert) => this.checkServerIdentity(host, cert),
    };
    const socket = super.createConnection(opts, callback);

    socket.prependListener('secureConnect', () => {
      const peerCert = socket.getPeerCertificate(true);
      const err = this.checkServerIdentity(opts.host || opts.servername, peerCert);
      if (err) {
        socket.destroy(err);
      }
    });

    return socket;
  }
}

function buildIncusTlsOptions(payload, targetProtocol) {
  const options = {
    rejectUnauthorized: false,
  };

  if (
    typeof payload.client_certificate === 'string' &&
    payload.client_certificate.trim() !== '' &&
    typeof payload.client_private_key === 'string' &&
    payload.client_private_key.trim() !== ''
  ) {
    options.cert = payload.client_certificate;
    options.key = payload.client_private_key;
  } else {
    if (CLIENT_CERT_PATH && fs.existsSync(CLIENT_CERT_PATH)) {
      options.cert = fs.readFileSync(CLIENT_CERT_PATH);
    }
    if (CLIENT_KEY_PATH && fs.existsSync(CLIENT_KEY_PATH)) {
      options.key = fs.readFileSync(CLIENT_KEY_PATH);
    }
  }

  if (targetProtocol === 'wss:') {
    options.agent = new PinnedHttpsAgent(payload.server_public_key_pin, {
      rejectUnauthorized: false,
      cert: options.cert,
      key: options.key,
    });
  }

  return options;
}

function cancelIncusOperation(payload, tlsOptions = {}) {
  if (!payload || !payload.operation_id || !payload.host_endpoint || payload.host_driver === 'fake') {
    return;
  }

  try {
    const parsedHost = new URL(payload.host_endpoint);
    const isHttps = parsedHost.protocol === 'https:';
    const httpModule = isHttps ? https : http;

    const reqUrl = `${parsedHost.origin}/1.0/operations/${encodeURIComponent(payload.operation_id)}`;
    const reqOptions = {
      method: 'DELETE',
      timeout: 3000,
    };

    if (isHttps) {
      if (tlsOptions.agent) reqOptions.agent = tlsOptions.agent;
      if (tlsOptions.cert) reqOptions.cert = tlsOptions.cert;
      if (tlsOptions.key) reqOptions.key = tlsOptions.key;
      reqOptions.rejectUnauthorized = false;
    }

    const req = httpModule.request(reqUrl, reqOptions, (res) => {
      res.resume();
    });

    req.on('error', () => {
      // Ignore errors so proxy never crashes
    });

    req.on('timeout', () => {
      req.destroy();
    });

    req.end();
  } catch {
    // Ignore unexpected errors
  }
}

module.exports = {
  PinnedHttpsAgent,
  buildIncusTlsOptions,
  cancelIncusOperation,
};
