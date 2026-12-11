import { readdir, readFile } from 'node:fs/promises';

// Chromium vytváří vlastní skupiny; příslušnost určuje privátní HOME relace.
export async function ownedProcesses(home) {
  const found = [];
  for (const pid of await readdir('/proc')) {
    if (!/^\d+$/.test(pid)) continue;
    try {
      const environment = (await readFile('/proc/' + pid + '/environ', 'utf8')).split('\0');
      if (!environment.includes('HOME=' + home)) continue;
      const stat = (await readFile('/proc/' + pid + '/stat', 'utf8')).split(') ')[1].split(' ');
      if (stat[0] === 'Z') continue;
      found.push({ pid: Number(pid), start: stat[19], command: await readFile('/proc/' + pid + '/cmdline', 'utf8') });
    } catch {}
  }
  return found;
}

export async function signalOwned(home, predicate = () => true) {
  let killed = 0;
  for (const processInfo of await ownedProcesses(home)) {
    if (!predicate(processInfo)) continue;
    try {
      const stat = (await readFile('/proc/' + processInfo.pid + '/stat', 'utf8')).split(') ')[1].split(' ');
      const environment = (await readFile('/proc/' + processInfo.pid + '/environ', 'utf8')).split('\0');
      if (stat[19] !== processInfo.start || !environment.includes('HOME=' + home)) continue;
      process.kill(processInfo.pid, 'SIGKILL');
      killed++;
    } catch {}
  }
  return killed;
}

export async function terminateOwned(home) {
  for (let attempt = 0; attempt < 25; attempt++) {
    await signalOwned(home);
    if ((await ownedProcesses(home)).length === 0) return true;
    await new Promise((resolve) => setTimeout(resolve, 20));
  }
  return false;
}
