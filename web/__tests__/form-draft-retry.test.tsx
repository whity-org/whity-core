/**
 * A draft that could not be saved is tried again by itself (WHIT-1958): the site may be
 * away for a minute while it is updated. Invented answers.
 */

import { act, renderHook } from '@testing-library/react';
import { DRAFT_RETRY_DELAYS_MS, DRAFT_SAVE_DELAY_MS, DraftUnreadError, useFormDraft } from '@/components/forms/use-form-draft';

const put = jest.fn();
const get = jest.fn();
const remove = jest.fn();
jest.mock('@/lib/api/client', () => ({ api: { PUT: (...args: unknown[]) => put(...args), GET: (...args: unknown[]) => get(...args), DELETE: (...args: unknown[]) => remove(...args) } }));

const answer = (status: number) => ({ response: { ok: status < 400, status } });
const wait = (ms: number) => act(async () => void (await jest.advanceTimersByTimeAsync(ms)));
const sent = () => put.mock.calls.map(([, options]) => (options as { body: { data: unknown } }).body.data);

beforeEach(() => {
  jest.useFakeTimers();
  put.mockReset();
  get.mockReset();
  remove.mockReset().mockResolvedValue(answer(200));
});
afterEach(() => jest.useRealTimers());

it('keeps trying, waiting longer each time, until it is saved', async () => {
  put.mockResolvedValueOnce(answer(503)).mockRejectedValueOnce(new TypeError('offline')).mockResolvedValue(answer(200));
  const { result } = renderHook(() => useFormDraft('7'));

  act(() => result.current.schedule({ supplier: 'Example Mill' }, 0));
  await wait(DRAFT_SAVE_DELAY_MS);
  expect(result.current).toMatchObject({ failed: true, retrying: true });

  await wait(DRAFT_RETRY_DELAYS_MS[0]);
  expect(put).toHaveBeenCalledTimes(2);
  await wait(DRAFT_RETRY_DELAYS_MS[1] - 1);
  expect(put).toHaveBeenCalledTimes(2);
  await wait(1);

  expect(sent()).toEqual(Array(3).fill({ supplier: 'Example Mill' }));
  expect(result.current).toMatchObject({ failed: false, retrying: false });
  expect(result.current.savedAt).not.toBeNull();
  await wait(600_000);
  expect(put).toHaveBeenCalledTimes(3);
});

it('sends what they changed since, never the older answers after it', async () => {
  put.mockResolvedValueOnce(answer(503)).mockResolvedValue(answer(200));
  const { result } = renderHook(() => useFormDraft('7'));

  act(() => result.current.schedule({ supplier: 'Example' }, 0));
  await wait(DRAFT_SAVE_DELAY_MS);
  act(() => result.current.schedule({ supplier: 'Example Mill' }, 0));
  await wait(600_000);

  expect(sent()).toEqual([{ supplier: 'Example' }, { supplier: 'Example Mill' }]);
});

it('does not repeat what the server refused', async () => {
  put.mockResolvedValue(answer(422));
  const { result } = renderHook(() => useFormDraft('7'));

  act(() => result.current.schedule({ supplier: 'Example Mill' }, 0));
  await wait(600_000);

  expect(put).toHaveBeenCalledTimes(1);
  expect(result.current).toMatchObject({ failed: true, retrying: false });
});

it('uses the saved version for the next draft write on this open page', async () => {
  const firstVersion = 'a'.repeat(32);
  const nextVersion = 'b'.repeat(32);
  get.mockResolvedValue({
    ...answer(200),
    data: { data: { data: { supplier: 'Earlier' }, version: firstVersion } },
  });
  put
    .mockResolvedValueOnce({ ...answer(200), data: { data: { version: nextVersion } } })
    .mockResolvedValue(answer(200));
  const { result } = renderHook(() => useFormDraft('7'));

  await expect(result.current.load()).resolves.toMatchObject({ answers: { supplier: 'Earlier' } });
  act(() => result.current.schedule({ supplier: 'First edit' }, 0));
  await wait(DRAFT_SAVE_DELAY_MS);
  act(() => result.current.schedule({ supplier: 'Second edit' }, 0));
  await wait(DRAFT_SAVE_DELAY_MS);

  const firstBody = (put.mock.calls[0]?.[1] as { body: { page: string; seen: string } }).body;
  const secondBody = (put.mock.calls[1]?.[1] as { body: { page: string; seen: string } }).body;
  expect(firstBody).toMatchObject({ page: expect.any(String), seen: firstVersion });
  expect(secondBody).toMatchObject({ page: firstBody.page, seen: nextVersion });
});

it('pauses a normal draft when another open page has saved', async () => {
  get.mockResolvedValue({
    ...answer(200),
    data: { data: { data: { supplier: 'Earlier' }, version: 'a'.repeat(32) } },
  });
  put.mockResolvedValue({
    response: { ok: false, status: 409 },
    error: { details: { reason: 'changed_elsewhere' } },
  });
  const { result } = renderHook(() => useFormDraft('7'));

  await result.current.load();
  act(() => result.current.schedule({ supplier: 'Mine' }, 0));
  await wait(DRAFT_SAVE_DELAY_MS);

  expect(result.current.behind).toBe('changed_elsewhere');
  expect(put).toHaveBeenCalledTimes(1);
});

it('stops once the page is left, or the form is started over', async () => {
  put.mockResolvedValue(answer(503));
  const { result, unmount } = renderHook(() => useFormDraft('7'));

  act(() => result.current.schedule({ supplier: 'Example Mill' }, 0));
  await wait(DRAFT_SAVE_DELAY_MS);
  await act(async () => void (await result.current.discard()));
  await wait(600_000);
  expect(put).toHaveBeenCalledTimes(1);

  act(() => result.current.schedule({ supplier: 'Example Mill' }, 0));
  unmount();
  await wait(600_000);
  expect(put).toHaveBeenCalledTimes(2);
});

it.each([
  ['the server is away', () => get.mockResolvedValueOnce(answer(503))],
  ['the connection drops', () => get.mockRejectedValueOnce(new TypeError('offline'))],
])('saves nothing over a draft it could not read: %s', async (_name, fail) => {
  fail();
  get.mockResolvedValue({ ...answer(200), data: { data: null } });
  put.mockResolvedValue(answer(200));
  const { result, unmount } = renderHook(() => useFormDraft('7'));

  await expect(result.current.load()).rejects.toBeInstanceOf(DraftUnreadError);
  act(() => result.current.schedule({ supplier: 'E' }, 0));
  await wait(600_000);
  expect(put).not.toHaveBeenCalled();

  await expect(result.current.load()).resolves.toBeNull();
  act(() => result.current.schedule({ supplier: 'Example Mill' }, 0));
  await wait(DRAFT_SAVE_DELAY_MS);
  expect(sent()).toEqual([{ supplier: 'Example Mill' }]);
  unmount();
});
