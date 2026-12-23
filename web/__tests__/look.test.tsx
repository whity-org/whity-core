import { act, render, renderHook, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { WhityHostProvider, useWhityJob, type WhityHost } from '@whity/plugin-sdk/web';
import { BrandingProvider, useRefreshBranding } from '@/lib/branding-context';
import { useLookSwitch } from '@/lib/look';
import { LOOK_COOKIE, parseLook } from '@/lib/look-cookie';
import { startJob } from '@/lib/look-jobs';
import { api } from '@/lib/api/client';

jest.mock('@/lib/api/client', () => ({ api: { GET: jest.fn(), POST: jest.fn() } }));
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast: jest.fn() }) }));

const get = api.GET as jest.Mock;
const post = api.POST as jest.Mock;

function answer(look?: object) {
  get.mockResolvedValue({ data: { data: { siteName: 'Fernlight', ...(look ? { look } : {}) } }, response: { ok: true } });
}

function Probe() {
  const look = useLookSwitch();
  const refresh = useRefreshBranding();
  return (
    <>
      <button onClick={() => void refresh()}>refresh</button>
      {look && <button onClick={() => void look.change()}>{look.label}</button>}
    </>
  );
}

const show = () =>
  render(
    <BrandingProvider initial={{ siteName: 'Fernlight', logoWideUrl: null, logoSquareUrl: null, faviconUrl: null, builtOnWhity: true }}>
      <Probe />
    </BrandingProvider>
  );

describe('the person’s look (WHIT-1819)', () => {
  beforeEach(() => {
    jest.clearAllMocks();
    post.mockResolvedValue({ response: { ok: true } });
    document.cookie = `${LOOK_COOKIE}=; Max-Age=0; Path=/`;
  });

  it('shows nothing and keeps nothing without a comparison', async () => {
    document.cookie = `${LOOK_COOKIE}=comet.old; Path=/`;
    answer();
    show();
    await userEvent.click(screen.getByText('refresh'));
    await waitFor(() => expect(document.cookie).not.toContain(LOOK_COOKIE));
    expect(screen.getAllByRole('button')).toHaveLength(1);
  });

  it('offers the other look, keeps it for the first paint, and offers the way back', async () => {
    answer({ shown: 'fernlight.bold', given: 'fernlight.bold' });
    show();
    await userEvent.click(screen.getByText('refresh'));
    const other = await screen.findByText('Try the other look');
    answer({ shown: 'fernlight.soft', given: 'fernlight.bold' });
    await userEvent.click(other);
    expect(post).toHaveBeenCalledWith('/api/v1/me/look', { body: { to: 'other' } });
    await userEvent.click(await screen.findByText('Go back to the first look'));
    expect(post).toHaveBeenLastCalledWith('/api/v1/me/look', { body: { to: 'first' } });
    expect(document.cookie).toContain(`${LOOK_COOKIE}=fernlight.soft`);
  });

  it('takes only a whole answer', () => {
    expect(parseLook({ shown: 'a.b' })).toBeNull();
    expect(parseLook('a.b')).toBeNull();
  });

  it('times a job only while looks are compared, and ends it once', async () => {
    startJob(false, 'Learnco:write-question').done();
    expect(post).not.toHaveBeenCalled();
    post.mockResolvedValue({ data: { data: { token: 'T' } }, response: { ok: true } });
    const job = startJob(true, 'Learnco:write-question');
    job.done();
    job.done();
    await waitFor(() => expect(post).toHaveBeenCalledTimes(2));
    expect(post.mock.calls.map(([, { body }]) => body)).toEqual([
      { event: 'start', job: 'Learnco:write-question' },
      { event: 'finish', token: 'T' },
    ]);
  });

  it('starts a job once for each record, and a failed save is still the same job', () => {
    const done = jest.fn();
    const job = jest.fn(() => ({ done }));
    const host = { job } as unknown as WhityHost;
    const { result, rerender } = renderHook(({ of }: { of: boolean | number }) => useWhityJob('mark-sheet', of), {
      initialProps: { of: false as boolean | number },
      wrapper: ({ children }) => <WhityHostProvider host={host}>{children}</WhityHostProvider>,
    });
    expect(job).not.toHaveBeenCalled();
    for (const started of [true, false, true]) rerender({ of: started });
    expect(job).toHaveBeenCalledTimes(1);
    act(() => result.current());
    act(() => result.current());
    expect(done).toHaveBeenCalledTimes(1);
    rerender({ of: 7 });
    rerender({ of: 8 });
    expect(job).toHaveBeenCalledTimes(3);
  });
});
