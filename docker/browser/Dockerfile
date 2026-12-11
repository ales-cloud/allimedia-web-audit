FROM mcr.microsoft.com/playwright:v1.64.0-noble@sha256:06a9939e57531807f8d5fd76ce44b53165ffb7d7501d87ab10e285c20b1e971f
WORKDIR /worker
COPY docker/browser/package.json docker/browser/package-lock.json ./
RUN npm ci --omit=dev --ignore-scripts && mkdir /run/browser && chown 1000:1000 /run/browser && chmod 0700 /run/browser
COPY docker/browser/*.mjs ./
USER 1000:1000
ENV HOME=/tmp
CMD ["node", "server.mjs"]
