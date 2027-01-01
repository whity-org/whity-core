/** #3480: why an AI app, a trial or an invitation was refused, in the reader's language. */
import fs from 'node:fs';
import path from 'node:path';
import { renderHook } from '@testing-library/react';
import { useAgentRefusal } from '@/components/agents/use-agent-refusal';
import { useContactRefusal } from '@/components/contacts/use-contact-refusal';
import { usePluginRefusal } from '@/components/plugins/use-plugin-refusal';
import { ContactRequestError } from '@/lib/contacts/api';
import { codedAnswer } from '@/lib/refused-text';

let language = 'ar';
jest.mock('@whity/features/i18n', () => {
  const t = (_key: string, english: string, values: Record<string, unknown> = {}) =>
    `«${english.replace(/\{(\w+)\}/g, (_all, name: string) => String(values[name]))}»`;
  return { useTranslation: () => t, useLanguageCode: () => language };
});

const root = path.resolve(__dirname, '../..');
const read = (file: string) => fs.readFileSync(path.join(root, file), 'utf8');
const codes = (file: string) => [...read(file).matchAll(/'(?:code|reason)' => '([a-z_]+)'/g)].map((match) => match[1] ?? '');

beforeEach(() => {
  language = 'ar';
});

it('words why an AI app’s access stayed as it was', () => {
  const said = renderHook(() => useAgentRefusal()).result.current;
  expect(said(codedAnswer({ error: 'x', details: { code: 'ask_first_required' } }), 'the fallback', 409)).toContain('ask first');
  expect(said(codedAnswer({ error: 'Insufficient permissions', required: 'mcp:manage' }), 'the fallback', 403)).toContain('don’t have the permission');
  expect(said(codedAnswer({ error: 'Unauthenticated' }), 'the fallback', 401)).toBe('the fallback');
  const words = read('web/components/agents/use-agent-refusal.ts');
  const found = codes('src/Mcp/Auth/McpTokenHandler.php');
  expect(found).toContain('ask_first_required');
  // Only an agent's own key can ask for more than its maker may give, and its form says so beside the field.
  expect(found.filter((code) => code !== 'grant_above_issuer' && !words.includes(`      ${code}:`))).toEqual([]);
});

it('words why a trial didn’t start, by the name people know', () => {
  const said = renderHook(() => usePluginRefusal()).result.current;
  const refuse = (details: object) => said('Whity for Salons', { error: 'The sentence', details }, 'the fallback', 409);
  expect(refuse({ reason: 'trial_unavailable' })).toBe('«There is no trial left for Whity for Salons in this workspace.»');
  expect(refuse({ reason: 'dependency_needs_purchase', plugin: 'Inventory' })).toContain('needs Inventory first');
  const words = read('web/components/plugins/use-plugin-refusal.ts');
  const offers = codes('src/Api/WorkspaceTemplatesApiHandler.php').filter((code) => code !== 'unreadable');
  expect(offers).toEqual(expect.arrayContaining(['offer_gone', 'setup_gone', 'trial_unavailable']));
  expect(offers.filter((code) => !words.includes(`case '${code}':`))).toEqual([]);
});

it('words why an invitation wasn’t sent, and says only that when nobody has words for it', () => {
  const said = (status: number, details: Record<string, unknown>) =>
    renderHook(() => useContactRefusal()).result.current(
      new ContactRequestError('The invitation was not sent', status, 'The sentence', (details.reason as string | undefined) ?? null, details),
      'the fallback'
    );
  expect(said(404, { reason: 'contact_gone' })).toBe('«This contact isn’t here any more.»');
  expect(said(429, { code: 'rate_limited' })).toContain('Too many tries');
  expect(said(403, {})).toContain('don’t have the permission');
  expect(said(500, {})).toBe('the fallback');
  language = 'en';
  expect(said(500, {})).toBe('The invitation was not sent');

  const page = read('web/app/(protected)/contacts/[id]/page.tsx');
  const words = read('web/components/contacts/use-contact-refusal.ts');
  const found = codes('src/Api/ContactInviteApiHandler.php');
  expect(found).toContain('contact_gone');
  expect(found.filter((code) => !page.includes(`case '${code}':`) && !words.includes(`      ${code}:`))).toEqual([]);
});
