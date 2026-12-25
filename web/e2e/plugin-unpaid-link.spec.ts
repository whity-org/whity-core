import { join } from 'node:path';
import { tmpdir } from 'node:os';
import { mkdir, mkdtemp, rm, writeFile } from 'node:fs/promises';
import { test, expect } from './support/fixtures';
import { ADMIN, SYSTEM_ADMIN } from './support/constants';
import { createAuthedApi } from './support/api';
import { picture } from './support/pictures';
import { zipPluginDir } from './support/plugin-zip';

/**
 * WHIT-1960 — a direct link to a screen of a paid plugin that is off here says
 * so, with the way to turn it on. A throwaway paid plugin is uploaded per run
 * and never turned on for the workspace.
 */

const STAMP = Date.now().toString(36);
const PAID = `E2eUnpaid${STAMP}`;
const SCREEN = `e2eunpaid${STAMP}-count`;
const HEADERS = { 'X-Requested-With': 'XMLHttpRequest' };

const SOURCE = `<?php

declare(strict_types=1);

namespace ${PAID};

use Whity\\Sdk\\PluginAccessInterface;
use Whity\\Sdk\\PluginDisplayNameInterface;
use Whity\\Sdk\\PluginFrontendInterface;
use Whity\\Sdk\\PluginInterface;

/** WHIT-1960 e2e: a paid plugin with one screen. */
final class Plugin implements PluginInterface, PluginAccessInterface, PluginDisplayNameInterface, PluginFrontendInterface
{
    public function getName(): string { return '${PAID}'; }
    public function getVersion(): string { return '1.0.0'; }
    public function getMigrations(): array { return []; }
    public function getPermissions(): array { return ['e2eunpaid${STAMP}:use']; }
    public function getHooks(): array { return []; }
    public function getRoutes(): array { return []; }
    public function getDisplayName(): array { return ['en' => 'Stock counts', 'ar' => 'جرد المخزون']; }
    public function getAccess(): ?array
    {
        return ['entitlement' => 'e2e_unpaid.access', 'product' => 'plugin.e2e-unpaid-${STAMP}', 'trialDays' => 14];
    }
    public function getFrontendFeatures(): array
    {
        return [[
            'id' => '${SCREEN}',
            'label' => ['en' => 'Count', 'ar' => 'الجرد'],
            'screen' => 'blocks',
            'requiredPermission' => 'e2eunpaid${STAMP}:use',
            'blocks' => [['type' => 'text', 'value' => 'Counts']],
        ]];
    }
}
`;

test.describe('A link to a paid plugin that is off (WHIT-1960)', () => {
  test.beforeAll(async ({ baseURL }) => {
    if (baseURL === undefined) throw new Error('baseURL is required');
    const operator = await createAuthedApi(baseURL, SYSTEM_ADMIN);
    const workDir = await mkdtemp(join(tmpdir(), 'whit1960-'));
    try {
      const dir = join(workDir, PAID);
      await mkdir(dir);
      await writeFile(join(dir, 'Plugin.php'), SOURCE);
      const upload = await operator.post('/api/v1/plugins/upload', {
        multipart: { package: { name: `${PAID}.zip`, mimeType: 'application/zip', buffer: await zipPluginDir(dir) } },
      });
      expect(upload.status(), await upload.text()).toBe(200);
      const enable = await operator.post(`/api/v1/plugins/${PAID}/enable`);
      expect(enable.status(), await enable.text()).toBe(200);
    } finally {
      await rm(workDir, { recursive: true, force: true });
      await operator.dispose();
    }
  });

  test.afterAll(async ({ baseURL }) => {
    if (baseURL === undefined) return;
    const operator = await createAuthedApi(baseURL, SYSTEM_ADMIN);
    await operator.post(`/api/v1/plugins/${PAID}/uninstall`, { data: { force: true, now: true } }).catch(() => undefined);
    await operator.dispose();
    const admin = await createAuthedApi(baseURL, ADMIN);
    await admin.patch('/api/v1/settings/language', { data: { language_code: 'en' }, headers: HEADERS }).catch(() => undefined);
    await admin.dispose();
  });

  for (const [language, device, size, name, sentence, button] of [
    ['en', 'computer', { width: 1280, height: 800 }, 'Stock counts', 'You can try it free in Settings › Plugins.', 'Open Settings › Plugins'],
    ['ar', 'phone', { width: 390, height: 844 }, 'جرد المخزون', 'يمكنك تجربتها مجاناً من الإعدادات › الإضافات.', 'افتح الإعدادات › الإضافات'],
  ] as const) {
    test(`says so and leads to the trial on a ${device} (${language}) @pictures`, async ({ page }, testInfo) => {
      await page.setViewportSize(size);
      await page.request.patch('/api/v1/settings/language', { data: { language_code: language }, headers: HEADERS });
      await page.goto(`/admin/x/${SCREEN}`);

      await expect(page.getByRole('heading', { name, level: 1 })).toBeVisible();
      await expect(page.getByText(sentence)).toBeVisible();
      expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)).toBeLessThanOrEqual(0);
      await picture(page, testInfo, `unpaid-link-${device}-${language}`);

      await page.getByRole('link', { name: button }).click();
      await page.waitForURL('**/admin/plugins');
      await expect(page.locator(`[id="plugin-${PAID}"]`)).toContainText(name);
      await expect(page.locator(`[id="plugin-${PAID}"]`).getByRole('button').first()).toBeVisible();
    });
  }
});
