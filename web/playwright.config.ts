import { defineConfig, devices } from '@playwright/test';
import {
  adminStatePath,
  systemStatePath,
  delegateStatePath,
  userStatePath,
} from './e2e/support/storage';

/**
 * Playwright configuration for the whity-core web UI E2E suite.
 *
 * Prerequisites (NOT started by Playwright):
 *  - The backend stack (FrankenPHP + PostgreSQL) must be running at
 *    http://localhost:8000 (docker compose project `whity-demo`).
 *
 * The frontend dev server IS started by Playwright via the `webServer`
 * block below (port 3010, so it never collides with a developer's own
 * `next dev` on :3000). `reuseExistingServer` keeps an already-running
 * instance alive on local re-runs.
 *
 * The relative `/api/*` calls made by the app are proxied to the backend by
 * the catch-all route handler at `app/api/[...path]/route.ts` (hard-coded to
 * http://localhost:8000), so no extra env/rewrite config is needed for the
 * proxied calls to reach the backend from this dev instance.
 *
 * Projects:
 *  - `setup`     logs in once per role and saves browser storage state. Also
 *                provisions the delegate account + its delegations (WC-173).
 *  - `authflow`  the from-scratch login/logout/role-switch specs (no stored auth).
 *  - `admin`     admin-authenticated specs (depends on `setup`).
 *  - `user`      regular-user-authenticated specs (depends on `setup`).
 *  - `matrix-*`  the multi-role matrix (WC-173): every `e2e/matrix-*.spec.ts`
 *                file runs THREE times — once per role project (admin / user /
 *                delegate) — branching its expectations on the `role` fixture
 *                (see e2e/support/fixtures.ts for the spec contract).
 */

const PORT = Number(process.env.E2E_PORT ?? 3010);
const BASE_URL = process.env.E2E_BASE_URL ?? `http://localhost:${PORT}`;

