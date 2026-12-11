import { randomUUID } from 'node:crypto';

let serial = Promise.resolve();
const pending = new Map();
process.on('message', (message) => {
  if (message.operation !== 'resource_result') return;
  const resolve = pending.get(message.id);
  if (!resolve) return;
  pending.delete(message.id);
  resolve(message.result);
});

export function resource(request) {
  const next = serial.then(() => new Promise((resolve) => {
    const id = randomUUID();
    const timer = setTimeout(() => { pending.delete(id); resolve({ error: 'resource_timeout' }); }, 9000);
    pending.set(id, (value) => { clearTimeout(timer); resolve(value); });
    process.send({ operation: 'resource', id, ...request });
  }));
  serial = next.catch(() => {});
  return next;
}
