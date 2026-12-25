'use strict';

const { createSessionLifecycle } = require('../session-lifecycle');

function handleFakeSession(clientWs, payload) {
  const isExec = payload.driver === 'exec' || (payload.driver !== 'console' && payload.instance_type === 'container');
  const lifecycle = createSessionLifecycle(clientWs, payload);

  if (isExec) {
    clientWs.send(
      `\r\n\x1b[32m[Connected to Fake Hypervisor Exec Shell: Instance #${payload.virtual_machine_id}]\x1b[0m\r\n` +
      `\x1b[36mDriver: exec (${payload.instance_type || 'container'})\x1b[0m\r\n\r\n` +
      `root@fake-instance:~# `
    );
  } else {
    clientWs.send(
      `\r\n\x1b[32m[Connected to Fake Hypervisor Console: Instance #${payload.virtual_machine_id}]\x1b[0m\r\n` +
      `\x1b[36mConsole Mode: ${payload.console_type || 'console'} (${payload.instance_type})\x1b[0m\r\n\r\n` +
      `Welcome to Linux (TTY console)\r\n` +
      `fake-instance login: `
    );
  }

  let buffer = '';
  clientWs.on('message', (data, isBinary) => {
    if (lifecycle.isCleanedUp()) return;
    if (!lifecycle.enforceMaxBytes(data)) return;

    lifecycle.resetIdleTimer(true);

    if (isBinary) {
      clientWs.send(data, { binary: true });
      return;
    }

    const str = data.toString();
    const prompt = isExec ? 'root@fake-instance:~# ' : 'fake-instance:~# ';
    if (str === '\r' || str === '\n') {
      clientWs.send(isExec ? `\r\n${prompt}` : `\r\nPassword: \r\n${prompt}`);
      buffer = '';
    } else if (str === '\u0003') { // Ctrl+C
      clientWs.send(`^C\r\n${prompt}`);
      buffer = '';
    } else if (str === '\u007f') { // Backspace
      if (buffer.length > 0) {
        buffer = buffer.slice(0, -1);
        clientWs.send('\b \b');
      }
    } else {
      buffer += str;
      clientWs.send(str); // Echo back
    }
  });

  clientWs.on('close', () => {
    lifecycle.teardown(false);
  });

  clientWs.on('error', (err) => {
    console.error(`[console-proxy] Fake session client error: ${err.message}`);
  });
}

module.exports = {
  handleFakeSession,
};
