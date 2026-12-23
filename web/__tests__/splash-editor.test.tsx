/**
 * Settings › Splash screens (WHIT-1804, docs/design/52-splash-screens.md section
 * 4): the list with its states and totals, and the editor: what it saves, what
 * publishing asks for, and that there is one main button.
 */
import React from 'react';
import { act, render, screen, waitFor, within } from '@testing-library/react';
import { userEvent } from '@testing-library/user-event';
import SplashScreensPage from '@/app/(protected)/admin/settings/splash-screens/page';
import SplashScreenPage from '@/app/(protected)/admin/settings/splash-screens/[id]/page';

const mockPush = jest.fn();
const mockToast = jest.fn();
let mockTenant = 1;
jest.mock('@/lib/api/client', () => ({
  api: { GET: jest.fn(), POST: jest.fn(), PATCH: jest.fn(), PUT: jest.fn(), DELETE: jest.fn() },
  apiFetch: jest.fn(async () => ({ ok: false })),
}));
jest.mock('next/navigation', () => ({ useRouter: () => ({ push: mockPush, prefetch: jest.fn() }), useParams: () => ({ id: '7' }) }));
jest.mock('@/lib/auth-context', () => ({ useAuth: () => ({ user: { tenant_id: mockTenant } }) }));
jest.mock('@/lib/branding-context', () => ({ useBranding: () => ({ siteName: 'Learnco' }) }));
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast: mockToast }) }));
// eslint-disable-next-line @typescript-eslint/no-require-imports
const mockApi = (require('@/lib/api/client') as { api: Record<'GET' | 'POST' | 'PATCH' | 'PUT' | 'DELETE', jest.Mock> }).api;

const EMPTY = { heading: '', body: '', button: '', alt: '' };
const EN = { heading: 'Spring courses', body: 'Four new courses.', button: 'See the courses', alt: 'A teacher at a board' };
const splash = (more = {}) => ({
  id: 7,
  status: 'draft',
  kind: 'news',
  audience: 'staff',
  reach: 'all',
  role_ids: [] as number[],
  place: 'usual',
  texts: { en: EN, ar: EMPTY },
  link: '/calendar',
  picture_url: '/api/v1/branding/asset/1/a.png',
  starts_on: null,
  ends_on: null,
  numbers: { shown: 0, opened: 0, dismissed: 0, later: 0 },
  ...more,
});
const SETTINGS = { news_hidden: false, may_hide_news: true, roles: [{ id: 3, name: 'Front desk' }], ready: [] as unknown[] };
const ok = (data: unknown) => ({ data: { data }, response: { status: 200 } });

function serve(list: unknown[], settings = SETTINGS) {
  mockApi.GET.mockImplementation(async (path: string) =>
    path === '/api/v1/splashes/settings' ? ok(settings) : ok(path === '/api/v1/splashes' ? list : list[0])
  );
}

async function open(page: React.ReactElement) {
  await act(async () => {
    render(page);
  });
}

beforeEach(() => {
  jest.clearAllMocks();
  mockTenant = 1;
});

