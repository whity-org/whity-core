# whity-web — the Next.js frontend, published as its OWN release image
# (WHIT-588). Before this existed, a deployment assembled purely from published
# release artifacts got an API and no user interface: release.yml built only the
# PHP image, so docker-compose.staging-remote.yml had nothing to reference and
# `/api/health` went green with nobody able to log in.
#
# WHY A SECOND IMAGE rather than folding the frontend into the root Dockerfile:
# the two tiers are different runtimes with different process models — a
# FrankenPHP worker pool serving public/ and a Node server running `next start`.
# One container would need a supervisor to keep two unrelated processes alive
# and would tie the two tiers' restart, scaling and rollback to each other,
# while the release tags already give us the coupling that actually matters:
# both images are built by the same gated job and carry the same tag, so a
# deployment can never mix a v0.2.0 API with a v0.1.0 UI.
#
# Build from the REPO ROOT — `web` is an npm workspace that imports packages/*
# and shares the single root lockfile, so nothing smaller than the repo root
# installs:
#   docker build -f web/Dockerfile -t whity-web:dev .
# `web/Dockerfile.dockerignore` (not the root .dockerignore) shapes this
# build's context — see that file's header comment for why it is mandatory.
#
# Node 22 is the version CI validates the frontend against (the `web` job in
# .github/workflows/automated-tests.yml and release.yml).
#
# Two stages: `build` installs the whole workspace — the Next/TypeScript
# toolchain lives in devDependencies — and produces .next; `runtime` inherits
# that tree with devDependencies pruned away, because `next` itself is a runtime
# dependency but everything that produced the build is not.

# Only the workspace manifests (and their bin/ files, so `npm ci` links the
# `whity` and `whity-tokens` commands as before), so the `npm ci` layer below is
# keyed on them and nothing else (WHIT-1340). COPY cannot keep the directory
# shape of a glob like packages/*/package.json, so this stage copies the trees
# and deletes everything but each workspace's package.json. BuildKit keys the
# `COPY --from=manifests` that follows on the CONTENT of what this stage
# leaves, so a commit that changes packages/ui/src, and not a manifest, reuses
# the cached install from the registry cache (images.yml).
FROM node:24.23.0-bookworm-slim AS manifests
WORKDIR /src
COPY package.json package-lock.json ./
COPY packages packages
COPY templates templates
COPY web/package.json web/package.json
RUN find packages templates -type f ! -regex '^[^/]*/[^/]*/\(package\.json\|bin/.*\)$' -delete \
    && find packages templates -mindepth 1 -type d -empty -delete

FROM node:24.23.0-bookworm-slim AS build

# Deliberately NOT NODE_ENV=production in this stage: that would make `npm ci`
# skip the devDependencies that ARE the build toolchain.
ENV NEXT_TELEMETRY_DISABLED=1

WORKDIR /app

# Manifests before sources so the dependency layer is cached independently of
# frontend churn. EVERY workspace the root package.json declares has to be here
# — including web's own manifest, ahead of its source: a workspace missing from
# the tree does not fail `npm ci`, it silently drops that workspace's
# dependencies and the failure surfaces much later as `next: not found`.
# The `manifests` stage above supplies exactly those files. No workspace has an
# install script, so nothing in `npm ci` needs a workspace's other sources.
COPY --from=manifests /src/ ./
RUN npm ci

# Now the sources. templates/ contributes only its package.json
# (Dockerfile.dockerignore drops the rest); packages/ arrives whole because web
# consumes @whity/ui as source, not as a build artifact.
COPY packages packages
COPY templates templates
COPY web web
# Plugin web extensions (@whity/plugin-sdk/web): each plugin's web/ folder and
# nothing else of it (Dockerfile.dockerignore keeps the PHP out). `prebuild`
# regenerates web/lib/generated/plugin-web-extensions.tsx from what is here, so
# a product image built with its own plugins in plugins/ compiles their screens
# in, and the plain Whity image compiles the reference plugins this repo tracks.
COPY plugins plugins
# A plugin web extension's own libraries (plugins/<P>/web/package.json and its
# lockfile): npm ci beside the plugin's code, without peers, so the host's React
# stays the only one. Nothing to do for plugins without a package.json.
# A plugin whose libraries come from a private registry (GitHub Packages, say)
# names it in plugins/<P>/web/.npmrc with `_authToken=${NODE_AUTH_TOKEN}`, and
# the build passes the token as the optional BuildKit secret `plugin_npm_token`:
#   docker build --secret id=plugin_npm_token,env=PLUGIN_NPM_TOKEN -f web/Dockerfile .
# A secret mount is never written to a layer, and the variable lives only for
# this one RUN. Without the secret the token is empty: public registries work.
RUN --mount=type=secret,id=plugin_npm_token,required=false \
    NODE_AUTH_TOKEN="$(cat /run/secrets/plugin_npm_token 2>/dev/null || true)" \
    node web/scripts/plugin-web-extensions.mjs --install

