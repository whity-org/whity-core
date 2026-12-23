/**
 * The splash after sign-in (WHIT-1803, docs/design/52-splash-screens.md): when
 * it opens, what each answer keeps, which language, and where the button leads.
 */
import React from 'react';
import { act, render, screen, waitFor } from '@testing-library/react';
import { userEvent } from '@testing-library/user-event';
import { SplashAfterSignIn } from '@/components/splash/splash-after-sign-in';
import { SplashCard, outsideHost, splashWords } from '@/components/splash/splash-card';
import { AfterSignInProvider } from '@/lib/after-sign-in';

jest.mock('@/lib/api/client', () => ({ api: { GET: jest.fn(), POST: jest.fn() } }));
jest.mock('next/navigation', () => ({ usePathname: () => '/dashboard', useRouter: () => ({ push: jest.fn(), prefetch: jest.fn() }) }));
jest.mock('@/lib/auth-context', () => ({ useAuth: () => ({ user: { tenant_id: 1 }, memberships: [] }) }));
jest.mock('@/lib/branding-context', () => ({ useHomePath: () => '/dashboard', useBranding: () => ({ siteName: 'Learnco' }) }));
// eslint-disable-next-line @typescript-eslint/no-require-imports
const mockApi = (require('@/lib/api/client') as { api: Record<'GET' | 'POST', jest.Mock> }).api;

const EN = { heading: 'Spring courses', body: 'Four new courses.', button: 'See the courses', alt: 'A teacher at a board' };
const AR = { heading: 'دورات الربيع', body: 'أربع دورات جديدة.', button: 'شاهد الدورات', alt: 'معلّم أمام اللوح' };
const SPLASH = { id: 7, from: 'workspace', texts: { en: EN, ar: AR }, link: '/calendar', picture_url: '/api/v1/branding/asset/1/a.png' };

const answers = () => mockApi.POST.mock.calls.filter(([path]) => path === '/api/v1/me/splash/{id}').map(([, options]) => options.body.answer);

async function signIn(splash: unknown, { turn = true, easy = false } = {}) {
  mockApi.POST.mockImplementation(async (path: string) => (path === '/api/v1/me/after-sign-in' ? { data: { data: { turn } } } : {}));
  mockApi.GET.mockImplementation(async () => {
    if (splash instanceof Error) throw splash;
    return { data: { data: splash } };
  });
  await act(async () => {
    render(
      <AfterSignInProvider>
        <SplashAfterSignIn easy={easy} />
      </AfterSignInProvider>
    );
  });
}

// jsdom loads no pictures: each test says what became of this one.
const decode = jest.fn();
beforeEach(() => {
  jest.clearAllMocks();
  decode.mockResolvedValue(undefined);
  HTMLImageElement.prototype.decode = decode;
});

describe('the splash after sign-in', () => {
  it('opens as a dialog named by its heading, and is kept as shown', async () => {
    await signIn(SPLASH);
    expect(await screen.findByRole('dialog', { name: 'Spring courses' })).toBeInTheDocument();
    expect(screen.getByRole('img', { name: 'A teacher at a board' })).toHaveAttribute('src', SPLASH.picture_url);
    expect(screen.getByText('From Learnco')).toBeInTheDocument();
    await waitFor(() => expect(answers()).toEqual(['shown']));
  });

  it.each([
    ['is broken', () => Promise.reject(new Error('broken'))],
    ['is late', () => new Promise(() => {})],
  ])('opens with the words alone when the picture %s', async (_name, picture) => {
    decode.mockImplementation(picture);
    await signIn(SPLASH);
    expect(await screen.findByRole('dialog', { name: 'Spring courses' }, { timeout: 2900 })).toBeInTheDocument();
    expect(screen.queryByRole('img')).not.toBeInTheDocument();
  });

  it.each([
    ['Dismiss', 'dismissed'],
    ['Show me later', 'later'],
    ['See the courses', 'opened'],
  ])('%s closes it and is kept as %s', async (name, answer) => {
    await signIn(SPLASH);
    await userEvent.click(await screen.findByText(name));
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
    await waitFor(() => expect(answers()).toEqual(['shown', answer]));
  });

  it('takes Escape as later, and a key pressed as it opens answers nothing', async () => {
    await signIn(SPLASH);
    expect(await screen.findByRole('dialog')).toHaveFocus();
    await userEvent.keyboard('{Enter} ');
    expect(screen.getByRole('dialog')).toBeInTheDocument();
    await userEvent.keyboard('{Escape}');
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
    await waitFor(() => expect(answers()).toEqual(['shown', 'later']));
  });

  it.each([
    ['none is waiting', null, true],
    ['the call fails', new Error('offline'), true],
    ['this sign-in had its turn', SPLASH, false],
  ])('stays away when %s', async (_name, splash, turn) => {
    await signIn(splash, { turn });
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
    expect(answers()).toEqual([]);
  });

  it('has one button and Not now in easy mode', async () => {
    await signIn(SPLASH, { easy: true });
    expect(await screen.findByRole('link', { name: 'See the courses' })).toBeInTheDocument();
    expect(screen.getAllByRole('button').map((b) => b.textContent)).toEqual(['Not now']);
    await userEvent.click(screen.getByRole('button', { name: 'Not now' }));
    await waitFor(() => expect(answers()).toEqual(['shown', 'not_now']));
  });

  it.each([
    ['Show me later', false],
    ['Not now', true],
  ])('asks whether a required notice was read, beside %s, and never offers Dismiss', async (later, easy) => {
    await signIn({ ...SPLASH, from: 'operator', required: true }, { easy });
    await screen.findByRole('dialog');
    expect(screen.getAllByRole('button').map((b) => b.textContent).sort()).toEqual(['I’ve read it', later].sort());
    await userEvent.click(screen.getByRole('button', { name: 'I’ve read it' }));
    await waitFor(() => expect(answers()).toEqual(['shown', 'dismissed']));
  });
});

describe('the card', () => {
  it('says where an outside link leads and opens it in a new tab', () => {
    render(<SplashCard texts={{ en: EN }} from="Whity" link="https://learnco.example/spring" pictureUrl={null} />);
    const link = screen.getByRole('link', { name: 'See the courses' });
    expect(link).toHaveAttribute('target', '_blank');
    expect(link).toHaveAttribute('rel', 'noopener noreferrer');
    expect(screen.getByText(/learnco\.example/)).toBeInTheDocument();
  });

  it('shows the language there is, written in its own direction', () => {
    render(<SplashCard texts={{ ar: AR }} from="Whity" link="/calendar" pictureUrl={null} />);
    expect(screen.getByRole('heading', { name: 'دورات الربيع' })).toHaveAttribute('dir', 'rtl');
    expect(splashWords({ en: EN, ar: AR }, 'ar').language).toBe('ar');
    expect(splashWords({ en: { ...EN, heading: '' }, ar: AR }, 'en').language).toBe('ar');
    expect([outsideHost('/calendar'), outsideHost('https://a.example/b')]).toEqual([null, 'a.example']);
  });
});
