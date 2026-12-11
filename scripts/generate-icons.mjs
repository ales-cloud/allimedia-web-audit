import { readFile, writeFile } from 'node:fs/promises';
import assert from 'node:assert/strict';
import sharp from 'sharp';
import pngToIco from 'png-to-ico';

const publicRoot = new URL('../public/', import.meta.url);
const source = await readFile(new URL('images/branding/ico-green_transp-bg.webp', publicRoot));
const metadata = await sharp(source).metadata();
assert.equal(metadata.format, 'webp');
assert.equal(metadata.width, metadata.height, 'Zdrojová ikona musí být čtvercová.');
assert.equal(metadata.hasAlpha, true, 'Zdrojová ikona musí zachovat průhlednost.');

const images = new Map();
for (const size of [16, 32, 48, 180, 192, 512]) {
    images.set(size, await sharp(source)
        .resize(size, size, { fit: 'contain', background: { r: 0, g: 0, b: 0, alpha: 0 } })
        .png()
        .toBuffer());
}

const outputs = new Map();
for (const size of [16, 32, 48, 192, 512]) {
    outputs.set(`images/branding/favicon-${size}x${size}.png`, images.get(size));
}
outputs.set('apple-touch-icon.png', images.get(180));
outputs.set('favicon.ico', await pngToIco([images.get(16), images.get(32), images.get(48)]));

const check = process.argv.includes('--check');
for (const [path, bytes] of outputs) {
    const target = new URL(path, publicRoot);
    if (check) {
        assert.deepEqual(await readFile(target), bytes, `Varianta ${path} neodpovídá originálu; spusťte npm run branding:icons.`);
    } else {
        await writeFile(target, bytes);
    }
}
console.log(`${check ? 'Ověřeno' : 'Vytvořeno'} ${outputs.size} variant ikony; originální soubory zůstaly nezměněné.`);
