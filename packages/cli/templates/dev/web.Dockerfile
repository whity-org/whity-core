# Written by `whity dev`. Whity's web app with its build tools, so a screen
# shows as soon as you save it. Never for production: it is a development server.
FROM node:24-bookworm-slim AS manifests
WORKDIR /src
COPY package.json package-lock.json ./
COPY packages packages
COPY templates templates
COPY web/package.json web/package.json
RUN find packages templates -type f ! -regex '^[^/]*/[^/]*/\(package\.json\|bin/.*\)$' -delete \
    && find packages templates -mindepth 1 -type d -empty -delete

FROM node:24-bookworm-slim
ENV NEXT_TELEMETRY_DISABLED=1
WORKDIR /app
COPY --from=manifests /src/ ./
RUN npm ci --no-audit --no-fund
COPY packages packages
COPY templates templates
COPY web web
COPY src/Core/CoreVersion.php src/Core/CoreVersion.php
RUN mkdir -p plugins
