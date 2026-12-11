// Náhled vzniká pouze z již pořízeného PNG v novém důvěryhodném dokumentu bez sítě.
export async function previewPng(browser, png) {
  if (png.length > 8388608) throw new Error('artifact_limit');
  const context = await browser.newContext({ javaScriptEnabled: true, serviceWorkers: 'block', acceptDownloads: false });
  try {
    await context.route('**/*', (route) => route.abort('blockedbyclient'));
    const page = await context.newPage();
    await page.setContent('<!doctype html><html><body></body></html>');
    const encoded = await page.evaluate(async (base64) => {
      const bytes = Uint8Array.from(atob(base64), (character) => character.charCodeAt(0));
      const bitmap = await createImageBitmap(new Blob([bytes], { type: 'image/png' }));
      if (bitmap.width > 1440 || bitmap.height > 1024) throw new Error('dimensions');
      const scale = Math.min(1, 450 / bitmap.width, 280 / bitmap.height);
      const canvas = document.createElement('canvas');
      canvas.width = Math.max(1, Math.round(bitmap.width * scale));
      canvas.height = Math.max(1, Math.round(bitmap.height * scale));
      canvas.getContext('2d').drawImage(bitmap, 0, 0, canvas.width, canvas.height);
      bitmap.close();
      return canvas.toDataURL('image/png').split(',')[1];
    }, png.toString('base64'));
    const result = Buffer.from(encoded, 'base64');
    if (result.length > 524288) throw new Error('artifact_limit');
    return result;
  } finally {
    await context.close();
  }
}
