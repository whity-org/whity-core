'use strict';

/**
 * `whity_render` HTTP server (ADR 0012).
 *
 * A minimal INTERNAL API — never exposed publicly, called only by whity-core
 * over the compose network. It prints the document editor's documents and
 * label sheets:
 *
 *   GET  /health  — liveness probe (no auth; no secrets in the response). Also
 *                   reports this image's IDENTITY (core_version + commit, from
 *                   dist/build-info.json) so a render container that has
 *                   drifted from the core it serves is visible from outside
 *                   the box — see scripts/write-build-info.js — plus the
 *                   BROWSER it was built around and the boot-time capability
 *                   probe's verdict (#1134), which is the other half of the
 *                   same question: the Dockerfile installs Chromium unpinned,
 *                   so the browser can move without this repository moving.
 *   POST /render/flow   — a flowing document (a content tree) -> raw PDF
 *                         bytes, paginated in the browser (src/flow/).
 *   POST /render/labels — a label sheet (records or CSV rows) -> raw PDF bytes.
 *   POST /render/images — a finished PDF -> pictures of its pages (WHIT-2155),
 *                         for printers that can't read a PDF.
 *   GET  /auth-check    — 204 when the `X-Render-Secret` header is accepted,
 *                         401 when not (WHIT-1001). Renders nothing, so core
 *                         can check its secret without spending a render
 *                         from the rate limit; it has a looser limiter of its
 *                         own.
 *
 * Both POST routes require the `X-Render-Secret` header to be a secret this
 * service accepts (>= 32 chars, src/callers.js), and share one rate limiter.
 *
 * One service may print for several apps, of several releases (WHIT-1720).
 * `/health` and the `X-Render-Contract` header say which render contracts this
 * image serves, and each app decides from that whether it may print here. The
 * number, and when to raise it: src/Core/Document/Render/RenderContract.php.
 *
 * The old fixed-canvas designer route (`POST /render`, with its bundled React
 * harness) was removed together with that designer in editor M4c.
 */

const fs = require('node:fs');
const path = require('node:path');
const express = require('express');
const { rateLimit, ipKeyGenerator } = require('express-rate-limit');

const { shutdown } = require('./renderer');
const { readCallers } = require('./callers');
const { RenderSlots } = require('./slots');
const { renderFlowToPdf, renderHtmlToPdf } = require('./flow/render');
const { validateLabelsPayload, buildLabelsHtml } = require('./flow/labels');
const { renderPdfToImages, readOptions, ImagesRefused, CONTENT_TYPE: IMAGES_TYPE } = require('./images');
const { validateFlowPayload } = require('./flow/document');
const { readRecordedBrowser, versionFromUserAgent, versionsAgree } = require('./browser-info');
const {
  runCapabilityProbe,
  STATUS_DEGRADED,
  STATUS_ERROR,
  STATUS_PENDING,
  STATUS_NOT_RUN,
} = require('./capability-probe');

const PORT = Number(process.env.PORT || 8130);

/**
 * Whether a REQUIRED capability-probe failure refuses flow renders (#1134).
 *
 * Default on: the flowing mode's correctness rests on exactly the behaviours
 * the required probes assert, and its own paginator already refuses rather
 * than emit a document whose page numbers it cannot vouch for
 * (src/flow/render.js). A 503 naming the probe that disagreed is a better
 * outcome than a plausible-looking, wrongly-paginated hundred-page PDF.
 *
 * Overridable, because a gate with no escape hatch is itself a new way to be
 * down: if this ever mis-fires, an operator needs to be able to keep rendering
 * while the probe is fixed, rather than waiting for a release.
 */
const FLOW_REQUIRES_CAPABILITIES = process.env.RENDER_FLOW_REQUIRE_CAPABILITIES !== 'false';

