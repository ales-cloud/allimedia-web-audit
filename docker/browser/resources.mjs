import { readFile } from 'node:fs/promises';

async function numberFile(path) {
  try { const value = Number((await readFile(path, 'utf8')).trim()); return Number.isSafeInteger(value) && value >= 0 ? value : null; } catch { return null; }
}
async function cpu() {
  try { const data = await readFile('/sys/fs/cgroup/cpu.stat', 'utf8'); const value = Number(data.match(/^usage_usec (\d+)$/m)?.[1]); return Number.isSafeInteger(value) && value >= 0 ? value : null; } catch { return null; }
}
export async function sample() {
  return { cpu_usec: await cpu(), memory_bytes: await numberFile('/sys/fs/cgroup/memory.current'), pids: await numberFile('/sys/fs/cgroup/pids.current') };
}
export function resources(start, last, peakMemory, peakPids, duration) {
  return { cpu_usec: start.cpu_usec === null || last.cpu_usec === null ? null : Math.max(0, last.cpu_usec - start.cpu_usec),
    memory_peak_sampled_bytes: peakMemory, pids_peak_sampled: peakPids, duration_ms: Math.round(duration) };
}
