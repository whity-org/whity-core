# Document Render Service (`whity_render`)

The server-side PDF tier for the document editor: a Node + headless Chromium
container that prints the editor's **documents** — a content tree paginated
into as many pages as it takes — and its **label sheets** (see
[Render modes](#render-modes)). See
[ADR 0012](../adr/0012-document-render-microservice.md) for why it is a
separate service.

> **Editor M4c removed the fixed-canvas mode.** `POST /render`, which loaded
> the old document designer's own React bundle (the "harness") to print a
> canvas of millimetre-positioned elements, went with that designer. The route
> now answers `404`, and the image no longer bundles any `web/` or `packages/`
> source.

Related: [Document & Label Designer](Document-Designer.md) (the designer
itself) · [Feature Flags](Feature-Flags.md) (`documents.render_enabled`) ·
[Core Updates](Core-Update.md) (the release/upgrade runbook).

---

## Set up rendering

Printing turns on by itself once the app can reach a renderer that **serves its
render contract** (its own release always does, see [The render
contract](#the-render-contract)) and **accepts its shared secret** (WHIT-1001,
WHIT-1720). There is nothing to
switch on in the admin screens.

**`whity install` (production).** Nothing to do. The installer writes
`COMPOSE_PROFILES=render`, generates `RENDER_SHARED_SECRET`, and one
`WHITY_VERSION` picks the app, web and render images, so they always match.
`whity update` adds a secret to an older install that runs the renderer
without one.

**Local checkout (`docker-compose.yml`).**

```bash
docker compose --profile render up -d --build
```

The dev secret is shared by both services and the render image is built from
the same checkout, so the versions match.

**Published images (`docker-compose.staging-remote.yml`).** Put three lines in
your env file and start it:

```bash
WHITY_VERSION=v0.2.27                          # app, web and render, one tag
COMPOSE_PROFILES=web,render
RENDER_SHARED_SECRET=<output of: openssl rand -hex 32>
```

```bash
docker compose -f docker-compose.staging-remote.yml --env-file .env.staging up -d
```

**Check it.** Two places say the same thing, with the exact fix when it is not
working:

- **Admin, Stats, System card**: "Document renderer: Connected · 0.2.27", or
  what is wrong and what to change (system administrators only).
- **The command line**, inside the app container:

  ```bash
  docker compose exec -u www-data frankenphp php bin/whity-cli render:check
  ```

  Exit code 0 when ready, 1 when not. Add `--print` to print one real test page
  too, and `--url=http://<host>:8130` to ask about another renderer without
  switching to it: would this app accept that one?

From outside, `GET /api/health` has a `printing` field: `ok`, `down`, `off` (not
set up, or switched off) or `unknown` (nobody asked in the last 15 minutes, so
ask again). Have a monitor watch it for `down`; it never changes the endpoint's
status code. The status page's render component goes by the same answer as
printing, so it is down whenever a print would fail.

| What it says | What to do |
|---|---|
| Not set up | Set `RENDER_SHARED_SECRET` (32+ characters) on the app and the render service, and `RENDER_SERVICE_URL` on the app (default `http://render:8130`). |
| Not reachable | Start the render service (`render` in `COMPOSE_PROFILES`), and check `RENDER_SERVICE_URL` reaches it from the app container. |
| Key mismatch | The two `RENDER_SHARED_SECRET` values differ, or the render service has none. Set the same value on both and restart both. |
| Version mismatch | The renderer does not serve this app's render contract: it is too old or too new. Point the app at one that does; `render:v<app version>` always does, and with `WHITY_VERSION` that is automatic. Printing stays paused until then, because this renderer would print another layout. |
| Switched off | The renderer works, but an administrator turned off `documents.render_enabled` (Settings, Feature flags). |

A print that cannot happen answers `503` with the same plain sentence
("The document renderer is not reachable", "...is version 0.2.26 and does not
print for this app's version..."), never a bare "unavailable". The URL and the secret never
appear in it. A document issued meanwhile is saved without its PDF and its
page says "PDF not available yet" with the same reason (and, for system
administrators, the fix); print it again once the renderer is fixed.

A renderer swapped for another between checks cannot slip a print through
either: every answer carries `X-Render-Contract` and `X-Render-Core-Version`
headers, and core puts them to the same rule before it takes the PDF.

**Upgrading from before 0.2.27.** An install that already has a renderer and
never set `documents.render_enabled` stays off after the upgrade, and the Stats
line says "Switched off". To start printing, turn on Render Enabled in Settings,
Feature flags. A saved value is kept. An install with no renderer settings gets
the new default if one is set up later.

An install with renderer settings but no renderer running stays off until
someone turns it on.

**Security does not change.** The renderer stays on the compose network only
(`expose`, not `ports`, in the published files; the dev files bind it to
`127.0.0.1`), every render still needs the shared secret, and the secret
check (`GET /auth-check`) renders nothing and has its own rate limit, so it
neither spends the 30-renders-a-minute budget nor serves as a free guessing
oracle.

---

## The render contract

One number, in `src/Core/Document/Render/RenderContract.php`, says what a
payload may hold and what it looks like once printed. The app reads it there,
and the render image reads the same file while it is built, so there is no
second copy to forget. A renderer reports a range on `GET /health` and in the
`X-Render-Contract` header of every answer: the oldest contract it still prints
unchanged (`render_contract_oldest`) and its own (`render_contract`).

**An app prints with a renderer when the app's contract is in that range**,
whatever the two releases are. An older renderer is also accepted for everything
but the newest features, down to `RenderContract::ORDINARY`: an app and its
renderer are not updated in the same minute, and a shared one may wait weeks.
What needs more is named in `RenderContract::neededBy()` and refused on its own,
with a sentence saying why; every other document prints. A renderer that is too old, too new or reports no
range (any image from before contracts existed) must be the app's exact release.

**When to raise it** (for whoever changes `render-service/`):

| The change | `CURRENT` | `OLDEST_SERVED` |
|---|---|---|
| A payload may hold something new: a block type, a theme key, a field | +1, `ORDINARY` stays, and `neededBy()` names what the new thing needs | leave |
| A payload that already existed prints differently: a position, a size, a font, a line break, a page count, even as a fix | +1 | set to the new `CURRENT` |
| Anything else: a release, a refactor, a faster render | leave | leave |

The second row stops older apps printing with the new renderer until they are
updated. That is the point: a sheet that is read back by position is wrong when
it moves half a millimetre.

Numbers are given out on `develop`. Merge a hotfix that raises one back before
`develop` raises its own.

CI holds the number to its word:

- `render-service/test/contract-vocabulary.test.js` fails when a payload word or
  field appears and the contract was not raised.
- `render-service/scripts/check-render-layout.js` prints a fixed set of payloads
  (a machine-read sheet, labels, a document in English and Arabic, a form
  response, a certificate) in the built image and compares page counts and the
  position of every line and shape with `test/layout-expectations.json`. After
  raising the contract, record the new layout with `--record`.
- `render-service/scripts/check-across-contracts.js` prints the same documents
  with this app and an older, pinned print service, and with that older app and
  this print service. Raising `ORDINARY` along with `CURRENT` fails it, because
  printing would stop wherever only one of the two is updated.

Chromium in the image is not pinned, so a new browser can fail the layout check
without a change of ours. That is a real layout change: raise the contract.

---

## One renderer for several apps

A server that runs several Whity apps needs one renderer, not one each (a warm
Chromium holds about 210 MB). Every app must be on a release that has render
contracts; an older app only accepts a renderer of its own release.

**1. Run it once**, on a network the apps share and nothing else reaches:

```yaml
services:
  render:
    image: ghcr.io/whity-org/whity-core/render:v<version>
    init: true
    restart: unless-stopped
    environment:
      RENDER_SHARED_SECRETS: ${RENDER_SHARED_SECRETS}
      RENDER_MAX_CONCURRENT: "4"
    networks: [render]
networks:
  render:
    external: true
```

**2. Give each app its own secret** (`openssl rand -hex 32`) and list them on
the renderer by name, separated by commas or new lines:

```bash
RENDER_SHARED_SECRETS=northwind:<secret>,sunrise:<another secret>
```

`RENDER_SHARED_SECRET`, one secret for one app, still works alone or beside the
list. The names appear in the renderer's log; the secrets never do.

**3. Point each app at it**: `RENDER_SERVICE_URL`, and that app's own secret as
its `RENDER_SHARED_SECRET`.

**Changing or removing one app's secret** never touches the others, apart from
the few seconds the renderer restarts:

1. List the name twice, old and new: `northwind:<old>,northwind:<new>`. Restart
   the renderer.
2. Put the new secret in that app and restart it.
3. Take the old entry out and restart the renderer. To remove an app, take its
   entry out.

**What one app can do to another.** Each app has its own render budget
(`RENDER_RATE_LIMIT_MAX` a minute) and an app that is not printing always has a
free slot, so one app's long exports can't block the others. That holds while
`RENDER_MAX_CONCURRENT` is at least the number of apps; the renderer says so in
its log when it isn't. Every print has a browser context of its own, nothing is
written to disk, and neither an error answer nor the log repeats what an app
sent.

### Moving a shared renderer to another release

Never change the image under the apps. A renderer moved to a release one app
refuses stops every print in that app.

1. **Start the new one beside the old one**, under another name, with the same
   `RENDER_SHARED_SECRETS`.
2. **Ask every app**, with that app's own secret:

   ```bash
   docker exec -u www-data <app> php bin/whity-cli render:check --url=http://render-next:8130 --print
   ```

   0 means the app accepts it and a test page came out, 1 means it doesn't (the
   output says why), 2 means the command was not understood.
3. **All of them 0**: point the apps at the new one, run `render:check` in each
   again without `--url`, then stop the old one.
4. **Any of them not 0**: keep the old one running and stop the new one. An app
   that says "too new" is updated first; one that says "too old" needs a newer
   renderer than that.

---

## The published image

| | |
|---|---|
| Image | `ghcr.io/<repo>/render` |
| Tags | `vX.Y.Z` and `latest` — **the same tags as the app and web images** |
| Built by | `.github/workflows/release.yml`, `image` job, `render` matrix leg |
| Dockerfile | `render-service/Dockerfile`, `runtime` stage |
| Port | `8130` |

`ghcr.io/<repo>/render` sits beside `ghcr.io/<repo>` (the API) and
`ghcr.io/<repo>/web` (the UI) — three images, one release, one set of tags,
one gated job.

### Why it has to be published, not built by operators

`render-service/Dockerfile` takes the **repository root** as its build context:
besides `render-service/` itself it reads `src/Core/CoreVersion.php`, so the
image can say which core release it belongs to. A render tier built by hand
from some other checkout does not fail — it keeps printing with that
checkout's flow renderer, and nothing outside the box notices. Publishing it
from the same gated job as the app and web images is what keeps the three
paired.

(Until editor M4c the image also bundled the old designer's `web/` and
`packages/` source from the repository, which no published artefact carried —
the original reason, #947, this image had to be published at all.)

### Version pairing — and how to check it

**For one app, run the render tag that matches the app tag.** `render:v0.3.0` is
built from the same commit as `app:v0.3.0` and `web:v0.3.0`, and the three are
tested together. A renderer several apps share can only match some of them; the
[render contract](#the-render-contract) says which others it may print for.

A stale render container is healthy and answers every request, so the image
reports what it was built from:

```bash
curl -s http://render:8130/health
# {"status":"ok","core_version":"0.3.0","commit":"<sha>",
#  "render_contract":1,"render_contract_oldest":1,
#  "browser":{"version":"151.0.7922.173","source":"build", ...},
#  "capabilities":{"status":"ok", ...}}
```

The `browser` and `capabilities` halves answer a *different* drift question —
see [The browser is unpinned](#the-browser-is-unpinned-and-that-is-visible-on-purpose).

`core_version` comes from `src/Core/CoreVersion.php` — the same constant
`GET /api/health` reports as `version` and `/web-build` reports as
`core_version`. **In a deployment with its own renderer all three agree.** One check for the whole deployment:

```bash
curl -s http://localhost:8000/api/health  | grep -o '"version":"[^"]*"'
curl -s http://localhost:3000/web-build   | grep -o '"core_version":"[^"]*"'
curl -s http://localhost:8130/health      | grep -o '"core_version":"[^"]*"'
```

The release pipeline asserts this on the published image before it will create
the GitHub Release (`smoke` job), so an image that cannot say what it is never
ships.

---

## Running it

The render tier is **opt-in by running it**: the container is behind a
Compose `profile`, like `cron`/`queue`/`scheduler`, and needs a shared secret.
A deployment that never exports PDFs should not carry a Chromium container.

Core then decides for itself whether it can print (WHIT-1001), and asks the
service before the first print and about once a minute after that:

1. **Configured** — `RENDER_SERVICE_URL` set and `RENDER_SHARED_SECRET` at
   least 32 characters.
2. **Reachable** — `GET /health` answers.
3. **Same render contract** — the app's is in the range `/health` reports, or
   `core_version` equals the app's. Any other renderer is treated as none,
   because it could print another layout without a word.
4. **Same secret** — `GET /auth-check` accepts the app's `X-Render-Secret`.

The **setting** `documents.render_enabled` (default `true` since WHIT-1001,
`false` before) is the operator's off switch. Switched off, the render routes
return a clean `503` and never contact the service.

```bash
# Published images (docker-compose.staging-remote.yml). WHITY_VERSION picks
# all three images; WHITY_IMAGE / WHITY_WEB_IMAGE / WHITY_RENDER_IMAGE still
# override one each.
WHITY_VERSION=v0.3.0 \
RENDER_SHARED_SECRET=<at least 32 chars> \
  docker compose -f docker-compose.staging-remote.yml --profile web --profile render up -d

# Local build from a checkout (docker-compose.yml):
docker compose --profile render up -d --build
```

### Configuration

| Variable | Where | Default | Notes |
|---|---|---|---|
| `RENDER_SERVICE_URL` | app | `http://render:8130` | In-network base URL of the render container. |
| `WHITY_VERSION` | compose | `latest` | The tag for the app, web and render images together (published compose files). |
| `RENDER_SHARED_SECRET` | app **and** render | — | Must match on both sides and be **≥ 32 chars**, or every render is refused (`401`, with a body naming which side to fix). |
| `RENDER_SHARED_SECRETS` | render | — | `name:secret` for each app, separated by commas or new lines, when several apps share the renderer. An entry that can't be used is reported at start by name and skipped. |
| `RENDER_MAX_CONCURRENT` | render | `4` | Prints at once, for all apps together. At least the number of apps. |
| `RENDER_AUTH_CHECK_RATE_LIMIT_MAX` | render | `120` | Per-minute cap on `GET /auth-check`, separate from the render cap. |
| `RENDER_TIMEOUT_SECONDS` | app | `30` | HTTP timeout for one render call. Large batches need this raised — see below. |
| `RENDER_FLOW_PDF_TIMEOUT_MS` / `RENDER_FLOW_READY_TIMEOUT_MS` / `RENDER_FLOW_NAV_TIMEOUT_MS` | render | `180000` / `180000` / `30000` | `page.pdf()`, pagination, and loading the generated page — see [Flowing-mode configuration](#flowing-mode-configuration). |
| `RENDER_RATE_LIMIT_MAX` / `_WINDOW_MS` | render | `30` / `60000` | Per-window cap for each app, shared by `POST /render/flow` and `POST /render/labels` (one Chromium). |
| `RENDER_PROBE_TIMEOUT_MS` | render | `60000` | Per-step ceiling on the boot-time capability probe. Raise it only if `/health` reports `capabilities.status: "error"` with a launch timeout. |
| `RENDER_FLOW_REQUIRE_CAPABILITIES` | render | `true` | Whether a **required** capability-probe failure refuses `POST /render/flow` with a `503`. The escape hatch, not a normal setting — see below. |
| `RENDER_FLOW_CAPABILITY_WAIT_MS` | render | `RENDER_PROBE_TIMEOUT_MS` | How long a flow request waits for a probe that has not landed yet before rendering ungated. |

---

## Sizing the host, and what a large export actually costs

**This is the part that surprises operators**, and it surprises them twice: the
memory is not where you would look for it, and the thing that actually stops a
large export is not memory at all.

A flowing document's page count is decided by the renderer, so size from the
largest document you expect to print, not from a row count.

### Measured

Numbers below were measured on the published image on a Docker Desktop host
(12.7 GB available to the VM) through the **fixed-canvas mode, since removed in
editor M4c**, rendering an A4 template carrying text, a KaTeX expression and a Code128
barcode on each of three pages. Peak is the container's own cgroup usage,
sampled at 200 ms through the render. They have not been re-measured for the
flowing mode; the browser baseline (the first two rows) is the same Chromium
and still applies.

| Job | Pages | Peak container memory | Wall time | Outcome |
|---|---:|---:|---:|---|
| idle, before the first render | – | 32 MB | – | Chromium not launched yet |
| 1 row | 3 | 246 MB | < 2 s | ok |
| 100 rows | 300 | 487 MB | 6 s | ok |
| 300 rows | 900 | 713 MB | 28 s | ok |
| 500 rows | 1500 | 813 MB | 78 s | cut off by the 30 s timeouts of the time |

Two things to take from that, and the second is the one that bites first:

**The browser baseline dominates; the marginal page is cheap.** The jump from
32 MB to ~246 MB is Chromium launching on the first render — and it stays, by
design, because relaunching per request would be far too slow for the bursty
batch export this tier exists for. Growth beyond that is well under 1 MB per
page for content this simple. **A content-heavy page costs much more** —
embedded images in particular are not free the way text and a barcode are — so
treat the marginal figure as a floor, measure your own worst document, and size
from that rather than from this table.

**A large job stops at a timeout, not at memory.** The render-side ceilings for
a flowing document are generous, but the app gives up after 30 seconds unless
told otherwise:

| Timeout | Default | Where |
|---|---|---|
| `RENDER_FLOW_PDF_TIMEOUT_MS` | `180000` | render service — puppeteer's `page.pdf()` |
| `RENDER_FLOW_READY_TIMEOUT_MS` | `180000` | render service — the in-page paginator finishing |
| `RENDER_TIMEOUT_SECONDS` | `30` | **app side** — the HTTP call to the render service |

So a document that takes longer than 30 seconds to paginate and print is cut
off by the app long before the render service would give up. Raise
`RENDER_TIMEOUT_SECONDS` first.

### The failure says nothing about its cause

Whichever wall it hits — an OOM kill, a `page.pdf()` timeout, the app-side HTTP
timeout — the caller sees exactly one thing:

```
503 Document rendering is temporarily unavailable
```

which is also what it sees when the render tier is switched off, misconfigured,
or not deployed at all (the document handlers normalise every render-side
failure to that response deliberately, so nothing about the internal service
leaks). Nothing in it, and nothing in the app's log, distinguishes the cases.
Diagnose from the render side:

```bash
docker logs <render container> | tail -40                              # TimeoutError names the wall
docker inspect --format '{{.State.OOMKilled}}' <render container>      # true = memory, nothing else
```

### Practical guidance

- **Give the container a memory limit you chose** (`mem_limit`), so an
  over-large job kills the render container rather than whatever else shares
  the host — and so `docker inspect` can tell you that is what happened.
- **Set the limits to what your deployment actually supports** rather than
  leaving the 500 / 2000 ceilings in place. They are tenant-overridable (unlike
  `render_enabled`), so hold a low instance-wide ceiling and raise it for the
  one tenant that legitimately exports large batches.
- **If you raise the limits, raise all three timeouts too**, and raise
  `RENDER_TIMEOUT_SECONDS` at least as high as the render-side ones — the app
  gives up first otherwise, and the render container goes on burning a
  browser on a result nobody is waiting for.
- **Split large exports into several requests.** The render tier is stateless
  and independently scalable by design; one enormous request is the shape that
  hurts, and it is also the shape that holds a single browser hostage for the
  duration.

---

## Settings: what is per-tenant and what is not

`documents.render_enabled` is **global-only** (`SettingsRegistry::GLOBAL_ONLY_KEYS`).
It answers an infrastructure question — *is a Chromium container deployed on
this instance* — not a tenant preference, so a per-tenant value would be inert
by construction.

That is enforced, not merely intended: the key is excluded from the per-tenant
registry (`GET /api/v1/settings` never lists it), and `PATCH /api/v1/settings`
rejects it with

```
422  documents.render_enabled is a global instance setting and cannot be set per-tenant.
```

Set it on the global surface (`PATCH /api/v1/settings/global`) or in the admin
**Feature Flags** tab.

The three render **limits** are the opposite: ordinary tenant-overridable
settings, resolved per-tenant → global → registry default, exactly so an
operator can hold a low instance-wide ceiling while raising it for the one
tenant that needs it.

---

## Verifying a deployment end to end

```bash
# 1. The service is up and is the right build.
curl -s http://localhost:8130/health

# 2. It can actually render (the check that matters — a healthy container that
#    cannot render is the failure mode this tier has).
curl -fsS -X POST http://localhost:8130/render/flow \
  -H 'Content-Type: application/json' \
  -H "X-Render-Secret: ${RENDER_SHARED_SECRET}" \
  -d '{"direction":"rtl","page":{"preset":"a4","margin":{"topMm":20,"rightMm":20,"bottomMm":20,"leftMm":20}},"content":[{"type":"heading","level":1,"text":"مرحبا"},{"type":"math","tex":"E = mc^2"},{"type":"barcode","symbology":"code128","value":"WHITY-1"}]}' \
  -o /tmp/render-check.pdf
head -c 5 /tmp/render-check.pdf   # %PDF-
```

Arabic is in that payload on purpose: the Noto Naskh / Noto Sans Arabic fonts
are baked into this image, and a build that lost them still renders — as tofu.

Document titles print in **Readex Pro 600** and codes (barcode text, QR
references) in **Geist Mono**: the app's own OFL-licensed files from
`packages/tokens/fonts`, copied into the image at `/app/fonts`
(`RENDER_FONT_DIR`) and embedded in every flowing page as data URIs by
`src/flow/fonts.js`, so the PDF never fetches a font. Without the files
the stacks fall back to Noto Sans and DejaVu Sans Mono, and the render-tier CI
job fails ("Flowing render embeds Readex Pro and Geist Mono").

The release pipeline runs the same shape of check against the published image
(`smoke` job in `.github/workflows/release.yml`), and every PR that touches
`render-service/` runs it against a locally built one (`render-service` job in
`.github/workflows/automated-tests.yml`).

---

## Render modes

The service has two render endpoints:

| | `POST /render/flow` — **flowing document** | `POST /render/labels` — **label sheet** |
|---|---|---|
| Input | a **content tree**: headings, paragraphs, tables, figures, form blocks, no positions at all | one label (a short list of blocks) per record or CSV row, plus the sheet and grid |
| Page count | **not knowable** before rendering; the renderer decides (`X-Render-Page-Count`) | one page per full sheet of labels |
| Arrangement | one flow | `layout`: `plain` (the default, blocks under each other) or `band` (contract 9): the first heading white on a black band, a heading right after it at the band's other end, QR codes beside the other blocks, and what follows the last divider at the foot |
| Margins | configurable, real, and the running header/footer are drawn in them | the grid is centred on the sheet |
| Renderer | plain server-generated HTML plus a paginator that runs in the page | the same HTML building blocks, no paginator |

Both share the one Chromium instance (`src/renderer.js`), the shared secret and
the rate limiter. The old fixed-canvas `POST /render`, which printed the
removed document designer's canvas through that designer's own React bundle,
was removed in editor M4c and now answers `404`.

### Pictures of a PDF's pages

`POST /render/images?dpi=203&trim=1` takes a finished PDF (`application/pdf`)
and answers with pictures of its pages, for printing from the browser
([Printers](Printers.md)). It is an extra, not a render mode: it is not part of
the render contract, and an app from before it never calls it.

- `dpi` is 72 to 300. `trim=1` cuts the empty end off each page, for a paper roll.
- At most 50 pages, 8,000 dots on a side and 60 seconds. Otherwise `422` says why.
- The answer is one `application/vnd.whity.pages` file: `WPG1`, the dpi and the
  number of pages (two bytes each, big-endian), then for each page its length
  (four bytes) and a PNG. `X-Render-Page-Count` and `X-Render-Width-Mm` (the
  widest page) come with it.
- `/health` lists `images` under `features`. The app looks there first. A service
  without it goes on making PDFs, and printing from the browser says the print
  service needs an update.

### Why the flowing mode paginates itself

Chrome paginates flowing content perfectly well. What it will not do is say
where it put anything: it implements no CSS `target-counter()`, and no DOM API
reports which printed page an element landed on. So `"Table 34 …… 78"` cannot
be produced from a document Chrome has paginated, because the 78 does not exist
anywhere the document can read.

> **Do not re-check that claim with `CSS.supports()` — it lies here.**
> `CSS.supports('content', 'target-counter(attr(href), page)')` returns **true**
> on Chromium 151, and the declaration survives in the CSSOM. It is dropped at
> computed-value time: `getComputedStyle(a, '::after').content` is `"none"` and
> nothing is printed. Verify at the rendered-output level or you will "disprove"
> this paragraph and reopen a settled decision.

Chromium 151 does support more paged media than this section once implied, which
matters if you are choosing where to draw page furniture: `@page` margin boxes,
`counter(page)` AND `counter(pages)` (so "3 of 12" is native), `@page :first`,
`@page :left` / `:right`, and named pages all work. What does not: `string-set` /
`string()` for a running section name, `position: running()`, and `counter(page)`
in ordinary body content. None of that changes the flowing mode — it prints at
`margin: 0` with pre-fragmented boxes and draws its bands in-document — but the
absence of margin-box support is not the reason.

Those facts are now **re-measured at every container start**, because the
browser they were measured against is not pinned — see
[The browser is unpinned](#the-browser-is-unpinned-and-that-is-visible-on-purpose).
If you change the table above, change the probe's expectations with it.

Three ways out were measured on the same generated 130-page document (60
tables, 90 figures, three generated front-matter lists — `npm run flow:fixture`
produces it). Times are the median of three warm runs in the real image;
correctness is the count of front-matter entries whose printed page number
matches the page the item is actually printed on, read back out of the finished
PDF by `scripts/verify-flow-pdf.js`.

| Approach | Render time | Entries correct |
|---|---|---|
| **Own paginator in the page** (what ships) | **3.7 s** (repeat sessions 3.6–4.3 s) | **294 / 294** |
| Two-pass, page estimated in the DOM from `offsetTop / pageHeight` | 4.2 s (4.0–4.3 s) | **0 / 294** |
| Two-pass, page recovered from the first-pass PDF **by text extraction** | 11.8 s (11.6–11.8 s) | 294 / 294 |
| Two-pass, page recovered from the first-pass PDF **by named destinations** | see correction below — **at parity** | 150 / 150 |
| Two-pass, first pass laid out *without* the generated list | 37.5 s | **0 / 294** |
| Paged.js polyfill | see correction below — **collapses on RTL** | n/a |

Run-to-run spread on one host is a few hundred milliseconds; the gaps in that
table are larger than the noise, which is the only reason it decides anything.

The in-page estimate is the cheap and obvious option and it is **wrong on every
single line**. `offsetTop / pageHeight` describes a continuous column;
fragmentation is exactly what departs from one, and every push a `break-inside`
or an unbreakable row causes accumulates, so the error grows down the document.
It is the dangerous kind of wrong, because the output looks typeset.

Recovering the numbers from the first-pass PDF is correct. The 11.8 s above is
the cost of recovering them **by extracting text**, and that is not the only way.

> **Correction (2026-08-31).** Chromium emits a PDF **named destination for every
> `id` targeted by an internal `<a href="#id">`** — precisely the links a contents
> list already contains. `pdfjs.getDestinations()` + `getPageIndex()` resolves all
> 150 anchors of a 110-page document in **14–27 ms**, with **no marker printed in
> the document and no text extraction**. Measured head-to-head on this repo's own
> `flow:fixture` through its own `document.js` + `html.js`, two-pass then runs at
> **0.78× (LTR) to 0.91× (RTL)** of the shipped paginator — at parity or slightly
> **cheaper**, not three times the cost. It is direction-neutral and verified
> 150/150 on a fully Arabic document.
>
> **So do not defend the shipped design on render time.** The argument that
> actually holds is below.

> **Correction (2026-08-31).** The size-truncation finding does **not**
> reproduce. Paged.js 0.4.3 under Chromium 151 paginates LTR correctly and
> linearly to at least **136 pages** (240 sections, ~35 ms/page), staying within
> one page of Chromium throughout, and its `target-counter()` rewriting prints
> real, increasing page numbers.
>
> **It collapses on RTL.** A `dir="rtl"` document of 120 sections — 69 pages of
> content — comes back as **one page**, with every cross-reference printing `1`.
> No error, no warning. The earlier investigation's fixture defaults to RTL, so
> what was diagnosed as size-dependent truncation was almost certainly this.
>
> That is a **stronger** reason to reject Paged.js, not a weaker one. Arabic and
> RTL are hard requirements here, and this is the failure mode this service is
> most careful about elsewhere: output that looks completely typeset and is
> wholly wrong.

It is not a dependency of this service and never became one.

### The argument that actually decides it

Not render time. **The paginator is plain browser JavaScript with no Puppeteer
dependency** — `html.js` inlines it into the page with a `<script>` tag. So the
same algorithm can run in an editor's browser and produce *identical* page
breaks, because it is ours and it is deterministic.

Under any two-pass scheme the breaks come from Chromium's **print**
fragmentation, which screen layout cannot reproduce; an editor would have to ask
the server where the pages fall, for every edit. Owning the algorithm is what
makes a WYSIWYG flowing editor possible at all. If that requirement is ever
dropped, two-pass via named destinations is a real, measured, RTL-safe
alternative at parity cost.

### The trap in generated front matter

A contents list changes the page numbers it prints, because the list itself
occupies pages. Get this wrong and every number is off by the length of the
list — which is what happens if the first pass is laid out without the list and
the numbers are injected afterwards (measured: 294/294 entries wrong, each
exactly 10 pages early, the length of the front matter).

The paginator handles it by fragmenting the body once — the body's own
pagination cannot depend on the front matter — then iterating the front matter
to a fixed point, and only then shifting the recorded anchor pages by the
front matter's final length. Because a contents entry is a fixed-height,
non-wrapping row, the list's length in pages does not depend on the numbers it
prints, so the loop converges on the second pass; a guard rebuilds at the final
length if it ever did not.

### Exercising it

`documents.render_enabled` defaults to `false`, so a fresh install renders
nothing and a change here has no natural way to be tested. Everything below
needs no database, tenant, template or setting:

```bash
cd render-service && npm ci

# A synthetic ~130-page document: 60 tables, 90 figures, three front-matter
# lists, Arabic with Latin identifiers throughout. Generated from a seed, so
# two runs are comparable. No real content of any kind.
npm run flow:fixture -- --direction rtl --out /tmp/flow.json

curl -sS -X POST http://127.0.0.1:8130/render/flow \
  -H 'Content-Type: application/json' -H "X-Render-Secret: ${RENDER_SHARED_SECRET}" \
  --data @/tmp/flow.json -D /tmp/h -o /tmp/flow.pdf
grep -i x-render-page-count /tmp/h        # the renderer's own count

# The check that matters: open the PDF, find the page each table and figure is
# actually printed on, read the number printed beside the matching entry, and
# compare. Also checks the running footer on physical page N says N.
npm run flow:verify -- --pdf /tmp/flow.pdf --direction rtl

# Bidi as geometry, in a real browser: the page number must land at the LEFT
# edge of a right-to-left entry and the label at the right, and a Latin
# identifier inside an Arabic label must keep its own order.
npm run flow:geometry
```

All four run in CI, in the `Render microservice` job, against the real image.

### Arabic and RTL

A contents entry is a **flex row**, not a line of mixed text, and every run
whose script disagrees with the document's direction is wrapped in `<bdi>`
(`src/flow/bidi.js`, used both in Node and in the page). Both are load-bearing.

Written as running text, a right-to-left entry ending in a Latin page number
has only bidi-neutral characters — spaces, dots, an em dash — between that
number and the previous Latin run in the label. The Unicode algorithm resolves a
neutral run between two left-to-right runs as itself left-to-right, so
identifier, leader and page number merge into one run and print backwards.
Measured in Chromium on the string `وصف العنصر — TBL-034 … 78`: as running
text the page number lands at x 677, to the **right** of the identifier at
x 566–627, i.e. the line reads "78 … TBL-034". Isolating the number fixes the
order; as a flex row the number is pinned at the content box's left edge
regardless. `scripts/check-flow-rtl-geometry.js` asserts this in both
directions, including the worst case of a caption that *ends* in a Latin run.

### Why `displayHeaderFooter` is not used

Puppeteer's own running header/footer is left switched off in both modes, and
the flowing mode draws its bands in the document instead. Chromium renders
those templates in a separate document with its own default stylesheet and no
access to the page's CSS; it can pass them only `pageNumber`, `totalPages`,
`title`, `url` and `date`, so a running head cannot name the **section** a page
belongs to, which is the main reason to have one; and it reserves the bands out
of the PDF margin, which fights a mode that prints at `margin: 0` with the page
box drawn in CSS. Drawing them in the document costs nothing, and gives them the
document's own font, direction and bidi isolation. The requirement — real
margins, and a running header and footer on every page — is met; the mechanism
the issue guessed at is not the one that meets it.

### Theme, running-head parts, and form blocks

A flowing document can carry a **`theme`**: the print colour `accent`, a hex
colour written as a CSS custom property, and `accentUse`, either `title` (the
default) or `title-and-headings`, which colours headings at levels 2-4 too
(E.45). The letterhead title always takes the accent. Without a theme the
document prints exactly as before. Hex only, because the value is written into
a stylesheet. Since editor M4d (document themes, E.44) the greys and rules
(`ink`, `muted`, `line`, `tint`) are no longer accepted: they follow the
register, not the caller. Core sends the theme resolved for the document (or
frozen when its template was published). A label sheet takes `accent` only.

**Named looks** (contract 3, WHIT-1827). `theme.look` picks a complete look:
`framed` (rounded frames, ringed numbers, a highlighted second line) or
`poster` (very large type, thick rules, a marker's stroke under the title).
`theme.lookFor` says what it sets: `paper`, `letter` or `report` (the default).
`theme.highlight` is its one colour (hex; light grey if not given). Both looks
read without colour and never fill an area with ink. Long titles and names take
a smaller size. A document without a look prints as before.

`theme.headingFonts` is the caller's own heading font, as `[{script: latin|arabic,
narrow?, src}]`: one woff2 `data:` file for each script and width, up to 1 MB each.
It prints at weight 900 in titles, labels and big numbers, never in running text
(SK.6, `docs/design/50-skins.md`). The service ships no such font: without one,
Whity's own face stays at 600.

With a look, a block can say what it is with `lookRole`: `subtitle` (the line under
the title), `address` (a letter's second `letterhead`: whom it is to, and its
number), `marks-table` (the table a marker fills in) or `question-part` (a
table, figure or formula of the question above it). Two more keys work without a
look too: `page.firstTopMm` (5-100) starts the first page higher when it has no
running head, and a question's `marksLabel` prints a word beside its marks.

A **running head or foot slot** (`start`, `center`, `end`) is still a string with
`{{page}}`-style tokens, or now an object of parts:

```json
{ "text": "University of Example", "subtext": "EE201 · Final examination",
  "image": { "src": "data:image/png;base64,…", "alt": "", "heightMm": 12 },
  "badge": { "label": "Form", "value": "A" } }
```

The image must be an embedded `data:image/png|jpeg|webp|svg+xml` URI (never
fetched), at most 512 KiB and 2–30 mm tall, and no taller than its margin
minus 6 mm: a 12 mm logo in the head needs a `topMm` of at least 18 (more with
a second line of text). A slot name other than start, center or end is
ignored, as before.

**Form blocks** for printed forms and exam papers. Each is one unit to the
paginator and is never split across a page, so each is capped at what fits one
A4 page (answer lines 25, list items 30, choices 12); a unit that still cannot
fit fails the render rather than overflowing:

| Block | Shape | Prints |
|---|---|---|
| `facts` | `items: [{label, value}]` (1–6) | one bordered row of key facts |
| `fields` | `title?`, `fields: [{label, kind: line\|boxes, boxes?, span: full\|half}]` | a panel of hand-written fields: a writing line, or 1–40 character boxes laid out left to right |
| `list` | `title?`, `tone: plain\|outline\|tint`, `ordered?`, `items: [string]` (1–30), `levels?: [0–2]`, `numbers?: [1…]`, `itemRuns?` | a list in a panel |
| `question` | `number?`, `text`, `marks?`, `marksLabel?`, `note?`, `choices?: {columns: 1–4, items: [{label?, text, image?: {src, heightMm, alt?}}] (1–12)}`, `answer?: {kind: lines, lines: 1–25} \| {kind: box, unit?, widthMm?}` | a numbered question with its marks, its choices in columns (a choice with no label prints an empty bubble; an `image` is an embedded picture, 5–100 mm high, under the choice's words, contract 2), and its answer space |
| `divider` | `text?` | a rule, with words in the middle if given |
| `signByHand` | `signature`, `date` (the words under the lines), `signers: [{role, name?}]` (1–2) | a place for one or two people to sign on paper, 15 mm clear above each line. On a one-page cover (`coverPages: 1`) the blocks above give way to it: smaller type, then the oldest `approvals` rows go |
| `certificate` | `logo?`, `qr?: {value, caption?, reference?}` (contract 8), `lines` (up to 4), `title`, `rows: [{label, value, plain?}]` (up to 8), `subject: {title, text}`, `outcome: [{label, value}]` (up to 4), `statement?: {title, paragraphs}`, `conditions: {title, text}`, `signatures?: {title, name, signature, signers: [{role, name?}]}` (1–6) | a committee's formal certificate, a whole page in one block (contract 7, WHIT-2254), in Liberation Sans. Set smaller, all of it, until it fits its page |

**Two columns, and a code in the letterhead** (contract 10, WHIT-2331).
`{type: 'columns', columns: [blocks, blocks]}` prints two columns side by side, the
first at the reading side. A column holds headings, paragraphs, tables, figures,
lists, facts, fields, codes, formulas, dividers and charts; no page break, letterhead
or columns. A column under 50 mm (60 mm in large print, or 18 mm for each column of
a table in it) prints under the other instead, and long columns go on together on
the next page. A `letterhead` takes `qr: {value, caption?}`: a 20 mm code after its
end side. Core sends a service from before contract 10 the same document with the
columns one under the other and the code under the letterhead. A document that was
printed that way stays that way when it is corrected, numbered or finished later;
only what is printed for the first time uses the new layout.

**Formatting and numbers as written** (contract 6, WHIT-2198). A list's `levels`
set its items in, and `numbers` say which number each item of an ordered list
prints: 1 2 3 at level 0, a b c at level 1, i ii iii at level 2, wherever the list
is cut. `itemRuns` on a list, and `cellRuns` and `columnRuns` on a table, hold the
inline runs of a paragraph for each text, or `null` where it is plain. A paragraph
with `code: true` keeps its lines and spaces and reads left to right.
`signedNumbers: true` on the payload keeps a leading sign, an area code in
brackets, an apostrophe, an accented letter and a unit sign with their number or
name in an Arabic line; without it, a document prints as it did before.

**Blocks that print together** (contract 2, WHIT-1826). `keepWithNext` ties a
block to the one after it. `keepChain: true` ties a whole run: the block, every
following block that also has it, and the first one that hasn't, go on one page.
The first of them moves to the next page when the run doesn't fit. A run taller
than a page can't be kept, and its blocks then follow their own hints. A text
and the question about it, or a question made of words, a table and its choices,
are such runs.

**Paper form blocks** (WHIT-1708), for a printout that follows an
organisation's own form: `officeBox`, `paperRow` (a row of 1 to 12 cells),
`paperTable` and `formNote` (`text`, `centred?`). Contract 5 (WHIT-2158) adds two
cells for a form drawn exactly as its original: `rich`, with a `look` (`head`,
`label`, `text`, `answer`) and `paragraphs` of `{runs, bullet?}`, a run being words
(`text`, `bold?`, `small?`, `answer?`) or a tick box (`chosen`); and `stack`, whose
`rows` of cells stand beside the other cells of the row. They come with `theme.face` (`sans`, `serif`),
`theme.answerStyle`, `theme.answerColor`, `theme.fillColor`, and bands with
`layout: "official"`: names, logo and department in the header; marks, control
lines, QR code, stamp and page number in the footer. `coverMargin` gives a cover
page its own top and bottom margins, and `coverHeader` and `coverFooter` official
bands of its own, numbered within the cover. `theme.grid` draws tables, facts, the
decision block and the place to sign as bordered cells. A long row breaks between its lines, a
question's row stays with the start of its answer, and a table's heading prints
again on the next page. The serif face is Liberation Serif from the image's
`/app/fonts`. A service older than the app answers 422 for these, so update
Whity Render before the theme uses them.

`render-service/scripts/generate-flow-form-fixture.js` builds a document using
all of them but `signByHand` (that one is in `generate-flow-cover-fixture.js`); CI renders it in both directions.

### Charts on paper: `barChart`

A chart prints the way the decision register says a chart prints on paper:
**grey, the one bar that matters in ink, values on the bars, no legend**
(section 6, because 6.3 keeps the tenant colour on the title only). The block
takes no colour at all, so a caller cannot get this wrong.

```json
{ "type": "barChart", "title": "Orders by week", "valueLabel": "Orders",
  "bars": [ { "label": "Week 50", "value": 30 },
            { "label": "Week 51", "value": 42, "display": "42" } ],
  "highlight": 1 }
```

| Field | Rule |
|---|---|
| `bars` | 1-40 `{label, value, display?}`. `value` is a finite number and only sizes the bar; `display` is the text printed on it (a currency, a percentage), else the number. A negative value draws no bar and still prints its value. |
| `highlight` | Optional: the index of the one bar printed in ink. |
| `title`, `valueLabel`, `note` | Optional strings of at most 200 characters. |

Bars run along the line, so a label of any length sits beside its bar and an
Arabic chart mirrors with the page. The chart is one unit the paginator keeps
together; one chart is one series, and its title names it. Styles:
`src/flow/assets/chart.css`; code: `src/flow/chart.js`; tests:
`test/flow-bar-chart.test.js`.

### Screen snapshots

Core's `POST /api/v1/screens/{featureId}/print` prints a plugin's blocks screen
as a dated PDF snapshot through this mode (#2864): a title, "Made by ... on
... at ...", the screen's selections as key facts, then what the screen
showed as headings, paragraphs, `facts`, `table`, `list` and `barChart`. See
[Plugin UI Blocks](Plugin-UI-Blocks.md#print-or-save-as-pdf).

### Flowing-mode configuration

| Variable | Default | Notes |
|---|---|---|
| `RENDER_FLOW_READY_TIMEOUT_MS` | `180000` | How long pagination may take. It scales with the document, not the request. |
| `RENDER_FLOW_PDF_TIMEOUT_MS` | `180000` | How long `page.pdf()` may take for a flowing document. |
| `RENDER_FLOW_NAV_TIMEOUT_MS` | `30000` | Loading the generated page. |
| `RENDER_FLOW_MAX_BLOCKS` | `20000` | Hard ceiling on content blocks. |
| `RENDER_FLOW_MAX_TABLE_ROWS` | `5000` | Hard ceiling on rows in one table. |
| `RENDER_FLOW_MAX_BYTES` | 20 MiB | Hard ceiling on the whole payload. Deliberately below express's 25 MiB `json` limit, so an oversized payload is refused by this service with its own error rather than by the body parser. (This row said 40 MiB until 2026-08-31; the code has always said 20 — see `src/flow/document.js`.) |

A refusal whose every problem is the document's own (a never-split block taller than a page, content past the page box) is a **422** with `error` (a sentence naming the unit and page) and `problems` (`page`, `reason`, `unit`, `anchor`); the caller can fix it. Any other layout problem stays a 500.

A render whose pagination overran a page box is **refused**, not returned: an
overrun means a unit was placed where it does not fit, so at least one recorded
page number describes a layout that did not happen, and every cross-reference
after it is suspect.

---

## The browser is unpinned, and that is visible on purpose

`render-service/Dockerfile` installs `chromium` with **no version constraint**,
so every rebuild takes whatever Debian bookworm ships that day. At the time of
writing that is **151.0.7922.173** (`151.0.7922.173-1~deb12u1`).

That matters more here than in most services. The flowing mode's paginator is
~840 lines that measure and fragment content against the browser's own layout,
guarded by a refuse-on-disagreement check rather than by a specification, and
every number its design rests on was measured against one build. A Chromium
upgrade arriving silently through a rebuild can change fragmentation — and the
failure is not a crash. It is a hundred-page document that paginates
differently, or the disagreement guard starting to refuse renders that used to
succeed, with nothing in this repository's history to explain either.

### Why it is not pinned

`chromium=151.0.7922.173-1~deb12u1` would make the build reproducible and would
**break** the day Debian rotates that version out for a security update, which
it does routinely. Trading silent behaviour drift for periodic hard build
failures on a security rebuild is a real trade, and a maintainer may yet decide
to make it. #1134 did not. It made the drift **visible and loud** instead. If
you do pin, pin in the Dockerfile *and* update the measured-facts table above,
because that table is what the probe's expectations are calibrated against.

### 1. The browser is recorded into the image at build time

`render-service/scripts/write-browser-info.js` runs in the Dockerfile's
`runtime` stage — after the `apt-get`, the only place the browser exists — and
freezes what was installed into `dist/browser-info.json`. The server reads it
once at boot, says so in the log, and reports it on `/health`:

```bash
docker logs whity_render | head -1
# [whity_render] browser: 151.0.7922.173 (apt 151.0.7922.173-1~deb12u1) at /usr/bin/chromium, recorded 2026-08-31T16:15:03.511Z

curl -s http://localhost:8130/health | jq .browser
```

```json
{
  "version": "151.0.7922.173",
  "package_version": "151.0.7922.173-1~deb12u1",
  "banner": "Chromium 151.0.7922.173 built on Debian GNU/Linux 12 (bookworm)",
  "executable": "/usr/bin/chromium",
  "recorded_at": "2026-08-31T16:15:03.511Z",
  "source": "build",
  "running_version": "151.0.7922.173",
  "running_banner": "Chrome/151.0.7922.173",
  "running_matches_build": true
}
```

Same shape, and the same rules, as `BuildIdentity` / `GET /api/build` on the PHP
side (#1049): captured at build time because it cannot be recovered afterwards;
a `source` field saying **where** the answer came from; `unknown` with nulls as
a first-class answer, because a plausible-looking wrong version is worse than no
version. A checkout that never ran `npm run build:browser-info` reports
`source: "unknown"` — an image build always writes the file and **fails** if it
cannot.

`running_version` is a *second* reading of the same fact: what the browser
answered when the boot probe launched it. `running_matches_build: false` means
the binary under the recorded path is not the one this image installed;
`null` means one of the two sides could not answer, which is a different
finding and is reported as one.

**This is the drift signal.** Two images, two `/health` responses, one diff.

### 2. A boot-time capability probe

`render-service/src/capability-probe.js` asserts, once at container start, the
behaviours the paginator actually relies on. Twelve probes, measured at a level
where the answer is real — computed style, and the bytes of a rendered PDF —
never `CSS.supports()`.

| Probe | Level | Expected | Fatal? |
|---|---|---|:--:|
| `range-client-rects-per-line` — `Range.getClientRects()` returns one rect per line box | DOM layout | present | **yes** |
| `range-prefix-bottom-monotonic` — a prefix `Range`'s bottom grows monotonically and reaches the last line | DOM layout | present | **yes** |
| `range-extract-contents-moves-text` — `extractContents()` moves the prefix out | DOM | present | **yes** |
| `print-one-page-per-forced-break` — `break-after: page` yields one PDF page per page box | rendered PDF | present | **yes** |
| `print-honours-css-page-size` — `preferCSSPageSize` prints at the `@page` size in exact mm | rendered PDF | present | **yes** |
| `css-mm-at-96dpi` — a CSS millimetre lays out at the 96dpi ratio | DOM layout | present | no |
| `css-target-counter` | computed style | **absent** | no |
| `css-string-set` | computed style | **absent** | no |
| `css-string-function` | computed style | **absent** | no |
| `css-position-running` | computed style | **absent** | no |
| `css-page-first-pseudo` — `@page :first` gives page 1 its own size | rendered PDF | present | no |
| `css-named-pages` — a named `@page` gives a marked element its own size | rendered PDF | present | no |

**The rule: a probe is fatal only when the paginator's arithmetic is wrong
without it.** Three consequences are worth stating, because in each case the
obvious choice is the wrong one:

- **The missing features are not required to stay missing.** Their absence is
  the entire reason this service paginates for itself. A Chromium that
  implements `target-counter()` is an *opportunity* — a much simpler design
  becomes available — and it must never take the render tier down. It is logged
  loudly as `notable` and named against #1134.
- **The paged-media features that work are not required either.** `@page :first`
  and named pages work today; **neither render mode uses them**. Failing a boot
  over a feature nothing depends on would make this diagnostic into a new
  outage source, which is the one thing it must not be.
- **"Could not determine" is never a failure, and never a success.** An
  unreadable PDF or a browser that would not launch reports `unknown`; a
  required probe that came back `unknown` makes the verdict `inconclusive`, not
  `ok`. Ignorance is not evidence that anything changed, and it is not evidence
  that nothing did.

### What the verdict does

```bash
curl -s http://localhost:8130/health | jq '.capabilities | {status, ms, required_failures, notable, unknown}'
```

| `capabilities.status` | Meaning | Effect on traffic |
|---|---|---|
| `ok` | every probe answered and matched | none |
| `notable` | an informational behaviour changed, in either direction | none — logged loudly |
| `inconclusive` | a required probe could not be measured | none |
| `degraded` | a **required** probe disagreed | `POST /render/flow` → `503` naming the probe |
| `error` | the probe could not run at all | none |
| `pending` / `not_run` | still running / never started | none |

Only `degraded` refuses anything, and it refuses only the **flowing** mode —
the one whose correctness rests on how this browser fragments content, and
whose own paginator already refuses rather than emit page numbers it cannot
vouch for. `POST /render/labels` is **not** gated: a label sheet has no
paginator, so a browser that fragments content differently cannot number it
wrongly.

Set `RENDER_FLOW_REQUIRE_CAPABILITIES=false` to lift the gate while keeping the
report. That escape hatch exists because a gate with no way round it is itself
a new way to be down.

**If the probe itself cannot run, the service starts anyway** and gates
nothing. A detector that can stop the service converts a diagnostic into an
outage, and a crash loop is strictly harder to diagnose than a running
container whose `/health` says the probe could not run. A browser that
genuinely cannot launch already fails every render with a logged stack and a
`500`; killing the container adds no information and removes the endpoint you
would use to find out.

### Cost, and what it does not cost

The probe never blocks `listen()` — the server accepts requests immediately and
`/health` reports `pending` until the probe lands. Only `POST /render/flow`
waits for it, and that wait is bounded (`RENDER_FLOW_CAPABILITY_WAIT_MS`).

Its own work is three page loads and two `page.pdf()` calls on trivial
documents. Measured in the real image on a Docker Desktop host:

```json
"ms": 5550, "phases": { "launch_ms": 3791, "layout_ms": 504, "geometry_ms": 949, "paged_media_ms": 275 }
```

**The browser launch dominates and is entirely environmental.** The same image
on a cold VM — Chromium waiting out dbus timeouts that do not exist on a Linux
host — took **59 s**, essentially all of it the launch. That is why
`capabilities.phases` reports the launch separately: before concluding anything
about this code, look at which part took the time. The probe's own measuring is
~1.7 s and does not vary.

It launches a browser **of its own** and closes it, rather than warming the
shared instance in `src/renderer.js`. Two reasons, both load-bearing: a detector
must not be able to wedge the browser every subsequent render depends on; and
the idle-memory row in [Measured](#measured) (~32 MB, "Chromium not launched
yet") is what operators size hosts from, so a deployed-but-unused render
container must not quietly start carrying ~250 MB.

### What is deliberately not probed

`@page` margin boxes, `counter(page)` and `counter(pages)`. All three manifest
only as **text** in printed output, and reading that text back honestly needs a
font-aware PDF parser — `pdfjs-dist` is a devDependency and the runtime image
installs `--omit=dev`, so a probe built on it would only work outside the image
it is supposed to check. The available shortcut is asking the CSSOM whether the
at-rule parsed, which is exactly the class of answer `CSS.supports()` gives, and
exactly the class of answer this probe refuses to take. Nothing in either render
mode uses them, so they stay measured by hand and recorded in the table above.

---

## References

- [ADR 0012 — Document render as a dedicated microservice](../adr/0012-document-render-microservice.md)
- `render-service/Dockerfile`, `render-service/Dockerfile.dockerignore`
- `render-service/src/flow/` (the flowing mode: payload, HTML, bidi, paginator)
- `render-service/scripts/generate-flow-fixture.js`, `verify-flow-pdf.js`, `check-flow-rtl-geometry.js`
- `render-service/scripts/write-build-info.js` (how the image identifies itself)
- `render-service/scripts/write-browser-info.js`, `render-service/src/browser-info.js` (which browser it was built around)
- `render-service/src/capability-probe.js` (the boot-time probe, and which probes are fatal)
- `src/Api/DocumentPublishingApiHandler.php`, `src/Core/Document/SourceDocumentIssuer.php`, `src/Core/Document/Render/RenderServiceClient.php`
- `src/Core/Settings/SettingsRegistry.php` (`documents.render_*`)
