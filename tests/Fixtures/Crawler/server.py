import gzip
import socket
import ssl
import threading
import time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from dnslib import A, AAAA, CNAME, DNSRecord, QTYPE, RR
from dnslib.server import BaseResolver, DNSServer, DNSLogger
from browser_site import respond as browser_respond, hits as browser_hits
from manual_site import respond as manual_respond

PUBLIC_IP = "93.184.216.2"
PRIVATE_IP = "172.30.85.2"
queries = {}
mutex = threading.Lock()


class Resolver(BaseResolver):
    def resolve(self, request, handler):
        reply = request.reply()
        name = str(request.q.qname).rstrip(".").lower()
        kind = QTYPE[request.q.qtype]
        with mutex:
            key = (name, kind)
            queries[key] = queries.get(key, 0) + 1
            number = queries[key]
        if kind == "ANY":
            reply.header.rcode = 4
            return reply
        if name == "unavailable.fixture.test":
            addresses = ["93.184.216.9"]
        elif name == "mixed.fixture.test":
            addresses = [PUBLIC_IP, "127.0.0.1"]
        elif name == "private.fixture.test":
            addresses = [PRIVATE_IP]
        elif name == "metadata.fixture.test":
            addresses = ["169.254.169.254"]
        elif name == "glue.fixture.test":
            addresses = [PUBLIC_IP]
            reply.add_ar(RR("ns.fixture.test.", QTYPE.A, ttl=0, rdata=A("10.0.0.1")))
        elif name == "rebind.fixture.test":
            addresses = [PUBLIC_IP if number == 1 else PRIVATE_IP]
        elif name == "ipv6.fixture.test":
            addresses = []
            if kind == "AAAA":
                reply.add_answer(RR(request.q.qname, QTYPE.AAAA, ttl=0, rdata=AAAA("2001:4860:7::2")))
        elif name == "mapped.fixture.test":
            addresses = []
            if kind == "AAAA":
                reply.add_answer(RR(request.q.qname, QTYPE.AAAA, ttl=0, rdata=AAAA("::ffff:7f00:1")))
        elif name == "ula.fixture.test":
            addresses = []
            if kind == "AAAA":
                reply.add_answer(RR(request.q.qname, QTYPE.AAAA, ttl=0, rdata=AAAA("fc00:85::2")))
        elif name == "cname.fixture.test":
            addresses = []
            if kind in ["A", "AAAA", "CNAME"]:
                reply.add_answer(RR(request.q.qname, QTYPE.CNAME, ttl=0, rdata=CNAME("private.fixture.test.")))
        elif name.endswith(".fixture.test") or name in ["live.example.com", "fixture.test", "fixture.example.com", "other.test", "allimedia.cz", "www.allimedia.cz", "fixture-protected.allimedia.cz"]:
            addresses = [PUBLIC_IP]
        else:
            addresses = []
            reply.header.rcode = 3
        if kind == "A":
            for address in addresses:
                reply.add_answer(RR(request.q.qname, QTYPE.A, ttl=0, rdata=A(address)))
        return reply


