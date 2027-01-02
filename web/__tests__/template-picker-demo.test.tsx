/**
 * WHIT-1860: the ready setup of a company built in the website's demo is open
 * for the person to confirm, and nothing is saved before they do.
 */
import React from 'react';
import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';

const push = jest.fn();
jest.mock('next/navigation', () => ({ useRouter: () => ({ push, refresh: jest.fn() }) }));
const addToast = jest.fn();
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast }) }));
jest.mock('@/lib/branding-context', () => ({
  useHomePath: () => '/dashboard',
  useRefreshBranding: () => async () => {},
  useWorkspaceCurrency: () => 'USD',
}));
jest.mock('@/lib/api/client', () => jest.requireActual('./helpers/fetch-like-api').fetchLikeClient());

import TemplatePickerPage from '@/app/(protected)/setup/template/page';

const card = (key: string, name: string, theme: unknown = null) => ({
  key, name, summary: `${name} summary`, icon: null, setsUp: ['A form'], hasExamples: false, hasSetup: false, offer: null, theme, chosen: false, update: null, pluginOn: true, version: 1, plugin: null,
});
let offerPicker = true;
let mayStart = true;
let refuse: string | null = null;

const calls = () => (global.fetch as jest.Mock).mock.calls
  .filter(([url, init]) => init.method !== 'GET' && !String(url).endsWith('/preview'))
  .map(([url, init]) => [init.method, url, JSON.parse(init.body)]);

beforeEach(() => {
  jest.clearAllMocks();
  window.localStorage.clear();
  offerPicker = true;
  mayStart = true;
  refuse = null;
  global.fetch = jest.fn(async (url: string) => {
    const body = url.endsWith('/workspace/templates')
      ? { data: { templates: [card('bakery', 'Bakery', { id: 'templates.market', name: 'Market' }), card('blank', 'Start blank')], chosen: [], offerPicker, mayStart: offerPicker && mayStart, examples: 0 } }
      : url.endsWith('/themes')
        ? { data: { themes: [{ id: 'whity.desert', name: { en: 'Desert', ar: 'صحراء' } }] } }
        : { data: { items: [] } };
    const ok = url !== refuse;
    return { ok, status: ok ? 200 : 403, json: async () => body };
  }) as never;
});

function remember(setup: object) {
  window.localStorage.setItem('whity.demoSetup', JSON.stringify({ setup: { v: 1, ...setup }, at: Date.now() }));
}

async function open() {
  await act(async () => {
    render(<TemplatePickerPage />);
  });
}

test('opens the matching setup with the look and limit, and saves them only on confirm', async () => {
  remember({ kind: 'bakery', name: 'Example Bakery', theme: 'desert', limit: 40 });
  await open();

  expect(await screen.findByRole('dialog', { name: 'Bakery' })).toBeInTheDocument();
  expect(screen.getByRole('switch', { name: /Use the look you chose: Desert/ })).toBeChecked();
  expect(screen.getByRole('switch', { name: /worth more than .*40\.00/ })).toBeChecked();
  expect(calls()).toEqual([]);

  fireEvent.click(screen.getByRole('button', { name: 'Set it up' }));
  await waitFor(() => expect(push).toHaveBeenCalledWith('/dashboard'));
  expect(calls()).toEqual([
    ['POST', '/api/v1/workspace/templates/bakery/apply', { examples: false, theme: false }],
    ['PATCH', '/api/v1/settings', { settings: { branding_theme: 'whity.desert' } }],
    ['PATCH', '/api/v1/inventory/settings', { approve_adjustments_above: '40' }],
  ]);
  expect(window.localStorage.getItem('whity.demoSetup')).toBeNull();
});

test('a switch turned off is not saved', async () => {
  remember({ kind: 'bakery', theme: 'desert', limit: 40 });
  await open();
  fireEvent.click(await screen.findByRole('switch', { name: /Use the look you chose/ }));
  fireEvent.click(screen.getByRole('switch', { name: /worth more than/ }));
  fireEvent.click(screen.getByRole('button', { name: 'Set it up' }));
  await waitFor(() => expect(push).toHaveBeenCalled());
  expect(calls()).toHaveLength(1);
});

test('a shop starts empty and says so; going back forgets it', async () => {
  remember({ kind: 'shop' });
  await open();
  expect(await screen.findByRole('dialog', { name: 'Start blank' })).toBeInTheDocument();
  expect(screen.getByTestId('demo-setup-note')).toHaveTextContent('it starts empty');

  fireEvent.click(screen.getByRole('button', { name: 'Back' }));
  await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
  expect(calls()).toEqual([]);
  expect(window.localStorage.getItem('whity.demoSetup')).toBeNull();
});

test('a look that could not be saved is said, and the setup still stands', async () => {
  refuse = '/api/v1/settings';
  remember({ kind: 'bakery', theme: 'desert' });
  await open();
  fireEvent.click(await screen.findByRole('button', { name: 'Set it up' }));
  await waitFor(() => expect(push).toHaveBeenCalledWith('/dashboard'));
  expect(addToast).toHaveBeenCalledWith(expect.stringContaining('the look could not be saved'), 'warning', 8000);
});

test('opens nothing without a demo, or in a workspace that is already set up', async () => {
  await open();
  expect(await screen.findByText('Bakery')).toBeInTheDocument();
  expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
});

