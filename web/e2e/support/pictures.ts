import type { Page, TestInfo } from '@playwright/test';

/**
 * Pictures of a screen for a person to look at. Off unless the E2E workflow is
 * started by hand with "pictures" on, which runs only the tests tagged
 * @pictures. They are attached to the JSON report (artifact `e2e-json-*`):
 *
 *   gh workflow run e2e.yml --ref <branch> -f pictures=true
 *   gh run download <run id> -p 'e2e-json-*' -D <folder>
 *   node scripts/e2e-pictures.mjs <folder> <folder for the pictures>
 */
export const PICTURES = process.env.E2E_PICTURES === 'true';

export async function picture(page: Page, testInfo: TestInfo, name: string): Promise<void> {
  await testInfo.attach(name, { body: await page.screenshot({ animations: 'disabled' }), contentType: 'image/png' });
}
