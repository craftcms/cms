#!/usr/bin/env node
// Starts Storybook on the first free port from 6006 (or `-p`). Storybook asks
// before moving off a busy port, and under `run-p` nothing can answer it.
import {spawn} from 'node:child_process';
import {createServer} from 'node:net';

const args = process.argv.slice(2);
const portFlag = args.findIndex((arg) => arg === '-p' || arg === '--port');
const start = portFlag === -1 ? 6006 : Number(args[portFlag + 1]);
if (portFlag !== -1) {
  args.splice(portFlag, 2);
}

// Probe the host Storybook will bind, or both stacks when it picks its own.
const hostFlag = args.findIndex((arg) => arg === '-h' || arg === '--host');
const hosts = hostFlag === -1 ? ['::', '127.0.0.1'] : [args[hostFlag + 1]];

// Only a port in use is busy. A host the machine can't bind at all, such as
// `::` with IPv6 off, rules out no port.
const isBusy = (port, host) =>
  new Promise((resolve) => {
    const server = createServer()
      .once('error', (error) => resolve(error.code === 'EADDRINUSE'))
      .once('listening', () => server.close(() => resolve(false)))
      .listen(port, host);
  });

const isFree = async (port) => {
  for (const host of hosts) {
    if (await isBusy(port, host)) {
      return false;
    }
  }

  return true;
};

let port = start;
while (!(await isFree(port))) {
  port++;
}

if (port !== start) {
  console.log(`Port ${start} is busy; using ${port}.`);
}

const child = spawn(
  'storybook',
  ['dev', '-p', String(port), '--exact-port', ...args],
  {stdio: 'inherit', shell: process.platform === 'win32'}
);
child.on('exit', (code, signal) =>
  signal ? process.kill(process.pid, signal) : process.exit(code ?? 0)
);
