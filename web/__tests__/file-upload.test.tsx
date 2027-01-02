/** Sending a file (WHIT-2078): what goes with it, what each answer means, and the pass on a page with a bot check. */

import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { act, renderHook } from '@testing-library/react';
import { useUploadPass } from '@/components/files/use-upload-pass';
import { alsoReplaced, earlierAnswers, fromEarlier, replacedIn, withEarlier, withFile } from '@/lib/files/answer';
import { PUBLIC_RULES, SIGNED_IN_RULES } from '@/lib/files/check-file';
import { problemOf, sendFile, STALLED_MS, storedIn, type Answered } from '@/lib/files/upload';
import { refreshSession } from '@/lib/session-refresh';
import { forgetSteps, lastSteps } from '@/lib/problem-reports/steps';

jest.mock('@/lib/session-refresh', () => ({ refreshSession: jest.fn(async () => 'renewed') }));

const answer = (status: number, body: unknown = null, headers: Record<string, string> = {}): Answered => ({ status, body, header: (name) => headers[name] ?? null });
const file = new File(['%PDF-1.7'], 'Salary of Sam.pdf', { type: 'application/pdf' });

/** Just enough of a request: it ends as the test says. */
class FakeRequest {
  static made: FakeRequest[] = [];
  static ends: Array<'lost' | { status: number; body?: string }> = [];
  upload: { onprogress?: (event: object) => void; onload?: () => void } = {};
  headers: Record<string, string> = {};
  url = '';
  status = 0;
  responseText = '';
  withCredentials = false;
  onload?: () => void;
  onerror?: () => void;
  onabort?: () => void;
  constructor() {
    FakeRequest.made.push(this);
  }
  open(_method: string, url: string) {
    this.url = url;
  }
  setRequestHeader(name: string, value: string) {
    this.headers[name] = value;
  }
  getResponseHeader() {
    return null;
  }
  abort() {
    this.onabort?.();
  }
  send() {
    const end = FakeRequest.ends.shift();
    if (end === undefined) return;
    this.upload.onprogress?.({ lengthComputable: true, loaded: 5, total: 10 });
    if (end === 'lost') this.onerror?.();
    else {
      this.status = end.status;
      this.responseText = end.body ?? '';
      this.onload?.();
    }
  }
}

const real = global.XMLHttpRequest;
beforeEach(() => {
  FakeRequest.made = [];
  FakeRequest.ends = [];
  global.XMLHttpRequest = FakeRequest as unknown as typeof XMLHttpRequest;
  forgetSteps();
});
afterEach(() => {
  global.XMLHttpRequest = real;
});

it('sends the cookie, the header against forged requests and the id, and says how far it is', async () => {
  FakeRequest.ends = [{ status: 201, body: '{"data":{"reference":"ref/1"}}' }];
  const shares: number[] = [];
  const got = await sendFile('/api/v1/forms/7/uploads', file, { id: 'a'.repeat(32), onProgress: (share) => shares.push(share) });
  expect(storedIn(got, () => '')).toEqual({ reference: 'ref/1' });
  expect(FakeRequest.made[0]).toMatchObject({ withCredentials: true, headers: { 'X-Requested-With': 'XMLHttpRequest', 'X-Upload-Id': 'a'.repeat(32) } });
  expect(shares).toEqual([0.5]);
  // No name of a file in an address.
  expect(FakeRequest.made[0]!.url).toBe('/api/v1/forms/7/uploads');
});

it('a session that ran out is renewed once, and the file goes again', async () => {
  FakeRequest.ends = [{ status: 401 }, { status: 201, body: '{"data":{"reference":"ref/1"}}' }];
  expect((await sendFile('/x', file)).status).toBe(201);
  expect(refreshSession).toHaveBeenCalledTimes(1);
});

it('notes a failure for a problem report without the name of the file', async () => {
  FakeRequest.ends = ['lost', { status: 422, body: '{}' }];
  await expect(sendFile('/x', file)).rejects.toMatchObject({ why: 'unanswered' });
  await sendFile('/x', file);
  expect(lastSteps().map(({ kind, status }) => [kind, status])).toEqual([['failed', null], ['failed', 422]]);
  expect(JSON.stringify(lastSteps())).not.toContain('Salary');
});

