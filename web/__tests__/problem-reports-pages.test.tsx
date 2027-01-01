/** WHIT-2180: reading, answering and passing on problem reports. */
import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { OwnReport } from '@/components/problem-reports/own-report';
import { PassedOnList } from '@/components/problem-reports/passed-on';
import { ReportsList } from '@/components/problem-reports/reports-list';
import { TeamReport } from '@/components/problem-reports/team-report';

let held: string[] = [];
let tenant = 1;
const get = jest.fn();
const post = jest.fn();
const patch = jest.fn();
const del = jest.fn();
const push = jest.fn();
jest.mock('@/lib/api/client', () => ({
  api: {
    GET: (...given: unknown[]) => get(...given),
    POST: (...given: unknown[]) => post(...given),
    PATCH: (...given: unknown[]) => patch(...given),
    DELETE: (...given: unknown[]) => del(...given),
  },
}));
jest.mock('@/hooks/useCapabilities', () => ({ useCapabilities: () => ({ has: (slug: string) => held.includes(slug), loading: false }) }));
jest.mock('@/lib/auth-context', () => ({ useAuth: () => ({ user: { id: 7, tenant_id: tenant }, isLoading: false }) }));
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast: jest.fn() }) }));
jest.mock('@/lib/branding-context', () => ({ useHomePath: () => '/dashboard' }));
jest.mock('next/navigation', () => ({
  useRouter: () => ({ push, replace: push }),
  usePathname: () => '/admin/problem-reports',
  useSearchParams: () => new URLSearchParams(),
}));

const ok = (data: unknown, more: Record<string, unknown> = {}, status = 200) => Promise.resolve({ data: { data, ...more }, response: { ok: true, status } });
const facts = {
  page: '/sales/orders/[id]',
  doing: null,
  steps: [
    { at: '2026-12-30T07:58:00Z', kind: 'opened', label: '/f/[slug]', count: 1, status: null, reference: null },
    { at: '2026-12-30T07:59:00Z', kind: 'pressed', label: null, count: 3, status: null, reference: null },
    { at: '2026-12-30T07:59:30Z', kind: 'failed', label: null, count: 1, status: 500, reference: '7f3a-91c2' },
  ],
  language: 'en',
  browser: 'Safari 26',
  device: 'iPhone',
  screen: { width: 390, height: 844 },
  version: '0.2.43',
  sent_at: '2026-12-30T08:00:00Z',
};
const report = {
  ...facts,
  number: 1041,
  label: 'P-1041',
  status: 'new',
  words: 'The code never works.',
  picture: true,
  reporter: { kind: 'visitor', profile_id: null, name: null, email: 'orders@example-dairy.com' },
  closed_at: null,
  answers: [],
  can_answer: true,
  passed_on: null,
  goes_at: '2027-12-30T08:00:00Z',
};
const preview = (picture: boolean) => ({ ...facts, number: 1041, words: report.words, picture, passed_on: { workspace: 'Example Bakery', by: 'Amro Saleh', at: '2026-12-30T09:00:00Z' } });

beforeEach(() => {
  jest.clearAllMocks();
  held = ['problem_reports:manage'];
  tenant = 1;
});

describe('the list', () => {
  it('asks for nothing and says so when the person may not read reports', () => {
    held = [];
    render(<ReportsList />);
    expect(screen.getByText('You don’t have access to problem reports')).toBeInTheDocument();
    expect(get).not.toHaveBeenCalled();
  });

  it('names who, where and the state, and opens a report', async () => {
    get.mockReturnValue(ok([report], { counts: { new: 1, open: 1, closed: 14 }, page: 1, per_page: 25, total: 1 }));
    render(<ReportsList />);
    fireEvent.click(await screen.findByText('The code never works.'));
    expect(push).toHaveBeenCalledWith('/admin/problem-reports/1041');
    expect(screen.getByText('orders@example-dairy.com')).toBeInTheDocument();
    expect(screen.getByText('A page in Sales')).toBeInTheDocument();
    expect(screen.getByRole('tab', { name: /Closed/ })).toHaveTextContent('14');
  });
});

