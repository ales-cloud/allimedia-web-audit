#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
# Úplná konfigurace může obsahovat tajemství; zůstává pouze v rource bez protokolování.
docker compose -f compose.yaml -f compose.crawler.yaml -f compose.browser.yaml -f compose.pdf.yaml -f compose.manual-live.yaml --profile crawler --profile browser --profile pdf config --format json |
    docker run --rm --network none -i -v "$PWD/tests/Integration/BrowserQueue/compose-config.mjs:/test.mjs:ro" node:22-bookworm-slim@sha256:c3de60bf2f9dd0ac6370e6117950ff62d6e339527e7472301c9c78a017978392 node /test.mjs