// Who may print, and how much at once. Several apps may share this service
// (WHIT-1720), each with its own secret; src/callers.js names them and
// src/slots.js keeps a slot free for each. #2674: the bound itself is there so
// a burst cannot OOM the single shared browser process.
const callers = readCallers(process.env);
const MAX_CONCURRENT_RENDERS = Math.max(1, Number(process.env.RENDER_MAX_CONCURRENT) || 4);
const slots = new RenderSlots(MAX_CONCURRENT_RENDERS, callers.names);

// Rate limiting for the POST /render/* routes: each call drives a full headless-Chromium
// page load, so even a trusted-but-misbehaving caller (a retry storm, a bug
// in the core PHP client) can exhaust CPU/memory. A single-process in-memory
// store (express-rate-limit's default) is adequate for this service's actual
// deployment shape (a single instance behind the shared-secret gate, never
// exposed publicly, never horizontally scaled today). The limit/window are
// env-overridable so an operator can tune them without a code change; swap in a
// shared store (e.g. Redis) if this service is ever run as multiple replicas.
//
// Counted per app AND address (WHIT-1720): two apps behind one address each
// have their own budget. Requests with no accepted secret have a budget of
// their own, so guessing never spends an app's.
const limiterOptions = {
  windowMs: Number(process.env.RENDER_RATE_LIMIT_WINDOW_MS || 60_000),
  limit: Number(process.env.RENDER_RATE_LIMIT_MAX || 30),
  standardHeaders: true,
  legacyHeaders: false,
  message: { error: 'Too many render requests; try again shortly' },
};
const renderRateLimiter = rateLimit({
  ...limiterOptions,
  keyGenerator: (req) => `${req.renderCaller}|${ipKeyGenerator(req.ip || '')}`,
});
const refusedRateLimiter = rateLimit(limiterOptions);

// /auth-check's own limiter: generous, because core asks it at most once a
// minute per worker, but bounded, so it is not a free secret-guessing oracle.
const authCheckRateLimiter = rateLimit({
  windowMs: 60_000,
  limit: Number(process.env.RENDER_AUTH_CHECK_RATE_LIMIT_MAX || 120),
  standardHeaders: true,
  legacyHeaders: false,
  message: { error: 'Too many auth checks; try again shortly' },
});

/* eslint-disable no-console */
for (const problem of callers.problems) {
  console.warn(`[whity_render] ${problem}.`);
}
if (callers.names.length === 0) {
  // Not fatal — /health must still work so `docker compose` healthchecks and
  // manual troubleshooting are possible — but every render route refuses
  // every request until this is fixed (see authenticate below).
  console.warn(
    '[whity_render] RENDER_SHARED_SECRET is unset or shorter than 32 chars; ' +
      'every POST /render/* will be refused until it is configured.'
  );
} else if (callers.names.length > MAX_CONCURRENT_RENDERS) {
  console.warn(
    `[whity_render] ${callers.names.length} apps share ${MAX_CONCURRENT_RENDERS} render slots; ` +
      'set RENDER_MAX_CONCURRENT to at least the number of apps so each can always print.'
  );
}
/* eslint-enable no-console */

const app = express();
app.disable('x-powered-by');

/**
 * This build's identity, frozen at build time by scripts/write-build-info.js.
 *
 * Read once at boot, not per request: it cannot change while the process
 * lives, and /health is the endpoint an orchestrator hammers.
 *
 * Absent only when the service is run straight from a checkout without
 * `npm run build:info` (an image build always produces it, and the build fails
 * if it cannot). Reported as nulls in that case rather than omitted, so a
 * consumer reads "this build does not know" from the same field shape instead
 * of having to distinguish a missing key from an old service.
 */
const BUILD_INFO = (() => {
  try {
    const raw = fs.readFileSync(path.join(__dirname, '..', 'dist', 'build-info.json'), 'utf8');
    const parsed = JSON.parse(raw);
    return {
      core_version: parsed.core_version || null,
      commit: parsed.commit || null,
      render_contract: parsed.render_contract || null,
      render_contract_oldest: parsed.render_contract_oldest || null,
    };
  } catch {
    return { core_version: null, commit: null, render_contract: null, render_contract_oldest: null };
  }
})();

