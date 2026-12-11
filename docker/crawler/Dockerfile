FROM python:3.13-slim-bookworm@sha256:a1165e272e578941b84abc79e4ab38a0305cd12803a5c4247979ac7655f4d641 AS fixtures
RUN apt-get update && apt-get install -y --no-install-recommends openssl \
    && rm -rf /var/lib/apt/lists/* && pip install --no-cache-dir dnslib==0.9.26
WORKDIR /fixtures
RUN openssl req -x509 -newkey rsa:2048 -nodes -days 3650 \
    -keyout key.pem -out cert.pem -subj /CN=fixture.test \
    -addext 'subjectAltName=DNS:fixture.test,DNS:*.fixture.test,DNS:live.example.com'
COPY tests/Fixtures/Crawler/server.py ./server.py
COPY tests/Fixtures/Crawler/manual_site.py ./manual_site.py
COPY tests/Fixtures/Crawler/browser_site.py tests/Fixtures/Crawler/inter.woff2 tests/Fixtures/Crawler/INTER-LICENSE ./
CMD ["python", "server.py"]

FROM php:8.4-cli-bookworm@sha256:836ac6c672d1372a47c8fd61b625015bd07760f493fb2eaab2087636498a2b4b AS runtime
RUN apt-get update && apt-get install -y --no-install-recommends \
    libicu-dev libonig-dev iptables util-linux ca-certificates unzip \
    && docker-php-ext-install -j2 intl mbstring pcntl \
    && rm -rf /var/lib/apt/lists/* \
    && groupadd -g 1000 crawler && useradd -u 1000 -g 1000 crawler \
    && mkdir -p /run/crawler && chown 1000:1000 /run/crawler && chmod 0700 /run/crawler
WORKDIR /worker
COPY --from=composer:2.10.2@sha256:5946476338742b200bb9ff88f8be56275ddae4b3949c72305cb0dbf10cfcb760 /usr/bin/composer /usr/local/bin/composer
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-interaction --prefer-dist
COPY app/Modules/Crawling ./app/Modules/Crawling
COPY app/Modules/Security ./app/Modules/Security
COPY app/Modules/Audit/Data/PageSnapshot.php ./app/Modules/Audit/Data/PageSnapshot.php
COPY docker/crawler ./runtime
RUN printf 'memory_limit=128M\ndisplay_errors=Off\nlog_errors=On\n' > /usr/local/etc/php/conf.d/crawler.ini
ENTRYPOINT ["sh", "/worker/runtime/entrypoint.sh"]

FROM runtime AS integration
COPY --from=fixtures /fixtures/cert.pem /usr/local/share/ca-certificates/crawler-fixture.crt
RUN update-ca-certificates
COPY tests/Integration/Crawler ./tests
