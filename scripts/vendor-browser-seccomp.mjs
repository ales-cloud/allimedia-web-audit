import { writeFile } from 'node:fs/promises';
import { createHash } from 'node:crypto';

// Explicitní stažení verzované open-source závislosti, nikoli síťový provoz workeru.
const source = 'https://raw.githubusercontent.com/microsoft/playwright/v1.64.0/utils/docker/seccomp_profile.json';
const response = await fetch(source, { redirect: 'error', signal: AbortSignal.timeout(15000) });
if (!response.ok) throw new Error('Stažení bezpečnostního profilu selhalo.');
const bytes = Buffer.from(await response.arrayBuffer());
if (bytes.length > 65536) throw new Error('Profil překročil povolenou velikost.');
if (createHash('sha256').update(bytes).digest('hex') !== 'cc3e61cabda6bbc1e53e54d27ba4d55a9d3be829b6dd1a596f4a7b31b1cc7849') throw new Error('Kontrolní součet oficiálního profilu nesouhlasí.');
const profile = JSON.parse(bytes);
if (profile.defaultAction !== 'SCMP_ACT_ERRNO') throw new Error('Profil nemá bezpečný výchozí stav.');
// chroot uvnitř nového user namespace: nepřidává hostitelskou CAP_SYS_CHROOT.
profile.syscalls.push({ names: ['chroot'], action: 'SCMP_ACT_ALLOW', args: [], includes: {}, excludes: {} });
await writeFile('docker/browser/seccomp.json', JSON.stringify(profile, null, 2) + '\n');
console.log(`Playwright 1.64.0 seccomp SHA-256: ${createHash('sha256').update(bytes).digest('hex')}`);
