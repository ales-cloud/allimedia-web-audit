import net from 'node:net';
const socket = net.connect('/run/browser/worker.sock');
socket.setTimeout(2000, () => process.exit(1));
socket.on('error', () => process.exit(1));
socket.on('connect', () => socket.end('{"operation":"health"}\n'));
socket.on('data', (bytes) => process.exit(JSON.parse(bytes).ok === true ? 0 : 1));