it('can be stopped, before and during', async () => {
  const stop = new AbortController();
  const sending = sendFile('/x', file, { signal: stop.signal });
  stop.abort();
  await expect(sending).rejects.toMatchObject({ why: 'cancelled' });
  await expect(sendFile('/x', file, { signal: stop.signal })).rejects.toMatchObject({ why: 'cancelled' });
  expect(FakeRequest.made).toHaveLength(1);
});

describe('a line that hangs without a word', () => {
  beforeEach(() => void jest.useFakeTimers());
  afterEach(() => void jest.useRealTimers());

  const start = () => {
    const ended = jest.fn();
    sendFile('/x', file).then(ended, (problem: { why: string }) => ended(problem.why));
    const request = FakeRequest.made.at(-1)!;
    const moved = (loaded: number) => request.upload.onprogress?.({ lengthComputable: true, loaded, total: 10 });
    return { ended, request, moved, wait: (ms: number) => jest.advanceTimersByTimeAsync(ms) };
  };

  it('is given up when nothing has moved for a minute, and not before', async () => {
    const { ended, request, moved, wait } = start();
    const abort = jest.spyOn(request, 'abort');
    await wait(STALLED_MS - 1);
    moved(3);
    await wait(STALLED_MS - 1);
    // Said again, but no further: that is not moving.
    moved(3);
    expect(ended).not.toHaveBeenCalled();
    await wait(1);
    expect(ended).toHaveBeenCalledWith('unanswered');
    expect(abort).toHaveBeenCalled();
  });

  it('the same when everything has gone and no answer comes', async () => {
    const { ended, request, moved, wait } = start();
    await wait(STALLED_MS - 1);
    moved(10);
    request.upload.onload?.();
    await wait(STALLED_MS - 1);
    expect(ended).not.toHaveBeenCalled();
    await wait(1);
    expect(ended).toHaveBeenCalledWith('unanswered');
  });
});

it('tells a file that is not taken from one that can go again', () => {
  expect(problemOf(answer(422), () => 'Too large.')).toMatchObject({ why: 'refused', message: 'Too large.' });
  expect(problemOf(answer(503), () => '')).toMatchObject({ why: 'lost' });
  expect(problemOf(answer(401), () => '')).toMatchObject({ why: 'lost' });
  expect(problemOf(answer(429, { details: { retry_after: 120 } }), () => '')).toMatchObject({ why: 'limited', retryAfter: 120 });
  expect(problemOf(answer(429, null, { 'Retry-After': '30' }), () => '')).toMatchObject({ why: 'limited', retryAfter: 30 });
  expect(problemOf(answer(429), () => '')).toMatchObject({ why: 'limited', retryAfter: 60 });
});

it('takes the sizes the server takes', () => {
  const php = readFileSync(join(__dirname, '../../src/Core/Form/FormUploadPolicy.php'), 'utf8');
  expect(php).toContain(`const MAX_BYTES = ${SIGNED_IN_RULES.maxBytes / 1024 / 1024} * 1024 * 1024;`);
  expect(php).toContain(`const PUBLIC_MAX_BYTES = ${PUBLIC_RULES.maxBytes / 1024 / 1024} * 1024 * 1024;`);
});

describe('on a page with a bot check', () => {
  it('the first file goes with the token, the others wait and go with the pass', async () => {
    const spent = jest.fn();
    const { result } = renderHook(() => useUploadPass('token-1', spent));
    const seen: Array<Record<string, string>> = [];
    let finish: (got: Answered) => void = () => undefined;
    const run = (headers: Record<string, string>) => {
      seen.push(headers);
      return seen.length === 1 ? new Promise<Answered>((resolve) => (finish = resolve)) : Promise.resolve(answer(201));
    };
    const first = result.current.send(run);
    const second = result.current.send(run);
    await act(async () => undefined);
    expect(seen).toEqual([{ 'X-Bot-Token': 'token-1' }]);
    finish(answer(201, null, { 'X-Upload-Pass': 'a-pass' }));
    await first;
    await second;
    expect(seen[1]).toEqual({ 'X-Upload-Pass': 'a-pass' });
    expect(spent).toHaveBeenCalledTimes(1);
  });

  it('a pass that is over is asked for again with a new token', async () => {
    const { result, rerender } = renderHook(({ token }) => useUploadPass(token, () => undefined), { initialProps: { token: 'token-1' } });
    const seen: string[] = [];
    const answers = [answer(201, null, { 'X-Upload-Pass': 'old' }), answer(422, { details: { bot_token: 'failed' } }), answer(201, null, { 'X-Upload-Pass': 'new' })];
    const run = async (headers: Record<string, string>) => {
      seen.push(Object.values(headers)[0]!);
      return answers.shift()!;
    };
    await result.current.send(run);
    rerender({ token: 'token-2' });
    expect((await result.current.send(run)).status).toBe(201);
    expect(seen).toEqual(['token-1', 'old', 'token-2']);
  });
});