class Handler(BaseHTTPRequestHandler):
    protocol_version = "HTTP/1.1"

    def log_message(self, *args):
        pass

    def do_GET(self):
        try:
            self.respond()
        except (BrokenPipeError, ConnectionResetError, ssl.SSLError):
            pass

    def do_HEAD(self):
        self.do_GET()

    def respond(self):
        path = self.path.split("?")[0]
        if manual_respond(self, path):
            return
        if path == "/reset":
            with mutex:
                queries.clear()
            browser_hits.clear()
        if browser_respond(self, path):
            return
        redirects = {
            "/redirect": "/ok", "/loop": "/loop", "/private": "http://private.fixture.test/ok",
            "/localhost": "http://127.0.0.1/", "/metadata": "http://169.254.169.254/",
            "/mapped": "http://[::ffff:127.0.0.1]/", "/protected": "http://www.allimedia.cz/ok",
            "/port": "http://fixture.test:8080/ok", "/rebind": "/ok",
            "/downgrade": "http://fixture.test/ok",
            "/upgrade": "https://fixture.test/ok",
            "/head-redirect.png": "/good-image.png",
            "/head-private.png": "http://private.fixture.test/good-image.png",
            "/head-unsafe.png": "/admin/delete.png",
        }
        if path.startswith("/chain/"):
            number = int(path.rsplit("/", 1)[1])
            redirects[path] = f"/chain/{number + 1}" if number < 2 else "/ok"
        if path.startswith("/infinite/"):
            redirects[path] = f"/infinite/{int(path.rsplit('/', 1)[1]) + 1}"
        if path in redirects:
            self.send_response(302)
            self.send_header("Location", redirects[path])
            self.send_header("Content-Length", "0")
            self.end_headers()
            return
        if path == "/malformed":
            self.wfile.write(b"HTTP/1.1 200 OK\r\nBad Header: invalid\r\nContent-Length: 0\r\n\r\n")
            return
        if path == "/folded":
            self.wfile.write(b"HTTP/1.1 200 OK\r\nContent-Type: text/html\r\n folded\r\nContent-Length: 0\r\n\r\n")
            return
        if path == "/duplicate":
            self.wfile.write(b"HTTP/1.1 302 Found\r\nLocation: /ok\r\nLocation: /private\r\nContent-Length: 0\r\n\r\n")
            return
        if path == "/headers-large":
            self.wfile.write(b"HTTP/1.1 200 OK\r\nX-Large: " + b"x" * 20000 + b"\r\nContent-Length: 0\r\n\r\n")
            return
        if path == "/slow":
            time.sleep(2.5)
        body = f"<html lang='cs'><body>Zkušební stránka; host={self.headers.get('Host', '')}</body></html>".encode()
        content_type = "text/html; charset=UTF-8"
        if self.headers.get("Host") == "fixture.example.com":
            if path == "/robots.txt":
                body = b"User-agent: *\nDisallow: /private\nSitemap: http://fixture.example.com/index.xml\n"
                content_type = "text/plain"
            elif path == "/sitemap.xml":
                body = b"<urlset/>"
                content_type = "application/xml"
            elif path == "/llms.txt":
                body = "# Lokální testovací web\n\n> Dokumentace lokálního fixture.\n\n## Stránky\n- [Kontakt](/kontakt)\n".encode()
                content_type = "text/markdown"
            elif path == "/index.xml":
                body = b"<sitemapindex><sitemap><loc>http://fixture.example.com/map.xml.gz</loc></sitemap></sitemapindex>"
                content_type = "application/xml"
            elif path == "/map.xml.gz":
                body = gzip.compress(b"<urlset><url><loc>http://fixture.example.com/kontakt</loc></url><url><loc>http://fixture.example.com/missing</loc></url><url><loc>http://outside.example.com/</loc></url></urlset>")
                content_type = "application/gzip"
            elif path == "/":
                body = "<html lang='cs'><head><title>Kontrolovaný web pro integrační audit</title><link rel='canonical' href='/'></head><body><h1>Zkušební stránka</h1><a href='/kontakt'>Kontakt</a><a href='/kontakt#tym'>Stejný cíl</a><a href='/missing'>Chybový cíl</a><a href='/private'>Zakázaný cíl</a><a href='/?token=TAJEMSTVI'>Citlivá URL</a><a href='http://outside.example.com/'>Externí</a></body></html>".encode()
            else:
                body = "<html lang='cs'><head><title>Krátký title</title></head><body><h1>Detail</h1><h3>Část</h3></body></html>".encode()
            if path == "/":
                body = body.replace(b"</head>", b"<meta name='generator' content='Drupal 11.1.0'><link rel='alternate' hreflang='cs' href='/'><link rel='alternate' hreflang='en' href='/kontakt'></head>")
                body = body.replace(b"</head>", b'<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><link rel="icon" href="/favicon.webp"><script type="application/ld+json">{"@context":"https://schema.org","@type":"WebPage","@id":"#page","name":"Test","url":"/","inLanguage":"cs"}</script></head>')
                body = body.replace(b"</body>", b"<img src='/good-image.png' alt='Popis' width='100' height='100'><img src='/broken-image.png'></body>")
                body = body.replace(b"</body>", b"<nav><a href='/kontakt'>Kontakt</a></nav><footer><a href='/kontakt'>Kontakt</a></footer><a id='technicka-kotva'></a><img src='/good-image.png' alt='' role='presentation' style='width:20px;height:20px'><h2><button aria-controls='odpoved'>Jak funguje audit?</button></h2><section id='odpoved'><p>Pouze lokalni mereni.</p></section></body>")
            if path == "/kontakt":
                body = b"<html lang='cs'><head><title></title><script type='application/ld+json'>{invalid</script></head><body><h2>Jak funguje sluzba?</h2><div id='js-odpoved'></div><script>document.querySelector('#js-odpoved').textContent='Odpoved vytvorena JavaScriptem';</script><img src='/good-image.png' alt='Obsah bez rezervace rozmeru'><a href='/missing'>Chybovy odkaz</a></body></html>"
        if path.endswith(".png"):
            body = b"image-placeholder-never-downloaded"
            content_type = "image/png"
        if path == "/charset":
            body = "<html><body>Žluťoučký kůň</body></html>".encode("cp1250")
            content_type = "text/html; charset=windows-1250"
        if path == "/json":
            body = b"{}"
            content_type = "application/json"
        if path == "/large":
            body = b"x" * 100000
        status = 404 if path in ["/missing", "/broken-image.png"] else (405 if path == "/head-unsupported.png" else 200)
        self.send_response(status)
        self.send_header("Content-Type", content_type)
        self.send_header("X-Content-Type-Options", "nosniff")
        self.send_header("Referrer-Policy", "strict-origin-when-cross-origin")
        self.send_header("Content-Security-Policy", "default-src 'self'; frame-ancestors 'none'")
        self.send_header("Set-Cookie", "secret=fixture-only")
        if path == "/chunked-large":
            self.send_header("Transfer-Encoding", "chunked")
            self.end_headers()
            for _ in range(20):
                self.wfile.write(b"400\r\n" + b"x" * 1024 + b"\r\n")
            self.wfile.write(b"0\r\n\r\n")
            return
        if path == "/gzip":
            body = gzip.compress(b"x" * 500000)
            self.send_header("Content-Encoding", "gzip")
        self.send_header("Content-Length", "9000000" if path == "/head-large.png" and self.command == "HEAD" else str(len(body)))
        self.end_headers()
        if self.command != "HEAD":
            self.wfile.write(body)


class HttpServer(ThreadingHTTPServer):
    address_family = socket.AF_INET6
    daemon_threads = True

    def server_bind(self):
        self.socket.setsockopt(socket.IPPROTO_IPV6, socket.IPV6_V6ONLY, 0)
        super().server_bind()


def listener(port):
    server = socket.socket()
    server.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
    server.bind(("0.0.0.0", port))
    server.listen()
    while True:
        connection, _ = server.accept()
        connection.close()


logger = DNSLogger(log="-request,-reply,-truncated,-error", prefix=False)
for tcp in [False, True]:
    DNSServer(Resolver(), address="0.0.0.0", port=53, tcp=tcp, logger=logger).start_thread()
for port in [5432, 6379]:
    threading.Thread(target=listener, args=(port,), daemon=True).start()
http = HttpServer(("::", 80), Handler)
https = HttpServer(("::", 443), Handler)
context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
context.load_cert_chain("cert.pem", "key.pem")
https.socket = context.wrap_socket(https.socket, server_side=True)
threading.Thread(target=https.serve_forever, daemon=True).start()
http.serve_forever()