describe('the list', () => {
  it('shows the state, who sees each one and the totals', async () => {
    serve([
      splash({ status: 'published', reach: 'roles', role_ids: [3], numbers: { shown: 184, opened: 61, dismissed: 97, later: 26 } }),
      splash({ id: 8, status: 'published', starts_on: '2999-01-04' }),
      splash({ id: 9, texts: { en: EMPTY, ar: EMPTY } }),
    ]);
    await open(<SplashScreensPage />);
    const rows = within(screen.getByRole('table')).getAllByRole('row').slice(1);
    expect(rows[0]).toHaveTextContent(/Spring courses.*Published.*Front desk.*184.*61/);
    expect(rows[1]).toHaveTextContent(/Starts/);
    expect(rows[2]).toHaveTextContent(/No heading yet.*Draft/);
  });

  it('makes a draft and opens it', async () => {
    serve([]);
    mockApi.POST.mockResolvedValue(ok(splash({ id: 12 })));
    await open(<SplashScreensPage />);
    await userEvent.click(screen.getByTestId('splash-new'));
    expect(mockPush).toHaveBeenCalledWith('/admin/settings/splash-screens/12');
  });

  it('starts from one a plugin brings', async () => {
    serve([], { ...SETTINGS, ready: [{ id: 'Exams/are-here', plugin: 'Exams', heading: { en: 'Exams are here', ar: 'الاختبارات وصلت' } }] });
    mockApi.POST.mockResolvedValue(ok(splash({ id: 12 })));
    await open(<SplashScreensPage />);
    await userEvent.click(screen.getByTestId('splash-new'));
    expect(mockApi.POST).not.toHaveBeenCalled();
    await userEvent.click(await screen.findByRole('menuitem', { name: /Exams are here/ }));
    expect(mockApi.POST).toHaveBeenCalledWith('/api/v1/splashes', { body: { start_from: 'Exams/are-here' } });
  });

  it('turns the operator’s news off, and only offers it when the plan has it', async () => {
    serve([], { ...SETTINGS, may_hide_news: false });
    await open(<SplashScreensPage />);
    expect(screen.getByTestId('splash-news')).toBeDisabled();
  });

  it('sends the choice about news', async () => {
    serve([]);
    mockApi.PUT.mockResolvedValue(ok({ ...SETTINGS, news_hidden: true }));
    await open(<SplashScreensPage />);
    await userEvent.click(screen.getByTestId('splash-news'));
    expect(mockApi.PUT).toHaveBeenCalledWith('/api/v1/splashes/settings', { body: { news_hidden: true } });
  });

  it('has no news switch in the operator’s own workspace', async () => {
    mockTenant = 0;
    serve([]);
    await open(<SplashScreensPage />);
    expect(screen.queryByTestId('splash-news')).not.toBeInTheDocument();
  });
});

describe('the editor', () => {
  it('saves only what changed, and shows it in the preview as it is typed', async () => {
    serve([splash()]);
    mockApi.PATCH.mockResolvedValue(ok(splash({ texts: { en: { ...EN, heading: 'Summer courses' }, ar: EMPTY } })));
    await open(<SplashScreenPage />);
    expect(screen.getByText('Only written in English. People who read Arabic will see it in English.')).toBeInTheDocument();

    const heading = screen.getByLabelText('Heading');
    await userEvent.clear(heading);
    await userEvent.type(heading, 'Summer courses');
    expect(within(screen.getByTestId('splash-preview')).getByText('Summer courses')).toBeInTheDocument();
    // The save bar has the one main button now.
    expect(screen.queryByTestId('splash-publish')).not.toBeInTheDocument();

    await userEvent.click(screen.getByRole('button', { name: 'Save changes' }));
    expect(mockApi.PATCH).toHaveBeenCalledWith('/api/v1/splashes/{id}', {
      params: { path: { id: 7 } },
      body: { texts: { en: { ...EN, heading: 'Summer courses' }, ar: EMPTY } },
    });
    await waitFor(() => expect(screen.getByTestId('splash-publish')).toBeInTheDocument());
  });

  it('says beside each field what publishing still needs, in the language that needs it', async () => {
    serve([splash({ picture_url: null })]);
    mockApi.POST.mockResolvedValue({
      error: { error: 'x', details: { fields: { 'texts.ar.body': 'x', picture: 'x' } } },
      response: { status: 422 },
    });
    await open(<SplashScreenPage />);
    await userEvent.click(screen.getByTestId('splash-publish'));
    const ask = await screen.findByRole('alertdialog');
    expect(ask).toHaveTextContent('Seen by: All staff.');
    await userEvent.click(within(ask).getByRole('button', { name: 'Publish' }));
    expect(await screen.findByText('Write this before publishing.')).toBeInTheDocument();
    expect(screen.getByText('Add a picture before publishing.')).toBeInTheDocument();
    expect(screen.getByLabelText('Text')).toHaveAttribute('dir', 'rtl');
  });

  it('keeps an ended one as it was and offers a copy', async () => {
    serve([splash({ status: 'ended', numbers: { shown: 184, opened: 61, dismissed: 97, later: 26 } })]);
    mockApi.POST.mockResolvedValue(ok(splash({ id: 13 })));
    await open(<SplashScreenPage />);
    expect(screen.getByLabelText('Heading')).toBeDisabled();
    expect(screen.getByText('184')).toBeInTheDocument();
    await userEvent.click(screen.getByRole('button', { name: 'Copy to a new draft' }));
    expect(mockPush).toHaveBeenCalledWith('/admin/settings/splash-screens/13');
  });
});
