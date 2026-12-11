import { chromium } from 'playwright';
import { parse } from 'parse5';

const tags = new Set('html head body title meta style header footer main section article div span h1 h2 h3 h4 h5 h6 p strong b em small ul ol li dl dt dd table caption thead tbody tfoot tr td th code pre blockquote a img br hr'.split(' '));
const css = (value) => {
  if (/@import|expression\s*\(|-moz-binding|behavior\s*:|\\|\/\*|(?:file|https?|ftp):/i.test(value)) throw new Error('unsafe_css');
  for (const match of value.matchAll(/url\(\s*["']?([^\s"')]+)["']?\s*\)/gi)) {
    if (!/^data:(?:font\/woff2|image\/(?:png|webp));base64,[A-Za-z0-9+/=]+$/.test(match[1])) throw new Error('unsafe_css');
  }
};
function validate(html) {
  let count = 0;
  const styles = [];
  const visit = (node) => {
    if (++count > 60000) throw new Error('node_limit');
    if (node.tagName && !tags.has(node.tagName)) throw new Error('unsafe_tag');
    if (node.tagName === 'style') {
      const value = node.childNodes.map((item) => item.value ?? '').join('');
      css(value); styles.push(value);
    }
    for (const attribute of node.attrs ?? []) {
      if (!/^(?:class|id|lang|title|role|aria-[a-z-]+|data-[a-z-]+|alt|src|width|height|href|target|rel|charset|name|content|style|scope|colspan|rowspan)$/.test(attribute.name)) throw new Error('unsafe_attribute');
      if (/^on/i.test(attribute.name) || ['srcdoc', 'srcset', 'formaction', 'action', 'http-equiv', 'background'].includes(attribute.name)) throw new Error('unsafe_attribute');
      if (attribute.name === 'style') css(attribute.value);
      if (attribute.name === 'src' && !(node.tagName === 'img' && /^data:image\/(?:png|webp);base64,[A-Za-z0-9+/=]+$/.test(attribute.value))) throw new Error('unsafe_source');
      if (attribute.name === 'href') {
        if (attribute.value.startsWith('#')) continue;
        const url = new URL(attribute.value);
        if (url.protocol !== 'https:' || url.username || url.password) throw new Error('unsafe_link');
      }
    }
    for (const child of node.childNodes ?? []) visit(child);
  };
  visit(parse(html));
  return styles.join('\n');
}
let input = '';
for await (const chunk of process.stdin) { input += chunk; if (Buffer.byteLength(input) > 8000000) process.exit(1); }
let browser;
try {
  const request = JSON.parse(input);
  if (request.mode !== 'pdf' || typeof request.html !== 'string' || Buffer.byteLength(request.html) > 4194304) throw new Error('input_limit');
  const styles = validate(request.html);
  browser = await chromium.launch({ chromiumSandbox: true, headless: true, args: ['--disable-background-networking', '--disable-component-update', '--disable-domain-reliability', '--disable-quic', '--host-resolver-rules=MAP * ~NOTFOUND', '--no-proxy-server'] });
  const context = await browser.newContext({ javaScriptEnabled: false, serviceWorkers: 'block', acceptDownloads: false, viewport: { width: 1122, height: 794 } });
  await context.route('**/*', (route) => route.abort('blockedbyclient'));
  const page = await context.newPage();
  page.setDefaultTimeout(10000);
  await page.setContent(request.html, { waitUntil: 'load', timeout: 10000 });
  await page.evaluate(() => document.fonts.ready);
  const result = await page.pdf({ format: 'A4', printBackground: true, preferCSSPageSize: true, displayHeaderFooter: true,
    headerTemplate: `<style>${styles}</style><div style="font-family:Inter;font-size:8px;padding:0 16mm;width:100%">Allimedia Web Audit</div>`,
    footerTemplate: `<style>${styles}</style><div style="font-family:Inter;font-size:8px;padding:0 16mm;width:100%;text-align:right">Allimedia.cz · <span class="pageNumber"></span> / <span class="totalPages"></span></div>`,
    timeout: 20000, margin: { top: '18mm', right: '16mm', bottom: '18mm', left: '16mm' } });
  if (result.length > 4194304 || !result.subarray(0, 5).equals(Buffer.from('%PDF-'))) throw new Error('output_limit');
  process.stdout.write(JSON.stringify({ source: 'chromium_pdf', pdf: result.toString('base64'), tool_version: browser.version(), methodology: '8.0.0', javascript: false, network: false }));
  await context.close();
} catch {
  process.stdout.write(JSON.stringify({ error: 'pdf_failed' }));
  process.exitCode = 1;
} finally {
  await browser?.close().catch(() => {});
}