describe('one report', () => {
  const open = async (given: Record<string, unknown> = report) => {
    get.mockImplementation((path: string, options: { params: { query?: { picture: boolean } } }) => (path.endsWith('/passing-on') ? ok(preview(options.params.query?.picture === true)) : ok(given)));
    render(<TeamReport number={1041} />);
    await screen.findByRole('heading', { level: 1 });
  };

  it('puts the steps in words, and names the fault by its number only', async () => {
    await open();
    const steps = screen.getByTestId('report-steps');
    expect(steps).toHaveTextContent('Opened: Public form');
    expect(steps).toHaveTextContent('Pressed a button, 3 times');
    expect(steps).toHaveTextContent('This failed on Whity’s side · error 500 · 7f3a-91c2');
    expect(screen.getByTestId('report-fault')).toHaveTextContent('The people who run localhost can look up the fault with that number, without this person or the picture.');
  });

  it('sends an answer, and shows why one was refused', async () => {
    await open();
    fireEvent.click(screen.getByRole('button', { name: 'Send answer' }));
    expect(screen.getByRole('alert')).toHaveTextContent('Write something first.');
    fireEvent.change(screen.getByLabelText('Answer by email'), { target: { value: 'Use the newest email.' } });
    post.mockReturnValueOnce(Promise.resolve({ error: { error: 'Nobody can read it.', details: { code: 'no_way_to_answer' } }, response: { ok: false, status: 409 } }));
    fireEvent.click(screen.getByRole('button', { name: 'Send answer' }));
    await screen.findByText('This person left no email, so nobody can answer them.');
    expect(screen.getByLabelText('Answer by email')).toHaveValue('Use the newest email.');

    post.mockReturnValueOnce(ok({ ...report, answers: [{ id: 1, from_team: true, by: { profile_id: 7, name: 'Amro Saleh' }, body: 'Use the newest email.', at: '2026-12-30T09:00:00Z' }] }, { emailed: true }, 201));
    fireEvent.click(screen.getByRole('button', { name: 'Send answer' }));
    await screen.findByText('Amro Saleh');
    expect(post).toHaveBeenLastCalledWith('/api/v1/problem-reports/{number}/answers', { params: { path: { number: 1041 } }, body: { body: 'Use the newest email.' } });
    expect(screen.getByLabelText('Answer by email')).toHaveValue('');
  });

  it('shows what goes before it is passed on, and sends the choice that was shown', async () => {
    await open();
    fireEvent.click(screen.getByRole('button', { name: 'Send it to the people who run localhost' }));
    const dialog = await screen.findByTestId('pass-on-dialog');
    const shown = await within(dialog).findByTestId('pass-on-preview');
    expect(within(shown).getByTestId('report-picture')).toBeInTheDocument();
    expect(shown).toHaveTextContent('Example Bakery');
    expect(shown).not.toHaveTextContent('orders@example-dairy.com');
    expect(post).not.toHaveBeenCalled();

    fireEvent.click(within(dialog).getByRole('checkbox', { name: 'Send the picture too' }));
    await waitFor(() => expect(within(dialog).queryByTestId('report-picture')).toBeNull());
    expect(get).toHaveBeenLastCalledWith('/api/v1/problem-reports/{number}/passing-on', { params: { path: { number: 1041 }, query: { picture: false } } });

    post.mockReturnValue(ok({ ...report, passed_on: { by: { profile_id: 7, name: 'Amro Saleh' }, at: '2026-12-30T09:00:00Z', picture: false } }));
    await waitFor(() => expect(within(dialog).getByRole('button', { name: 'Send it' })).toBeEnabled());
    fireEvent.click(within(dialog).getByRole('button', { name: 'Send it' }));
    await waitFor(() => expect(screen.getByTestId('passed-on-by')).toHaveTextContent(/Amro Saleh · .+ · without a picture/));
    expect(post).toHaveBeenCalledWith('/api/v1/problem-reports/{number}/passing-on', { params: { path: { number: 1041 } }, body: { picture: false } });
  });

  it('changes the state', async () => {
    await open();
    patch.mockReturnValue(ok({ ...report, status: 'looking' }));
    fireEvent.click(screen.getByRole('radio', { name: 'Being looked at' }));
    await waitFor(() => expect(patch).toHaveBeenCalledWith('/api/v1/problem-reports/{number}', { params: { path: { number: 1041 } }, body: { status: 'looking' } }));
    await waitFor(() => expect(screen.getByRole('radio', { name: 'Being looked at' })).toBeChecked());
  });
});

describe('the platform administrators', () => {
  it('opens only in the system workspace, with its permission', () => {
    held = ['settings:manage', 'problem_reports:manage'];
    const { unmount } = render(<PassedOnList />);
    expect(screen.getByText(/You don’t have access/)).toBeInTheDocument();
    unmount();
    tenant = 0;
    held = ['problem_reports:manage'];
    render(<PassedOnList />);
    expect(screen.getByText(/You don’t have access/)).toBeInTheDocument();
    expect(get).not.toHaveBeenCalled();
  });
});

describe('a person’s own report', () => {
  const own = {
    number: 1042,
    label: 'P-1042',
    status: 'looking',
    words: 'I type the code but it says it is not right.',
    picture: false,
    answers: [{ id: 3, from_team: true, by: null, body: 'Try the next code.', at: '2026-12-30T09:00:00Z' }],
    sent_at: '2026-12-30T08:00:00Z',
    closed_at: null,
    passed_on_at: '2026-12-30T10:00:00Z',
    goes_at: '2027-12-30T08:00:00Z',
  };

  it('says that it was passed on, and to whom', async () => {
    get.mockReturnValue(ok(own));
    render(<OwnReport number={1042} />);
    expect(await screen.findByTestId('own-passed-on')).toHaveTextContent(/^Passed on to the people who run localhost · .+/);
    expect(screen.getByText('The people who run this workspace')).toBeInTheDocument();
  });

  it('closes it, and deletes it only after asking', async () => {
    get.mockReturnValue(ok(own));
    render(<OwnReport number={1042} />);
    post.mockReturnValue(ok({ ...own, status: 'closed' }));
    fireEvent.click(await screen.findByRole('button', { name: 'It works now' }));
    await waitFor(() => expect(screen.queryByRole('button', { name: 'It works now' })).toBeNull());

    fireEvent.click(screen.getByRole('button', { name: 'Delete it' }));
    expect(del).not.toHaveBeenCalled();
    del.mockReturnValue(Promise.resolve({ response: { ok: true, status: 204 } }));
    fireEvent.click(await screen.findByRole('button', { name: 'Delete report' }));
    await waitFor(() => expect(push).toHaveBeenCalledWith('/dashboard'));
  });
});