// Every answer names the core release this image was built for (WHIT-1001)
// and the render contracts it serves (WHIT-1720), so core can refuse a PDF from
// a renderer that was swapped for another one between its readiness checks
// rather than store the other's layout. Not a secret: GET /health already says
// the same.
if (BUILD_INFO.core_version) {
  app.use((_req, res, next) => {
    res.set('X-Render-Core-Version', BUILD_INFO.core_version);
    if (BUILD_INFO.render_contract) {
      res.set('X-Render-Contract', `${BUILD_INFO.render_contract_oldest}-${BUILD_INFO.render_contract}`);
    }
    next();
  });
}

/**
 * The BROWSER this image was built around, frozen at build time by
 * scripts/write-browser-info.js and read once here for the same reason
 * BUILD_INFO is (#1134).
 *
 * `source: "unknown"` with null fields when the service is run from a checkout
 * that never ran `npm run build:browser-info`. An image build always produces
 * it and fails if it cannot.
 */
const RECORDED_BROWSER = readRecordedBrowser();

/**
 * The boot-time capability probe's verdict (src/capability-probe.js).
 *
 * `not_run` until `start()` kicks it off — which is deliberate: the tests
 * import `app` directly and must not launch a real Chromium, and a probe that
 * never ran gates nothing.
 */
let capabilityReport = {
  status: STATUS_NOT_RUN,
  required_failures: [],
  notable: [],
  unknown: [],
  running_banner: null,
  checked_at: null,
  ms: null,
  phases: null,
  error: null,
  results: [],
};

/** Resolves when the probe has landed; null while it has never been started. */
let capabilityPromise = null;

/**
 * How long `POST /render/flow` will wait for a probe that has not landed yet,
 * before rendering ungated.
 *
 * Defaults to the probe's own ceiling, so in every normal deployment the gate
 * is in force by the time a request could be affected by it. It exists for the
 * abnormal one: a probe wedged somewhere without a timeout of its own must not
 * take the flow endpoint with it.
 */
const CAPABILITY_WAIT_MS = Number(
  process.env.RENDER_FLOW_CAPABILITY_WAIT_MS || process.env.RENDER_PROBE_TIMEOUT_MS || 60000
);

/** Resolve when the probe lands, or when the wait runs out — whichever first. */
function waitForCapabilityReport() {
  if (!capabilityPromise) {
    return Promise.resolve();
  }

  return Promise.race([
    capabilityPromise.catch(() => {}),
    new Promise((resolve) => {
      // `unref()` so a pending wait can never hold the process open at
      // shutdown; the server closes on SIGTERM regardless of this timer.
      const timer = setTimeout(resolve, CAPABILITY_WAIT_MS);
      if (typeof timer.unref === 'function') {
        timer.unref();
      }
    }),
  ]);
}

/** The browser identity, both readings, for GET /health. */
function browserReport() {
  const runningVersion = versionFromUserAgent(capabilityReport.running_banner);

  return {
    ...RECORDED_BROWSER,
    // What the browser answered when the probe launched it, versus what the
    // build recorded. Two fields that disagree mean the binary under the
    // recorded path is not the one this image installed — a fact a single
    // field cannot state. Same shape as BuildIdentity's frozen-vs-on-disk
    // commit pair on the PHP side.
    running_version: runningVersion,
    running_banner: capabilityReport.running_banner,
    running_matches_build: versionsAgree(RECORDED_BROWSER.version, runningVersion),
  };
}

/**
 * `status` stays `"ok"` whatever the probe found, and that is on purpose.
 *
 * It is the LIVENESS field: the compose healthcheck, the release smoke job and
 * HealthProbe::probeRender() all read this endpoint to answer "is the render
 * tier up", and a container whose browser gained a CSS feature is up. The
 * capability verdict is its own field, where a monitor can look for it
 * deliberately instead of having liveness silently redefined underneath it.
 *
 * The full result matrix is included rather than summarised behind a second
 * endpoint: this is the place the service already reports about itself, it is
 * a couple of kilobytes, and an operator explaining a pagination change should
 * not have to discover a second URL to see what was measured.
 */