# The bundle's IDENTITY, baked in at build time (WHIT-587).
#
# next.config.ts freezes the commit and CoreVersion::VERSION into the bundle so
# /web-build can report which artefact this server loaded — the check that makes
# "the API updated and the UI did not" observable from outside the box.
#
# Both of its sources are absent from an image build unless supplied here: the
# build context is a copied tree with no .git, so `git rev-parse` fails, and
# src/ is not copied, so it cannot read the version out of CoreVersion.php.
# Without them every identifying field is null and the endpoint answers but
# cannot do its job — which is exactly how v0.2.2 shipped.
ARG WHITY_BUILD_COMMIT=""
ENV WHITY_BUILD_COMMIT=$WHITY_BUILD_COMMIT
COPY src/Core/CoreVersion.php src/Core/CoreVersion.php

# The same command the release `web` job gates on: the `prebuild` hook
# regenerates the shadcn registry, then `next build` compiles.
# The compiler's cache (about 1.9 GB) goes in the same step: nothing reads it
# again, and the runtime stage copies this whole tree (WHIT-1848). So it isn't
# written at all: on a slow disk that took longer than the build.
RUN WHITY_WEB_BUILD_CACHE=0 npm run build --workspace web && rm -rf web/.next/cache

# A build that cannot identify itself is not worth shipping: /web-build would
# answer 200 with every field null, which reads as "working" to anything
# checking it. Fail here, where it is one line to read, rather than in a
# deployment nobody is watching. This is the guard v0.2.2 did not have.
#
# #1138: the guard asks whether BUILD_ID NAMES A COMMIT, not merely whether it
# is non-empty. `next.config.ts` pins BUILD_ID to the build commit, so the
# emptiness check only ever caught "the file is missing" — an image built
# WITHOUT the WHITY_BUILD_COMMIT arg gets Next's own random id, which is
# non-empty, passes, and then serves `commit: null` from /web-build.
#
# Released images are gated by the release smoke job, so this never shipped.
# Images an operator builds themselves are not gated by anything else, and they
# are exactly the ones nobody is watching.
RUN test -s web/.next/BUILD_ID     || (echo "ERROR: web/.next/BUILD_ID is empty — build identity was not injected" && exit 1)
# 7-40 lowercase hex, not exactly 40: WHITY_BUILD_COMMIT is passed through
# verbatim, so an operator abbreviating a sha is identifying the build
# correctly and should not be refused. Next's own id is a mixed-case nanoid
# from a 64-character alphabet, which this shape excludes.
RUN grep -Eq '^[0-9a-f]{7,40}$' web/.next/BUILD_ID \
    || (echo "ERROR: web/.next/BUILD_ID is '$(cat web/.next/BUILD_ID)', which does not name a commit — build with --build-arg WHITY_BUILD_COMMIT=\$(git rev-parse HEAD)" && exit 1)

# Strip the toolchain from the tree the runtime stage inherits.
RUN npm prune --omit=dev

FROM node:24.23.0-bookworm-slim AS runtime

# Debian security fixes (WHIT-1463). Without this, the image carries whatever
# the node base image shipped, and Trivy blocks every develop image on fixed
# HIGH CVEs (zlib, zstd, PAM on 2026-11-28). APT_REFRESH is the build date, as
# in the root Dockerfile (WHIT-1391): it re-runs this layer once a day despite
# the registry layer cache.
ARG APT_REFRESH=""
RUN echo "apt refresh ${APT_REFRESH}" && apt-get update \
    && apt-get upgrade -y --no-install-recommends \
    && rm -rf /var/lib/apt/lists/*

ENV NODE_ENV=production
ENV NEXT_TELEMETRY_DISABLED=1

WORKDIR /app

# The whole pruned workspace, not just web/: dependencies are hoisted to the
# root node_modules and the workspace packages resolve through symlinks back
# into packages/, so the tree cannot be split apart. Owned by `node` because
# `next start` makes .next/cache and writes its runtime caches there.
COPY --from=build --chown=node:node /app /app

# `next start` is the only process this image runs, and it needs node alone.
# The npm, npx and corepack the node image bundles were never used here and
# carried their own dependency tree into the vulnerability scan (brace-expansion,
# pacote, sigstore, picomatch, ip-address...; WHIT-1221), so they are removed.
RUN rm -rf /usr/local/lib/node_modules/npm /usr/local/lib/node_modules/corepack \
    /usr/local/bin/npm /usr/local/bin/npx /usr/local/bin/corepack \
    /opt/yarn-* /usr/local/bin/yarn /usr/local/bin/yarnpkg

# Nothing here needs root, and the node image already ships this user.
USER node

# The backend origin is NOT baked in: web/lib/backend-url.ts reads
# WHITY_BACKEND_URL from the process environment on every call (never a
# NEXT_PUBLIC_* value, which Next would inline at build time), so this one
# published image serves every deployment. The orchestrator supplies it — see
# the `web` service in docker-compose.staging-remote.yml.
WORKDIR /app/web
EXPOSE 3000

CMD ["/app/node_modules/.bin/next", "start"]
