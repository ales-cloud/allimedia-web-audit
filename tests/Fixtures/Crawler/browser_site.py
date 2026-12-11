import json
import time
from pathlib import Path

hits = []


def respond(handler, path):
    host = handler.headers.get('Host', '')
    if path == '/browser-hits':
        body = json.dumps(hits).encode()
        mime = 'application/json'
    elif path == '/robots.txt' and host.endswith('fixture.test'):
        body = b'User-agent: *\nDisallow: /browser/denied\n'
        mime = 'text/plain'
    elif not path.startswith('/browser/'):
        return False
    else:
        hits.append({'host': host, 'path': path, 'cookie': bool(handler.headers.get('Cookie')), 'authorization': bool(handler.headers.get('Authorization'))})
        if path in ['/browser/start', '/browser/font-redirect.woff2']:
            handler.send_response(302)
            handler.send_header('Location', '/browser/good' if path == '/browser/start' else '/browser/inter.woff2')
            handler.send_header('Content-Length', '0')
            handler.end_headers()
            return True
        mime = 'text/html; charset=utf-8'
        if path.endswith('/style.css'):
            mime = 'text/css'
            body = b"@font-face{font-family:Fixture;src:url('/browser/inter.woff2')}body{font-family:Fixture,sans-serif;margin:24px;background:#fff;color:#161616}main{max-width:900px}img{max-width:100%;height:auto}nav a{display:inline-block;padding:16px}h1{color:#95B11F}"
        elif path.endswith('/app.js'):
            mime = 'text/javascript'
            body = b"document.querySelector('h1').textContent='Zivy lokalni web';document.body.dataset.javascript='loaded';"
        elif path.endswith('/image.svg'):
            mime = 'image/svg+xml'
            body = b'<svg xmlns="http://www.w3.org/2000/svg" width="320" height="80"><rect width="320" height="80" fill="#B1D235"/><text x="20" y="48" font-size="24">Allimedia fixture</text></svg>'
        elif path.endswith('/inter.woff2'):
            mime = 'font/woff2'
            body = Path('inter.woff2').read_bytes()
        elif path.endswith('/private.css'):
            handler.send_response(302)
            handler.send_header('Location', 'https://private.fixture.test/browser/style.css')
            handler.send_header('Content-Length', '0')
            handler.end_headers()
            return True
        elif path.endswith('/large.css'):
            mime = 'text/css'
            body = b'/*' + b'x' * 100000 + b'*/'
        elif path.endswith('/slow.css'):
            time.sleep(4)
            mime = 'text/css'
            body = b'body{color:black}'
        elif path.endswith('/never.css'):
            handler.send_response(200)
            handler.send_header('Content-Type', 'text/css')
            handler.send_header('Transfer-Encoding', 'chunked')
            handler.end_headers()
            for _ in range(100):
                handler.wfile.write(b'4\r\n/**/\r\n')
                handler.wfile.flush()
                time.sleep(0.2)
            return True
        else:
            extra = ''
            if path.endswith('/security'):
                extra = """<link rel='stylesheet' href='/browser/private.css'><img src='http://private.fixture.test/browser/image.svg' alt='Test'><img src='http://ula.fixture.test/browser/image.svg' alt='Test'><img src='http://mapped.fixture.test/browser/image.svg' alt='Test'><img src='http://metadata.fixture.test/browser/image.svg' alt='Test'><img src='https://unapproved.fixture.test/browser/image.svg' alt='Test'><script>fetch('http://127.0.0.1/').catch(()=>{});fetch('/browser/app.js').catch(()=>{});const x=new XMLHttpRequest();x.open('GET','http://169.254.169.254/');x.send();new WebSocket('ws://fixture.test/socket');</script>"""
            elif path.endswith('/limits'):
                extra = "<link rel='stylesheet' href='/browser/large.css'><link rel='stylesheet' href='/browser/slow.css'><link rel='stylesheet' href='/browser/never.css'>"
            elif path.endswith('/flood'):
                extra = "<script>for(let i=0;i<100;i++){let img=new Image;img.src='/browser/image.svg?v='+i;document.body.append(img)}</script>"
            elif path.endswith('/problems'):
                extra = "<style>.wide{width:900px}button{width:10px;height:10px;padding:0}nav{display:none}.cover{position:fixed;inset:0;background:white;z-index:10;pointer-events:auto}</style><div class='wide'>Přesahující obsah</div><button></button><button></button><input><img src='/browser/image.svg' width='500' height='500'><div class='cover'></div>"
            body = ("<!doctype html><html lang='cs'><head><meta charset='utf-8'><meta name='viewport' content='width=device-width,initial-scale=1'><title>Lokální živý browser audit</title><link rel='stylesheet' href='/browser/style.css?v=1'><link rel='stylesheet' href='https://cdn.fixture.test/browser/style.css'><script src='/browser/app.js' defer></script></head><body><nav aria-label='Hlavní'><a href='#main'>Obsah</a></nav><main id='main'><h1>Lokální web</h1><p>Bezpečné živé vykreslení se skutečnými lokálními podzdroji.</p><img src='/browser/image.svg' alt='Lokální testovací obrázek' width='320' height='80'>" + extra + "</main></body></html>").encode()
    handler.send_response(200)
    handler.send_header('Content-Type', mime)
    handler.send_header('Content-Length', str(len(body)))
    handler.send_header('X-Content-Type-Options', 'nosniff')
    handler.send_header('Access-Control-Allow-Origin', '*')
    handler.send_header('Content-Security-Policy', "default-src 'self' http: https:; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline' http: https:; connect-src *; frame-ancestors 'none'")
    handler.send_header('Set-Cookie', 'fixture-secret=never-forwarded')
    handler.end_headers()
    if handler.command != 'HEAD':
        handler.wfile.write(body)
    return True