app.get('/health', (_req, res) => {
  res.status(200).json({
    status: 'ok',
    ...BUILD_INFO,
    // Which additions this image has, so an app can ask before it counts on
    // one (WHIT-2155). Not part of the render contract: no PDF depends on it.
    features: ['images'],
    browser: browserReport(),
    capabilities: capabilityReport,
  });
});

/**
 * The 401 body. It says which side to fix, and nothing about the secret
 * itself: "this service has none" and "yours does not match" are both
 * operator mistakes with different fixes, and neither helps a guesser, since
 * an unconfigured service refuses every value alike. It never says that other
 * apps print here.
 */
function refuse(res) {
  const error =
    callers.names.length === 0
      ? 'RENDER_SHARED_SECRET is unset or shorter than 32 characters on the render service; set the same value on the app and the render service'
      : 'X-Render-Secret does not match this render service\'s RENDER_SHARED_SECRET; set the same value on the app and the render service';
  res.status(401).json({ error });
}

/**
 * Who is asking, decided before anything is spent on the request: no body is
 * parsed, no slot taken and no app's budget used for a caller with no accepted
 * secret.
 */
function authenticate(req, res, next) {
  const caller = callers.identify(req.get('x-render-secret'));
  if (caller === null) {
    refusedRateLimiter(req, res, () => refuse(res));
    return;
  }
  req.renderCaller = caller;
  next();
}

/** What every POST route goes through before its own handler. */
const renderRoute = [authenticate, renderRateLimiter, express.json({ limit: '25mb' })];
/** The same for the one that takes a PDF. */
const pdfRoute = [authenticate, renderRateLimiter, express.raw({ type: 'application/pdf', limit: '25mb' })];

/**
 * Run a render handler in one of the caller's slots, and give the slot back
 * when the work ends. `signal` aborts when the caller hangs up (an app gives
 * up after RENDER_TIMEOUT_SECONDS), so no Chromium time is spent on a PDF
 * nobody is waiting for.
 */
function inSlot(handler) {
  return async (req, res) => {
    const release = slots.acquire(req.renderCaller);
    if (release === null) {
      res.set('Retry-After', '2');
      res.status(503).json({ error: 'Render service is busy; please retry shortly' });
      return;
    }
    const hungUp = new AbortController();
    res.on('close', () => {
      if (!res.writableFinished) hungUp.abort();
    });
    try {
      await handler(req, res, hungUp.signal);
    } finally {
      release();
    }
  };
}

/** A render that ended without a PDF: logged with whose it was, answered without detail. */
function failRender(req, res, what, err, signal) {
  if (signal.aborted) {
    // eslint-disable-next-line no-console
    console.warn(`[whity_render] ${what} render for ${req.renderCaller} stopped: the caller hung up`);
    return;
  }
  // eslint-disable-next-line no-console
  console.error(`[whity_render] ${what} render for ${req.renderCaller} failed:`, err && err.stack ? err.stack : err);
  res.status(500).json({ error: 'Render failed' });
}

/**
 * Whether the caller's secret is accepted (WHIT-1001), without rendering.
 * Core asks this to tell an operator "the secrets differ" before any print
 * fails, and to keep that check off the render rate limit.
 *
 * It answers only accepted (204) or refused (401, `{"error":"refused"}`):
 * unlike the render routes it does not say which side to fix, so a caller
 * with no secret learns nothing about the service's own configuration.
 */
app.get('/auth-check', authCheckRateLimiter, (req, res) => {
  if (callers.identify(req.get('x-render-secret')) === null) {
    res.status(401).json({ error: 'refused' });
    return;
  }
  res.status(204).end();
});