export default defineConfig({
  testDir: './e2e',
  fullyParallel: false,
  forbidOnly: !!process.env.CI,
  // One retry everywhere: CI and local runs share the same flakiness policy
  // (a retry must be able to succeed, so specs are self-arranging).
  retries: 1,
  // One worker: the suite mutates a shared dev database, so serialised writes
  // keep runs deterministic and re-runnable.
  workers: 1,
  // The JSON report (CI sets PLAYWRIGHT_JSON_OUTPUT_FILE) feeds the per-file
  // timings scripts/e2e-shard.mjs balances the shards on (WHIT-935).
  reporter: process.env.CI
    ? [
        ['list'],
        ['html', { open: 'never' }],
        ...(process.env.PLAYWRIGHT_JSON_OUTPUT_FILE ? [['json'] as ['json']] : []),
      ]
    : 'list',
  timeout: 45_000,
  expect: { timeout: 12_000 },
  use: {
    baseURL: BASE_URL,
    trace: 'on-first-retry',
    screenshot: 'only-on-failure',
    video: 'off',
  },
  projects: [
    // WHIT-2180: the picture in a problem report, drawn by the engines of
    // Safari and Firefox. Only where those two are installed: CI does that in
    // the one shard that has this file, and sets the variable. Here:
    // `npx playwright install webkit firefox`, then E2E_OTHER_BROWSERS=1.
    ...(process.env.E2E_OTHER_BROWSERS
      ? [
          {
            name: 'report-webkit',
            testMatch: /report-problem-browsers\.spec\.ts/,
            use: { ...devices['Desktop Safari'] },
          },
          {
            name: 'report-firefox',
            testMatch: /report-problem-browsers\.spec\.ts/,
            use: { ...devices['Desktop Firefox'] },
          },
        ]
      : []),
    {
      name: 'setup',
      testMatch: /support[\\/]auth\.setup\.ts/,
      use: { ...devices['Desktop Chrome'] },
    },
    {
      name: 'authflow',
      // register and verify-email are logged-out flows too; both sat unwired
      // from July to November 2026 (WHIT-638).
      testMatch: /(auth(-bugs|-transitions)?|register|verify-email)\.spec\.ts/,
      use: { ...devices['Desktop Chrome'] },
    },
    {
      name: 'user',
      testMatch: /regular-user\.spec\.ts/,
      dependencies: ['setup'],
      use: { ...devices['Desktop Chrome'], storageState: userStatePath },
    },
    {
      name: 'admin',
      // `document-record` (#993) joins the admin allow-list rather than being
      // picked up automatically: this is an explicit per-project list, so a new
      // spec file that is not named here runs under NO project at all and
      // silently never executes. `document-library` (#1006) is here for exactly
      // that reason — it was written against an earlier version of this list and
      // would otherwise have been dropped by the rewrite that added the others.
      testMatch: /(zz-sign-in-pictures|agents-pages|two-step-first-time|inbox|route-send|easy-review|money-phone|money-desk-look|phone-record-lines|phone-plugin-record|phone-stock-customers|phone-admin-lists|phone-settings-tables|phone-strips|phone-cards|phone-approvals|list-review|connection-unsure|approvals-list|approval-card-languages|chat-request-card|chat-phone|search-chat|search-results|refusals-arabic|item-tax|navigation|page-search|roles|users|ous-tenants|ous-hub|stats|settings-2fa|profile|own-picture|website-settings|branding|global-settings|sso|email-settings|mcp-connect|document-create|document-record|document-library|document-long-title|form-document-fit|form-return|form-files|form-files-stored|form-files-reviewed|form-journey|rtl-direction|user-groups|workspace-create-paid|workspace-create-pay-step|workspace-switch-refresh|plugin-embed-isolation|role-record-sections|sidebar-rail|easy-mode-cards|visit-records-role|private-chat-notices|splash|plugin-field-help|workspace-needed|problem-reports|report-a-problem)\.spec\.ts/,
      dependencies: ['setup'],
      use: { ...devices['Desktop Chrome'], storageState: adminStatePath },
    },
    // WC-221: the plugin upload + RBAC-visibility journeys run admin-authenticated
    // (the upload/enable lifecycle needs admin); the read-only delegate journey
    // logs in within the spec against a plugins:read-only delegation it provisions.
    {
      name: 'plugins-upload',
      testMatch: /plugin-upload\.spec\.ts/,
      dependencies: ['setup'],
      // Changing what's installed is the operator's (WHIT-869): the system tenant.
      use: { ...devices['Desktop Chrome'], storageState: systemStatePath },
    },
    // WC-228: the UiKitShowcase example plugin's UI-Kit Reference block screen
    // runs admin-authenticated (the migration grants uikit:view to admin, so
    // the admin sees the feature). It proves the SDK block contract -> host
    // validation -> web renderer -> example-plugin pipeline end-to-end.
    {
      name: 'plugins-uikit',
      testMatch: /ui-kit-showcase\.spec\.ts/,
      dependencies: ['setup'],
      use: { ...devices['Desktop Chrome'], storageState: adminStatePath },
    },
    // WHIT-1202: a template's locked card starts its paid plugin's trial. It
    // uploads two throwaway plugins as the operator (in the spec), then works
    // in the admin's workspace.
    {
      name: 'templates-locked',
      testMatch: /(template-locked-card|plugin-unpaid-link)\.spec\.ts/,
      dependencies: ['setup'],
      use: { ...devices['Desktop Chrome'], storageState: adminStatePath },
    },
    // #964: the plugin screen-override mechanism, proven in a real browser.
    // Runs admin-authenticated (DemoCatalog's migration grants
    // demo_catalog:view to admin). It needs a browser specifically: the
    // override registry has one instance per Next module graph, and only the
    // client bundle can show whether the registrations reached the browser —
    // jest has a single graph and cannot tell the two apart.
    {
      name: 'plugins-override',
      testMatch: /plugin-screen-override\.spec\.ts/,
      dependencies: ['setup'],
      use: { ...devices['Desktop Chrome'], storageState: adminStatePath },
    },
    // The multi-role matrix (WC-173): one spec file, three role projects.
    // All three share the same testMatch, so every e2e/matrix-*.spec.ts runs
    // once per role; specs read the role via the `role` fixture (which parses
    // the `matrix-` project-name suffix) and branch their expectations on it.
    {
      name: 'matrix-admin',
      testMatch: /matrix-.*\.spec\.ts/,
      dependencies: ['setup'],
      use: { ...devices['Desktop Chrome'], storageState: adminStatePath },
    },
    {
      name: 'matrix-user',
      testMatch: /matrix-.*\.spec\.ts/,
      dependencies: ['setup'],
      use: { ...devices['Desktop Chrome'], storageState: userStatePath },
    },
    {
      name: 'matrix-delegate',
      testMatch: /matrix-.*\.spec\.ts/,
      dependencies: ['setup'],
      use: { ...devices['Desktop Chrome'], storageState: delegateStatePath },
    },
  ],
  webServer: {
    // CI builds the app first and sets E2E_NEXT_START, so the suite runs
    // against `next start` — the production server, as deployed — instead of
    // `next dev`, which compiles every route on its first visit and spent a
    // good part of each shard doing so (WHIT-1222). Locally it stays `next dev`.
    command: process.env.E2E_NEXT_START
      ? `npm run start -- -p ${PORT}`
      : `npm run dev -- -p ${PORT}`,
    url: `${BASE_URL}/login`,
    reuseExistingServer: true,
    timeout: 120_000,
    stdout: 'pipe',
    stderr: 'pipe',
  },
});
