import type { Page } from '@playwright/test';
import { whole } from './support/phone';
import { phonePages } from './support/phone-pages';

/** WHIT-2352: where a connected AI app asks before it changes something, and the workspace's rule. */

const at = '2026-12-20 08:00:00';
const key = (name: string, asks: string) => ({ jti: name, name, principal_kind: 'user', scope: [], expires_at: null, created_at: at, last_used_at: at, asks });
const keys = [key('Cursor', 'chat'), key('VS Code', 'whity'), key('Bakery helper', 'never')];
const signedIn = ['Claude', 'ChatGPT'].map((name, i) => ({
  id: i + 1, name, kind: 'oauth', personId: 1, lastUsedAt: at, revokedAt: null, revokedBy: null, isKey: false, canAllow: false, asks: i === 0 ? 'chat' : 'whity',
}));
const mine = { 'mcp/tokens': whole({ tokens: keys, ask_first_required: false }), 'mcp/apps': whole({ apps: signedIn }) };
const press = (page: Page, name: RegExp) => page.getByRole('button', { name }).filter({ visible: true }).first().click();

phonePages('Where AI apps ask', [
  { name: 'ask-my-apps', path: '/admin/ai-principals', permissions: [], answers: mine, shows: 'Cursor' },
  {
    name: 'ask-choice', path: '/admin/ai-principals', permissions: [], answers: mine, shows: 'Cursor',
    before: async (page) => {
      await press(page, /^(Change how Cursor asks|تغيير طريقة سؤال Cursor)$/);
      await page.getByRole('dialog').getByRole('radio').first().waitFor();
    },
  },
  {
    name: 'ask-rule', path: '/admin/ai-principals', permissions: ['mcp:tokens:manage'], shows: 'Cursor',
    answers: {
      ...mine,
      'admin/mcp/ask-first': whole({ required: true }),
      'admin/mcp/apps': whole({ apps: signedIn }),
      'admin/mcp/tokens': whole({
        data: keys.map(({ name, asks }, i) => ({ id: i + 1, jti: name, userId: 1, tenantId: 1, name, principalKind: 'user', scope: [], expiresAt: null, createdAt: at, lastUsedAt: at, asks })),
        pagination: { page: 1, perPage: 100, total: 3, totalPages: 1 },
      }),
    },
    before: async (page) => {
      await page.locator('main').first().getByRole('tab').last().click();
      await page.getByRole('switch').waitFor();
    },
  },
  {
    name: 'ask-connect', path: '/admin/ai-principals', permissions: [], shows: 'Cursor',
    answers: {
      ...mine,
      'mcp/connect': whole({ endpoint: 'https://app.example.com/mcp', serverEnabled: true, tenantEnabled: true, signIn: false, askFirstRequired: false, presets: { everything: ['tools:call'], readOnly: null }, areas: [] }),
    },
    before: async (page) => {
      await press(page, /^(Connect an AI app|ربط تطبيق ذكاء اصطناعي)$/);
      await page.getByRole('dialog').getByRole('button', { name: /^(Another app|تطبيق آخر)/ }).click();
      const first = page.locator('#mcp-asks-chat');
      await first.waitFor();
      await first.evaluate((el) => el.scrollIntoView({ block: 'start' }));
    },
  },
], { computer: true });