/**
 * The FLOWING render mode (#1072, first half).
 *
 * Takes a CONTENT TREE with no positions and decides for itself how many
 * pages it becomes.
 *
 * Answers the PDF bytes, plus the pagination facts in response headers: how
 * many pages the document turned out to be, and how many of those are
 * generated front matter. A caller cannot know either in advance — that is
 * the definition of a flowing document — and both are needed to check that
 * what came back is what was asked for.
 *
 * Shares the rate limiter and the slots with `POST /render/labels` rather than getting
 * its own, because the resource being protected is the same one: a single
 * Chromium instance. Two independent windows would let a caller drive twice
 * the concurrent renders by alternating endpoints.
 */
app.post('/render/flow', renderRoute, inSlot(async (req, res, signal) => {
  const validationError = validateFlowPayload(req.body);
  if (validationError) {
    res.status(422).json({ error: validationError });
    return;
  }

  // The boot probe is awaited HERE and nowhere else (#1134). The flowing mode
  // is the one caller whose correctness depends on how this browser fragments
  // content, so it is the one that waits for the answer; `/health` reports
  // `pending` meanwhile and `POST /render/labels` never waits at all.
  //
  // The wait is BOUNDED. An unbounded one would turn a probe that hangs into
  // renders that hang, which is the outage this change is not allowed to
  // create; a request that gives up waiting proceeds ungated, because not
  // knowing has never been evidence that anything changed.
  await waitForCapabilityReport();

  if (FLOW_REQUIRES_CAPABILITIES && capabilityReport.status === STATUS_DEGRADED) {
    // Named, not generic: the whole point is that the operator can attribute
    // this to the browser rather than hunting a change in this repository.
    res.status(503).json({
      error:
        'Flow rendering is refused: this browser no longer behaves the way the paginator ' +
        'requires. See GET /health -> capabilities.required_failures.',
      required_failures: capabilityReport.required_failures,
    });
    return;
  }

  try {
    const { pdf, pagination } = await renderFlowToPdf(req.body, { signal });
    res.status(200);
    res.set('Content-Type', 'application/pdf');
    res.set('X-Render-Page-Count', String(pagination.pageCount));
    res.set('X-Render-Front-Matter-Pages', String(pagination.frontMatterPages));
    res.set('X-Render-Paginate-Ms', String(pagination.paginateMs));
    res.send(pdf);
  } catch (err) {
    // A document whose CONTENT cannot be laid out is the caller's to fix
    // (WHIT-674): 422, with the sentence and the problems - page, reason, unit
    // and anchor, all values the renderer itself produced. Anything else,
    // including a layout fault of the renderer's own, stays a 500 whose detail
    // goes only to the log.
    if (err && err.name === 'FlowLayoutError' && err.contentOnly) {
      // eslint-disable-next-line no-console
      console.warn('[whity_render] flow document cannot be laid out:', err.message);
      res.status(422).json({
        error: err.message,
        problems: err.problems.map((p) => ({
          page: p.page,
          reason: p.reason,
          ...(p.unit ? { unit: p.unit } : {}),
          ...(p.anchor ? { anchor: p.anchor } : {}),
        })),
      });
      return;
    }
    failRender(req, res, 'flow', err, signal);
  }
}));

/**
 * POST /render/images?dpi=203&trim=1: a finished PDF in, pictures of its pages
 * out (src/images.js, WHIT-2155). Same auth, rate limiter and slots as the
 * other routes. X-Render-Page-Count and X-Render-Width-Mm say what it was.
 */