test('a workspace that is already set up says once that the demo was not added', async () => {
  offerPicker = false;
  remember({ kind: 'bakery', theme: 'desert' });
  await open();
  expect(await screen.findByText('Bakery')).toBeInTheDocument();
  expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
  expect(screen.getByTestId('demo-setup-notice')).toHaveTextContent('already set up');
  expect(calls()).toEqual([]);
});

test('a connection that drops while setting up is said, and it can be done again', async () => {
  remember({ kind: 'bakery', name: 'Example Bakery' });
  await open();
  const usual = (global.fetch as jest.Mock).getMockImplementation()!;
  let dropped = false;
  (global.fetch as jest.Mock).mockImplementation(async (url: string) => {
    if (url.endsWith('/apply') && !dropped) {
      dropped = true;
      throw new TypeError('Failed to fetch');
    }
    return usual(url);
  });
  fireEvent.click(await screen.findByRole('button', { name: 'Set it up' }));
  expect(await screen.findByText(/connection dropped before it finished/)).toBeInTheDocument();
  expect(push).not.toHaveBeenCalled();
  expect(window.localStorage.getItem('whity.demoSetup')).not.toBeNull();

  fireEvent.click(screen.getByRole('button', { name: 'Set it up' }));
  await waitFor(() => expect(push).toHaveBeenCalledWith('/dashboard'));
  expect(window.localStorage.getItem('whity.demoSetup')).toBeNull();
});

// WHIT-1956: a sign-in leads here when the server didn't answer, whoever signed in.
describe('someone who may not set the workspace up', () => {
  const answer = (status: number) => {
    global.fetch = jest.fn(async () => ({ ok: false, status, json: async () => ({ error: 'no' }) })) as never;
  };

  test('is told so, can go home, and is offered nothing to set up', async () => {
    remember({ kind: 'bakery', theme: 'desert', limit: 40 });
    answer(403);
    await open();
    expect(await screen.findByTestId('template-no-access')).toHaveTextContent('people who manage its settings');
    expect(screen.getByRole('link', { name: 'Go to the home page' })).toHaveAttribute('href', '/dashboard');
    expect(screen.queryByRole('button', { name: 'Set it up' })).toBeNull();
    expect(screen.queryByRole('dialog')).toBeNull();
    expect(calls()).toEqual([]);
  });

  test('can go home while the server still gives no answer', async () => {
    remember({ kind: 'bakery' });
    answer(503);
    await open();
    expect(await screen.findByRole('link', { name: 'Go to the home page' })).toHaveAttribute('href', '/dashboard');
    expect(screen.getByRole('button', { name: 'Try again' })).toBeInTheDocument();
    expect(calls()).toEqual([]);
  });
});

test('the ready setups always offer the home page', async () => {
  await open();
  expect(await screen.findByRole('link', { name: 'Go to the home page' })).toHaveAttribute('href', '/dashboard');
});

test('a new workspace starts on the clock and in the money of where it is', async () => {
  const zone = jest.spyOn(Intl.DateTimeFormat.prototype, 'resolvedOptions').mockReturnValue({ timeZone: 'Asia/Amman' } as never);
  const answer = global.fetch as jest.Mock;
  const before = answer.getMockImplementation()!;
  answer.mockImplementation(async (url: string, init: never) =>
    url.endsWith('/v1/settings') ? { ok: true, status: 200, json: async () => ({ data: { effective: {}, schema: {}, overridden: ['locale'] } }) } : before(url, init)
  );
  await open();
  fireEvent.click(await screen.findByRole('button', { name: /Bakery/ }));
  expect(await screen.findByRole('combobox', { name: 'Your prices are in' })).toHaveTextContent('JOD');
  fireEvent.click(screen.getByRole('button', { name: 'Set it up' }));
  await waitFor(() => expect(push).toHaveBeenCalled());
  expect(calls()).toEqual([
    ['PATCH', '/api/v1/settings', { settings: { timezone: 'Asia/Amman', 'billing.default_currency': 'JOD' } }],
    ['POST', '/api/v1/workspace/templates/bakery/apply', { examples: false, theme: true }],
  ]);
  zone.mockRestore();
});

test.each(['older', 'already working'])('a workspace that is %s keeps its clock and its money', async (why) => {
  if (why === 'older') offerPicker = false;
  else mayStart = false;
  const zone = jest.spyOn(Intl.DateTimeFormat.prototype, 'resolvedOptions').mockReturnValue({ timeZone: 'Asia/Amman' } as never);
  const answer = global.fetch as jest.Mock;
  const before = answer.getMockImplementation()!;
  answer.mockImplementation(async (url: string, init: never) =>
    url.endsWith('/v1/settings') ? { ok: true, status: 200, json: async () => ({ data: { effective: {}, schema: {}, overridden: [] } }) } : before(url, init)
  );
  await open();
  fireEvent.click(await screen.findByRole('button', { name: /Bakery/ }));
  await screen.findByRole('dialog', { name: 'Bakery' });
  expect(screen.queryByRole('combobox')).not.toBeInTheDocument();
  fireEvent.click(screen.getByRole('button', { name: 'Set it up' }));
  await waitFor(() => expect(push).toHaveBeenCalled());
  expect(calls().map(([method]) => method)).toEqual(['POST']);
  zone.mockRestore();
});