describe('the files of a submission that came back', () => {
  const one = () => 1;
  const five = () => 5;
  const files = [1, 2].map((id) => ({ id, field_key: 'papers', filename: `${id}.pdf`, byte_size: 1 }));
  const earlier = earlierAnswers(files, five);

  it('untouched ones are said as always, and a change says what stays and what is new', () => {
    expect(earlier).toEqual({ papers: ['keep:1', 'keep:2'] });
    expect(withEarlier({ papers: ['keep:1', 'keep:2'], other: 'x' }, earlier)).toEqual({ papers: true, other: 'x' });
    expect(withEarlier({ papers: true as const }, earlier)).toEqual({ papers: true });
    expect(withEarlier({ papers: ['keep:2', 'ref/new'] }, earlier)).toEqual({ papers: { files: [{ keep: 2 }, 'ref/new'] } });
    expect(withEarlier({ papers: [] }, earlier)).toEqual({ papers: { files: [] } });
    // Nothing was there, so a new file is an answer like any other.
    expect(withEarlier({ papers: ['ref/new'] }, {})).toEqual({ papers: ['ref/new'] });
  });

  it('changes that were saved come back the same way, and older ones take nothing away', () => {
    expect(fromEarlier({ papers: { files: [{ keep: 2 }, 'ref/new'] } }, earlier, five)).toEqual({ papers: ['keep:2', 'ref/new'] });
    expect(fromEarlier({ papers: { files: [] } }, earlier, five)).toEqual({ papers: [] });
    for (const before of [true, '', []]) expect(fromEarlier({ papers: before }, earlier, five)).toEqual({ papers: ['keep:1', 'keep:2'] });
    expect(fromEarlier({ papers: 'ref/new' }, { papers: 'keep:1' }, one)).toEqual({ papers: 'ref/new' });
  });

  it('says which sent file a new one took the place of, only where that is so (WHIT-2337)', () => {
    const once = alsoReplaced({}, 'keep:1', 'ref/b');
    // Replaced again before it was sent: still the file that was sent.
    const twice = alsoReplaced(once, 'ref/b', 'ref/c');
    expect(withEarlier({ papers: ['ref/c', 'keep:2'] }, earlier, twice)).toEqual({ papers: { files: [{ file: 'ref/c', replaces: 1 }, { keep: 2 }] } });
    // Put back, or used under another question: just a new file.
    expect(withEarlier({ papers: ['keep:1', 'ref/c', 'keep:2'] }, earlier, twice)).toEqual({ papers: { files: [{ keep: 1 }, 'ref/c', { keep: 2 }] } });
    expect(withEarlier({ letter: ['ref/c'] }, { ...earlier, letter: ['keep:9'] }, twice)).toEqual({ letter: { files: ['ref/c'] } });
    // A file that was never sent, and one nothing more is known of.
    expect(alsoReplaced({}, 'ref/a', 'ref/b')).toEqual({});
    expect(alsoReplaced({}, 'kept', 'ref/b')).toEqual({});

    const saved = { papers: { files: [{ file: 'ref/c', replaces: 1 }, { keep: 2 }, 'ref/new'] }, other: 'x', none: null };
    expect(fromEarlier(saved, earlier, five)).toMatchObject({ papers: ['ref/c', 'keep:2', 'ref/new'] });
    expect(replacedIn(saved)).toEqual({ 'ref/c': 1 });
  });

  it('a new file takes the place of the one it replaces, or joins at the end when that one has gone', () => {
    expect(withFile(['keep:1', 'keep:2'], 'ref/new', 5, 'keep:1')).toEqual(['ref/new', 'keep:2']);
    expect(withFile(['keep:2'], 'ref/new', 5, 'keep:1')).toEqual(['keep:2', 'ref/new']);
    expect(withFile(true, 'ref/new', 1)).toBe('ref/new');
  });
});