app.post('/render/images', pdfRoute, inSlot(async (req, res, signal) => {
  const options = readOptions(req.query);
  if (options === null) {
    res.status(422).json({ error: '"dpi" must be a whole number from 72 to 300, and "trim" 0 or 1' });
    return;
  }
  if (!Buffer.isBuffer(req.body) || req.body.subarray(0, 5).toString('latin1') !== '%PDF-') {
    res.status(422).json({ error: 'Send a PDF' });
    return;
  }
  try {
    const { file, pages, widthMm } = await renderPdfToImages(req.body, { ...options, signal });
    res.status(200);
    res.set('Content-Type', IMAGES_TYPE);
    res.set('X-Render-Page-Count', String(pages));
    res.set('X-Render-Width-Mm', String(Math.round(widthMm)));
    res.send(file);
  } catch (err) {
    if (err instanceof ImagesRefused) {
      res.status(422).json({ error: err.message });
      return;
    }
    failRender(req, res, 'images', err, signal);
  }
}));

/**
 * POST /render/labels — a label sheet (E.43): one label per record or CSV
 * row, as many sheets as it takes. No paginator; each sheet is one page.
 * X-Render-Labels-Clipped says how many labels were cut at their edge.
 * Same auth and rate limiter as the other routes (one Chromium).
 */
app.post('/render/labels', renderRoute, inSlot(async (req, res, signal) => {
  const validationError = validateLabelsPayload(req.body);
  if (validationError) {
    res.status(422).json({ error: validationError });
    return;
  }
  try {
    const { pdf, pagination } = await renderHtmlToPdf(buildLabelsHtml(req.body), { signal });
    res.status(200);
    res.set('Content-Type', 'application/pdf');
    res.set('X-Render-Page-Count', String(pagination.pageCount));
    res.set('X-Render-Labels-Clipped', String(pagination.clipped ?? 0));
    res.send(pdf);
  } catch (err) {
    failRender(req, res, 'labels', err, signal);
  }
}));

/**
 * A body that could not be read. Express's own handler would log the parser's
 * message, which quotes the body, and one app's documents have no place in the
 * log of a service several apps share.
 */
// eslint-disable-next-line no-unused-vars
app.use((err, req, res, next) => {
  if (res.headersSent) {
    res.destroy();
    return;
  }
  const status = err && err.status >= 400 && err.status < 500 ? err.status : 500;
  // eslint-disable-next-line no-console
  console.warn(`[whity_render] request from ${req.renderCaller || 'unknown'} refused (${status}, ${(err && err.type) || 'error'})`);
  const reasons = { 400: 'Request body must be valid JSON', 413: 'Request body is too large' };
  res.status(status).json({ error: reasons[status] || 'Request could not be read' });
});

/**
 * Say, once, in the log, which browser this container is running (#1134).
 *
 * The Dockerfile installs `chromium` with no version constraint, so this is
 * the line that turns "the PDFs changed and nothing in git did" into an
 * attributable fact. It is printed even when nothing was recorded, because
 * "this build cannot say" is itself the thing an operator needs to know.
 */
function logRecordedBrowser() {
  if (RECORDED_BROWSER.source === 'unknown') {
    // eslint-disable-next-line no-console
    console.warn(
      '[whity_render] browser: NOT RECORDED — dist/browser-info.json is missing or unreadable. ' +
        'An image build writes it (npm run build:browser-info); a bare checkout does not.'
    );
    return;
  }

  // eslint-disable-next-line no-console
  console.log(
    `[whity_render] browser: ${RECORDED_BROWSER.version}` +
      (RECORDED_BROWSER.package_version ? ` (apt ${RECORDED_BROWSER.package_version})` : '') +
      ` at ${RECORDED_BROWSER.executable}, recorded ${RECORDED_BROWSER.recorded_at}`
  );
}

/**
 * Kick off the capability probe WITHOUT blocking `listen()`.
 *
 * The browser launch dominates the probe's cost and is entirely
 * environment-dependent (sub-second on a Linux host; tens of seconds on a
 * Docker Desktop VM waiting out dbus timeouts), so nothing is allowed to wait
 * on it that does not have to. `/health` answers immediately with
 * `capabilities.status: "pending"`.
 *
 * WHAT HAPPENS WHEN THE PROBE ITSELF CANNOT RUN
 *
 * The service starts anyway, `status` becomes `"error"`, and NOTHING is gated.
 * That is a decision, not an oversight. The probe is a detector; a detector
 * that can stop the service converts a diagnostic into an outage, and a crash
 * loop is strictly harder to diagnose than a running container whose /health
 * says the probe could not run. A browser that genuinely cannot launch already
 * fails every render with a logged stack and a 500 — pre-empting that with a
 * dead container adds no information and removes the endpoint you would use to
 * find out.
 */
