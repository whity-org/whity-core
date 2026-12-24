/** @jest-environment jsdom */
/**
 * Settings › Compare looks (WHIT-1819): who takes part before the start, and
 * an honest result.
 */
import type { ReactNode } from 'react';
import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import LooksPage from '@/app/(protected)/admin/settings/looks/page';
import { LookResult, type Comparison, type Result } from '@/components/looks/look-result';
import { api } from '@/lib/api/client';
import { registerWebExtension } from '@/lib/plugin-web-extensions';
import { defineWebExtension } from '@whity/plugin-sdk/web';

jest.mock('@/lib/api/client', () => ({ api: { GET: jest.fn(), POST: jest.fn() } }));
jest.mock('@/lib/branding-context', () => ({ useRefreshBranding: () => jest.fn() }));
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast: jest.fn() }) }));
jest.mock('@/components/admin/admin-header', () => ({ AdminHeader: ({ title }: { title: ReactNode }) => <h1>{title}</h1> }));

const get = api.GET as unknown as jest.Mock;
const post = api.POST as unknown as jest.Mock;
const ok = (data: unknown) => ({ data: { data }, response: { ok: true, status: 200 } });
const SKINS = [
  { id: 'samples.bold', name: { en: 'Bold', ar: 'جريء' } },
  { id: 'samples.soft', name: { en: 'Soft', ar: 'هادئ' } },
];
const COMPARISON = {
  id: 1,
  looks: SKINS.map((skin) => ({ skin: skin.id, name: skin.name, share: 50 })),
  tenant_ids: null,
  starts_on: '2027-01-10',
  ends_on: '2027-02-09',
  status: 'running',
  chosen: null,
} as unknown as Comparison;
const look = (skin: string, more: object) => ({ skin, people: 40, tried: 35, kept: 20, answers: 9, not_now: 6, ease: 4.2, notes: null, errors: 1.5, jobs: [], ...more });
const RESULT = {
  people: 80,
  tried: 70,
  verdict: 'no_difference',
  more_kept: null,
  looks: [look('samples.bold', {}), look('samples.soft', { kept: 50 })],
} as unknown as Result;

beforeEach(() => {
  get.mockReset();
  post.mockReset();
  get.mockImplementation((path: string) => Promise.resolve(ok(path.endsWith('/themes') ? { skins: { items: SKINS } } : [])));
});

describe('before the start', () => {
  it('says who takes part and who does not, and starts without the ones taken out', async () => {
    post.mockImplementation((path: string) =>
      Promise.resolve(
        path.endsWith('/preview')
          ? ok({
              workspaces: 2,
              people: 14,
              in_several: 1,
              taking_part: [
                { id: 1, name: 'Example Bakery', people: 10 },
                { id: 2, name: 'Northwind', people: 5 },
              ],
              left_out: [{ id: 3, name: 'Learnco', own: ['theme', 'logo'], people: 4 }],
            })
          : ok(COMPARISON)
      )
    );
    render(<LooksPage />);
    expect(await screen.findByText(/Workspaces: 2\. People: 14\. 1 person is in more than one/)).toBeInTheDocument();
    expect(screen.getByText('Learnco').closest('li')).toHaveTextContent('Learnco: its own theme · its own logo');

    fireEvent.click(screen.getByRole('checkbox', { name: /Northwind/ }));
    await waitFor(() => expect(post).toHaveBeenLastCalledWith('/api/v1/look-comparisons/preview', { body: { tenant_ids: [1] } }));
    fireEvent.click(screen.getByRole('button', { name: 'Start the comparison' }));
    await waitFor(() => expect(post).toHaveBeenCalledWith('/api/v1/look-comparisons', expect.anything()));
    expect(post.mock.calls.at(-1)[1].body).toMatchObject({
      looks: [
        { skin: 'samples.bold', share: 50 },
        { skin: 'samples.soft', share: 50 },
      ],
      tenant_ids: [1],
    });
  });

  it('cannot start with nobody in it', async () => {
    post.mockResolvedValue(ok({ workspaces: 0, people: 0, in_several: 0, taking_part: [], left_out: [{ id: 1, name: 'Example Bakery', own: ['theme'], people: 10 }] }));
    render(<LooksPage />);
    expect(await screen.findByText('Nobody would take part, so this can’t start.')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Start the comparison' })).toBeDisabled();
  });
});

describe('the result', () => {
  it('names no winner without a clear difference, and shows how many never tried', () => {
    render(<LookResult comparison={COMPARISON} result={RESULT} />);
    expect(screen.getByTestId('look-verdict')).toHaveTextContent('No clear difference yet');
    expect(screen.getByRole('row', { name: /Never tried/ })).toHaveTextContent('Bold5Soft5');
    expect(screen.getByRole('row', { name: /Tried both/ })).toHaveTextContent(/20 \(29%\).*50 \(71%\)/);
  });

  it('names a job in plain words, never by its code', () => {
    registerWebExtension(defineWebExtension({ plugin: 'Learnco', screens: { 'learnco-home': () => null }, jobs: [{ id: 'write-question', label: { en: 'Write a question', ar: 'كتابة سؤال' } }] }));
    const job = (name: string) => ({ job: name, started: 20, finished: 10, seconds: 90 });
    const looks = RESULT.looks.map((one) => ({ ...one, jobs: [job('Learnco:write-question'), job('Gone:old-job')] }));
    render(<LookResult comparison={COMPARISON} result={{ ...RESULT, looks }} />);
    expect(screen.getByRole('row', { name: /Write a question/ })).toHaveTextContent('50% · 1.5 minutes');
    expect(screen.getByRole('row', { name: /Another job, in Gone/ })).toBeInTheDocument();
    expect(screen.queryByText(/write-question|old-job/)).toBeNull();
  });

  it('says it when too few people tried both, and hides small groups', () => {
    const few = { ...RESULT, tried: 12, verdict: 'too_few', more_kept: 'samples.soft', looks: [look('samples.bold', { kept: null, answers: null }), look('samples.soft', { notes: ['Clearer'] })] };
    render(<LookResult comparison={COMPARISON} result={few as unknown as Result} />);
    const verdict = screen.getByTestId('look-verdict');
    expect(verdict).toHaveTextContent('Too few people to tell');
    expect(within(verdict).getByText(/Most of those who tried both use “Soft” now/)).toBeInTheDocument();
    expect(screen.getByRole('row', { name: /Tried both/ })).toHaveTextContent('Under 5');
    expect(screen.getByText('Clearer')).toBeInTheDocument();
  });
});
