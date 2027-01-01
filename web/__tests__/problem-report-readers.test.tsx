/**
 * WHIT-2180: a person is told who reads their report. On an address several
 * workspaces share, that is the workspace the page belongs to, never the
 * installation, and nobody by name where the page doesn't say.
 */
import type { ReactNode } from 'react';
import { fireEvent, render, screen, within } from '@testing-library/react';
import { PublicShell } from '@/components/auth/public-shell';
import { ReportAtFoot, ReportBeside, ReportOffer } from '@/components/problem-reports/report-problem';
import { BrandingProvider, type WorkspaceBrand } from '@/lib/branding-context';
import { PageWorkspaceProvider } from '@/lib/problem-reports/page-workspace';
import type { Branding } from '@/lib/branding';

const send = jest.fn();
const drawPage = jest.fn();
let pathname = '/';
let user: { id: number; tenant_id: number; email: string; display_name: string } | null = null;
jest.mock('@/lib/api/client', () => ({ apiFetch: (...given: unknown[]) => send(...given), api: { GET: jest.fn() } }));
jest.mock('next/navigation', () => ({ usePathname: () => pathname, useRouter: () => ({ push: jest.fn() }) }));
jest.mock('@whity/features/i18n', () => ({ ...jest.requireActual('@whity/features/i18n'), LanguageSwitcher: () => null }));
jest.mock('next/dynamic', () => () => jest.requireActual('@/components/problem-reports/report-dialog').ReportDialog);
jest.mock('@/lib/auth-context', () => ({ useAuth: () => ({ user, memberships: user === null ? [] : [{ tenant_id: 1, tenant_name: 'Example Bakery', role: 'member' }], isLoading: false }) }));
jest.mock('@/lib/theme-mode-context', () => ({ useThemeMode: () => ({ resolved: 'light' }) }));
jest.mock('@/lib/problem-reports/picture', () => ({ ...jest.requireActual('@/lib/problem-reports/picture'), drawPage: (given: unknown) => drawPage(given) }));

const shared = { siteName: 'Example Platform', logoWideUrl: null, logoSquareUrl: null, faviconUrl: null, builtOnWhity: true, workspaceSite: false, workspaceSiteName: null } as Branding;
const brand = (name: string): WorkspaceBrand => ({ name, logo_wide_url: null, logo_square_url: null });
const on = (address: Branding, page: ReactNode) => render(<BrandingProvider initial={address}>{page}</BrandingProvider>);

async function goesTo(): Promise<string> {
  fireEvent.click(screen.getAllByTestId('report-problem')[0]!);
  const dialog = await screen.findByTestId('report-dialog');
  return (await within(dialog).findByText(/^Goes to /)).textContent!;
}
const named = (name: string) => `Goes to the people who run ${name}. Nothing is sent until you press Send.`;
const NOBODY = named('this page');

beforeEach(() => {
  send.mockReset();
  drawPage.mockReset().mockReturnValue(null);
  pathname = '/';
  user = null;
});

it.each([
  '/verify/abc123',
  '/booking/offer/abc123',
  '/booking/abc123',
  '/quote/abc123',
  '/proposal/abc123',
  '/proposal-scope/abc123',
  '/proposal-questions/abc123',
  '/book/example-dairy',
  '/menu/example-dairy',
  '/chat/example-dairy',
  '/join/example-dairy',
  '/@example-dairy',
])('%s names the workspace whose brand came with the page', async (address) => {
  pathname = address;
  // Somebody signed in elsewhere is still on that workspace's page.
  user = { id: 7, tenant_id: 1, email: 'sami@example-bakery.com', display_name: 'Sami Mansour' };
  on(shared, <PublicShell brand={brand('Example Dairy')}>A page</PublicShell>);
  expect(await goesTo()).toBe(named('Example Dairy'));
});

it('a form on a shared address names its own workspace, and two never mix', async () => {
  for (const [slug, name] of [['one', 'Example Bakery'], ['two', 'Example Dairy']] as const) {
    pathname = `/f/${slug}`;
    const { unmount } = on(shared, <PageWorkspaceProvider name={name}><ReportAtFoot known /></PageWorkspaceProvider>);
    expect(await goesTo()).toBe(named(name));
    // The picture leaves this workspace's name readable, and the address's own.
    expect(drawPage.mock.lastCall![0].names).toEqual([name, 'Example Platform']);
    send.mockReturnValueOnce(Promise.resolve({ status: 201, json: () => Promise.resolve({ data: { number: 1 } }) }));
    fireEvent.click(screen.getByRole('button', { name: 'Send' }));
    expect(await screen.findByText(`Thank you. The people who run ${name} have it now.`)).toBeInTheDocument();
    expect(send.mock.lastCall![0]).toBe(`/api/v1/public/problem-reports/form/${slug}`);
    unmount();
  }
});

it('names nobody where the page does not say whose it is', async () => {
  pathname = '/f/one';
  const { rerender } = on(shared, <><ReportAtFoot known /><ReportOffer message={null} /></>);
  expect(await goesTo()).toBe(NOBODY);
  expect(drawPage.mock.lastCall![0].names).toEqual(['Example Platform']);
  send.mockReturnValueOnce(Promise.resolve({ status: 201, json: () => Promise.resolve({ data: { number: 1 } }) }));
  fireEvent.click(screen.getByRole('button', { name: 'Send' }));
  expect(await screen.findByText('Thank you. The people who run this page have it now.')).toBeInTheDocument();
  for (const message of ['Wrong code.', null, 'Wrong code.']) {
    rerender(<BrandingProvider initial={shared}><ReportAtFoot known /><ReportOffer message={message} /></BrandingProvider>);
  }
  expect(screen.getByTestId('report-offer')).toHaveTextContent('Still not working? Tell the people who run this page.');
});

it('a page that failed stands outside everything that knew its workspace', async () => {
  pathname = '/book/example-dairy';
  on(shared, <ReportBeside />);
  expect(await goesTo()).toBe(NOBODY);
});

it('the offer beside a refusal names the workspace too', () => {
  pathname = '/f/one';
  const page = (message: string | null) => <BrandingProvider initial={shared}><PageWorkspaceProvider name="Example Dairy"><ReportOffer message={message} /></PageWorkspaceProvider></BrandingProvider>;
  const { rerender } = render(page('Wrong code.'));
  rerender(page(null));
  rerender(page('Wrong code.'));
  expect(screen.getByTestId('report-offer')).toHaveTextContent('Still not working? Tell the people who run Example Dairy.');
});

it('the sign-in page of a workspace’s own site names that workspace, not what the page is branded with', async () => {
  pathname = '/login';
  const { unmount } = on({ ...shared, workspaceSite: true, workspaceSiteName: 'Example Dairy' }, <ReportAtFoot known={false} />);
  expect(await goesTo()).toBe(named('Example Dairy'));
  unmount();
  on({ ...shared, workspaceSite: true }, <ReportAtFoot known={false} />);
  expect(await goesTo()).toBe(NOBODY);
});