function startCapabilityProbe() {
  capabilityReport = { ...capabilityReport, status: STATUS_PENDING };

  capabilityPromise = runCapabilityProbe()
    .then((report) => {
      capabilityReport = report;
      logCapabilityReport(report);
      return report;
    })
    .catch((err) => {
      // runCapabilityProbe() does not reject; this is belt-and-braces so a
      // future refactor cannot turn a probe bug into an unhandled rejection.
      capabilityReport = {
        ...capabilityReport,
        status: STATUS_ERROR,
        error: String((err && err.message) || err),
      };
      // eslint-disable-next-line no-console
      console.error('[whity_render] capability probe threw:', err);
      return capabilityReport;
    });

  return capabilityPromise;
}

function logCapabilityReport(report) {
  /* eslint-disable no-console */
  if (report.status === STATUS_ERROR) {
    console.error(
      `[whity_render] capability probe COULD NOT RUN (${report.ms} ms): ${report.error}. ` +
        'The service is up and nothing is gated; renders may still fail for the same reason.'
    );
    return;
  }

  console.log(
    `[whity_render] capability probe: ${report.status} in ${report.ms} ms` +
      (report.phases ? ` (launch ${report.phases.launch_ms} ms of it)` : '') +
      (report.running_banner ? ` — ${report.running_banner}` : '') +
      (report.unknown.length > 0 ? `; could not determine: ${report.unknown.join(', ')}` : '')
  );

  for (const line of report.notable) {
    console.warn(`[whity_render] browser capability CHANGED — ${line}`);
  }

  if (report.notable.length > 0) {
    console.warn(
      '[whity_render] Nothing is broken by the above and nothing is gated on it. A capability ' +
        'that ARRIVED may make the in-page paginator unnecessary; see #1134 and ' +
        'docs/wiki/Document-Render-Service.md.'
    );
  }

  if (report.status === STATUS_DEGRADED) {
    console.error(
      '[whity_render] ' + '='.repeat(70) + '\n' +
        '[whity_render] THIS BROWSER NO LONGER BEHAVES THE WAY THE PAGINATOR REQUIRES.\n' +
        report.required_failures.map((line) => `[whity_render]   - ${line}`).join('\n') +
        '\n[whity_render] POST /render/flow is refused with 503' +
        (FLOW_REQUIRES_CAPABILITIES ? '' : ' — EXCEPT that the gate is disabled by RENDER_FLOW_REQUIRE_CAPABILITIES=false') +
        '.\n[whity_render] POST /render/labels is NOT gated; check its output by hand.\n' +
        '[whity_render] ' + '='.repeat(70)
    );
  }
  /* eslint-enable no-console */
}

function start() {
  logRecordedBrowser();

  const server = app.listen(PORT, () => {
    // eslint-disable-next-line no-console
    console.log(`[whity_render] listening on :${PORT}`);
  });

  startCapabilityProbe();

  const stop = async (signal) => {
    // eslint-disable-next-line no-console
    console.log(`[whity_render] received ${signal}, shutting down`);
    server.close();
    await shutdown();
    process.exit(0);
  };
  process.on('SIGTERM', () => stop('SIGTERM'));
  process.on('SIGINT', () => stop('SIGINT'));

  return server;
}

if (require.main === module) {
  start();
}

// `startCapabilityProbe` is exported so tests can drive the gate with a mocked
// probe instead of a real Chromium — the gate is the part of #1134 that can
// refuse traffic, so it is the part that most needs proving.
module.exports = { app, start, startCapabilityProbe };
