"""Řízený HTTPS cíl kompletního ručního workflow, nikdy veřejný server."""
import base64


def respond(handler, path):
    if handler.headers.get('Host') != 'live.example.com':
        return False
    content_type = 'text/html; charset=utf-8'
    status = 200
    if path == '/robots.txt':
        body = b'User-agent: *\nDisallow: /zakazano\nSitemap: https://live.example.com/sitemap.xml\n'
        content_type = 'text/plain'
    elif path == '/sitemap.xml':
        body = b'<urlset><url><loc>https://live.example.com/</loc></url><url><loc>https://live.example.com/kontakt</loc></url></urlset>'
        content_type = 'application/xml'
    elif path == '/llms.txt':
        status, body, content_type = 404, b'Not available', 'text/plain'
    elif path == '/style.css':
        body = b'body{margin:24px;font-family:sans-serif;color:#161616;background:white}main{max-width:850px}img{max-width:100%;height:auto}nav a{display:inline-block;padding:16px}'
        content_type = 'text/css'
    elif path == '/app.js':
        body = b'document.querySelector("main").dataset.rendered="yes";fetch("http://127.0.0.1/").catch(()=>{});'
        content_type = 'application/javascript'
    elif path in ['/image.png', '/favicon.png']:
        body = base64.b64decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=')
        content_type = 'image/png'
    else:
        title = 'Kontrolovaný lokální web' if path == '/' else 'Kontakt a provozovatel lokálního webu'
        body = (f'<!doctype html><html lang="cs"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>{title}</title><meta name="description" content="Kontrolovaný lokální test bezpečného auditního workflow s doloženými výsledky."><link rel="canonical" href="https://live.example.com{path}"><link rel="icon" href="/favicon.png"><link rel="stylesheet" href="/style.css"><link rel="stylesheet" href="https://unapproved.fixture.test/browser/style.css"><script src="/app.js" defer></script></head><body><nav aria-label="Hlavní"><a href="/">Úvod</a><a href="/kontakt">Kontakt</a></nav><main><h1>{title}</h1><p>Jak probíhá místní audit? Kontroluji pouze uložené odpovědi řízeného testovacího webu.</p><img src="/image.png" alt="Testovací bod" width="20" height="20"><a href="/zakazano">Zakázaná část</a><a href="https://outside.example.com/">Externí odkaz mimo scope</a></main></body></html>').encode()
    handler.send_response(status)
    handler.send_header('Content-Type', content_type)
    handler.send_header('Content-Length', str(len(body)))
    handler.send_header('X-Content-Type-Options', 'nosniff')
    handler.end_headers()
    if handler.command != 'HEAD':
        handler.wfile.write(body)
    return True
