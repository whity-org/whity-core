/**
 * WHIT-1860: "Make it real" in the website's demo opens /register#setup=…
 * Anyone can write such a link, so only what is on the lists gets through.
 */
import { readdirSync } from 'node:fs';
import { join } from 'node:path';
import { TextDecoder, TextEncoder } from 'node:util';
import { arriveWithDemoSetup, DEMO_NAME_MAX, DEMO_THEMES, demoSetupFrom, demoSetupPath, demoTemplateKey, forgetDemoSetup, pendingDemoSetup } from '@/lib/demo-setup';
import { templatePickerPath } from '@/lib/workspace-template';

jest.mock('@/lib/workspace-template', () => ({ templatePickerPath: jest.fn() }));

Object.assign(globalThis, { TextDecoder, TextEncoder });

const encode = (text: string | Uint8Array) => Buffer.from(text as string).toString('base64url');
const link = (value: unknown) => `#setup=${encode(JSON.stringify(value))}`;
const GOOD = { v: 1, kind: 'bakery', name: 'Example Bakery', theme: 'desert', limit: 40, jobs: ['waste'], lang: 'en' };
const DAY = 86_400_000;

beforeEach(() => {
  window.localStorage.clear();
  window.history.replaceState(null, '', '/register');
  (templatePickerPath as jest.Mock).mockReset().mockResolvedValue('/setup/template');
});

describe('reading a link', () => {
  it('takes a good one, in either language', () => {
    expect(demoSetupFrom(link(GOOD))).toEqual({ kind: 'bakery', name: 'Example Bakery', theme: 'whity.desert', limit: 40, lang: 'en' });
    expect(demoSetupFrom(link({ ...GOOD, name: 'مخبز المثال', lang: 'ar' }))).toMatchObject({ name: 'مخبز المثال', lang: 'ar' });
  });

  it('needs only the version and the kind', () => {
    expect(demoSetupFrom(link({ v: 1, kind: 'office' }))).toEqual({ kind: 'office', name: '', theme: null, limit: null, lang: null });
  });

  it.each([
    ['nothing', ''],
    ['another fragment', '#top'],
    ['an empty one', '#setup='],
    ['not base64url', '#setup=%3Cscript%3E'],
    ['not JSON', `#setup=${encode('{oops')}`],
    ['not UTF-8', `#setup=${encode(Uint8Array.from([0x22, 0xff, 0x22]))}`],
    ['a list', link([GOOD])],
    ['null', link(null)],
    ['no version', link({ ...GOOD, v: undefined })],
    ['a newer version', link({ ...GOOD, v: 2 })],
    ['a version as text', link({ ...GOOD, v: '1' })],
    ['an unknown kind', link({ ...GOOD, kind: 'casino' })],
    ['a kind every object has', link({ ...GOOD, kind: 'constructor' })],
    ['a kind that is a list', link({ ...GOOD, kind: ['bakery'] })],
    ['one that is far too long', link({ ...GOOD, name: 'x'.repeat(5000) })],
  ])('ignores %s', (_what, hash) => {
    expect(demoSetupFrom(hash)).toBeNull();
  });

  it.each([['whity.desert'], ['../admin'], ['default'], [7], [['desert']]])('drops the theme %p and keeps the rest', (theme) => {
    expect(demoSetupFrom(link({ ...GOOD, theme }))).toMatchObject({ kind: 'bakery', theme: null });
  });

  it.each([[0], [-5], [2.5], [1e9], ['40'], [null]])('drops the limit %p and keeps the rest', (limit) => {
    expect(demoSetupFrom(link({ ...GOOD, limit }))).toMatchObject({ kind: 'bakery', limit: null });
  });

  it('keeps the name as one short line of plain text', () => {
    const name = (value: unknown) => demoSetupFrom(link({ ...GOOD, name: value }))?.name;
    expect(name('  Example\n\t Bakery\u0000 ')).toBe('Example Bakery');
    expect(name('Example\u202E\u2066\u200B Bakery')).toBe('Example Bakery');
    expect(Array.from(name('😀'.repeat(200)) ?? '')).toHaveLength(DEMO_NAME_MAX);
    expect(name({ toString: 'x' })).toBe('');
  });

  it('knows exactly the themes that come with Whity, but the default', () => {
    const files = readdirSync(join(__dirname, '../../src/Core/Theme/themes'));
    const ids = files.map((file) => file.replace(/^whity\.|\.json$/g, '')).filter((id) => id !== 'default');
    expect([...DEMO_THEMES].sort()).toEqual(ids.sort());
  });
});

describe('keeping it until the first sign-in', () => {
  it('remembers it and takes it out of the address', () => {
    window.history.replaceState(null, '', `/register?ref=abc${link(GOOD)}`);
    expect(arriveWithDemoSetup()?.name).toBe('Example Bakery');
    expect(window.location.hash).toBe('');
    expect(window.location.search).toBe('?ref=abc');
    expect(pendingDemoSetup()).toMatchObject({ kind: 'bakery', theme: 'whity.desert', limit: 40 });
    // The page reloaded: still there.
    expect(arriveWithDemoSetup()?.name).toBe('Example Bakery');
  });

  it('forgets it after a week, when asked, and when what is stored was changed', () => {
    window.history.replaceState(null, '', `/register${link(GOOD)}`);
    arriveWithDemoSetup(0);
    expect(pendingDemoSetup(7 * DAY)).not.toBeNull();
    expect(pendingDemoSetup(8 * DAY)).toBeNull();
    expect(pendingDemoSetup(1)).toBeNull();

    window.localStorage.setItem('whity.demoSetup', JSON.stringify({ setup: { ...GOOD, kind: '../x' }, at: Date.now() }));
    expect(pendingDemoSetup()).toBeNull();
    window.localStorage.setItem('whity.demoSetup', '{oops');
    expect(pendingDemoSetup()).toBeNull();

    window.localStorage.setItem('whity.demoSetup', JSON.stringify({ setup: GOOD, at: Date.now() }));
    forgetDemoSetup();
    expect(pendingDemoSetup()).toBeNull();
  });

  it('leads a sign-in to the ready setups only when one is waiting', async () => {
    await expect(demoSetupPath()).resolves.toBeNull();
    expect(templatePickerPath).not.toHaveBeenCalled();
    window.localStorage.setItem('whity.demoSetup', JSON.stringify({ setup: GOOD, at: Date.now() }));
    await expect(demoSetupPath()).resolves.toBe('/setup/template');
  });

  it('starts a shop and an office empty', () => {
    const key = (kind: string) => demoTemplateKey(demoSetupFrom(link({ v: 1, kind }))!);
    expect(['bakery', 'clinic', 'salon', 'shop', 'office'].map(key)).toEqual(['bakery', 'clinic', 'salon', 'blank', 'blank']);
  });
});
