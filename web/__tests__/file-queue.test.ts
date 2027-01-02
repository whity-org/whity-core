/** The files of a page on a bad line (WHIT-2078), with a clock that is moved by hand. */

import { PUBLIC_RULES } from '@/lib/files/check-file';
import { FileQueue, LOOK_AGAIN_MS, NO_ANSWER_MS, TRY_AGAIN_MS } from '@/lib/files/file-queue';
import { UploadProblem } from '@/lib/files/upload';

const pdf = (name: string) => new File(['%PDF-1.7'], name, { type: 'application/pdf' });
const stored = (file: File) => ({ reference: `ref/${file.name}`, filename: file.name, byte_size: file.size });
const wait = (ms: number) => jest.advanceTimersByTimeAsync(ms);

let line = true;
let tried: string[] = [];
let arrived: string[] = [];
let send: jest.Mock;
let reachable: jest.Mock;
let queue: FileQueue;
let stop: () => void;
const states = () => Object.fromEntries(queue.snapshot().files.map((one) => [one.file.name, one.state]));
const add = (...names: string[]) => queue.add(names.map(pdf), { slot: 'papers', max: 10, rules: PUBLIC_RULES, held: () => [] });
const timesOf = (name: string) => tried.filter((one) => one === name).length;

beforeEach(() => {
  line = true;
  [tried, arrived] = [[], []];
  reachable = jest.fn(async () => line);
  send = jest.fn(async (file: File) => {
    tried.push(file.name);
    if (!line) throw new UploadProblem('unanswered');
    return stored(file);
  });
  global.URL.createObjectURL ??= () => 'blob:x';
  global.URL.revokeObjectURL ??= () => undefined;
  queue = new FileQueue(reachable);
  queue.use(send, (_slot, reference) => arrived.push(reference));
  stop = queue.start();
  jest.useFakeTimers({ doNotFake: ['setImmediate', 'queueMicrotask', 'nextTick'] });
});
afterEach(() => {
  stop();
  jest.useRealTimers();
});

it('with no line every file waits, it looks again after growing pauses, and all go on by themselves', async () => {
  line = false;
  await add('a.pdf', 'b.pdf', 'c.pdf');
  await wait(0);
  expect(queue.snapshot().offline).toBe(true);
  expect(states()).toEqual({ 'a.pdf': 'held', 'b.pdf': 'held', 'c.pdf': 'held' });
  const sofar = tried.length;
  const looked = reachable.mock.calls.length;
  await wait(LOOK_AGAIN_MS[0]! + LOOK_AGAIN_MS[1]! + LOOK_AGAIN_MS[2]!);
  expect(reachable).toHaveBeenCalledTimes(looked + 3);
  // Only looking: no file is sent into nothing.
  expect(tried).toHaveLength(sofar);
  line = true;
  await wait(LOOK_AGAIN_MS[3]!);
  expect([...arrived].sort()).toEqual(['ref/a.pdf', 'ref/b.pdf', 'ref/c.pdf']);
  expect(queue.snapshot()).toMatchObject({ files: [], offline: false });
});

it('after some minutes without a line it asks them to try again, and one press is for all', async () => {
  line = false;
  await add('a.pdf', 'b.pdf', 'c.pdf');
  const minutes = LOOK_AGAIN_MS.reduce((sum, one) => sum + one, 0);
  expect(minutes).toBeGreaterThan(4 * 60_000);
  await wait(minutes - 1_000);
  expect(queue.snapshot().offline).toBe(true);
  await wait(2_000);
  expect(queue.snapshot().offline).toBe(false);
  expect(new Set(Object.values(states()))).toEqual(new Set(['failed']));
  line = true;
  queue.tryAgain(queue.snapshot().files[0]!.id);
  await wait(0);
  expect(arrived).toHaveLength(3);
});

it('a file that takes the line down each time lets the others past, and ends at Try again', async () => {
  send.mockImplementation(async (file: File) => {
    tried.push(file.name);
    await new Promise((resolve) => setTimeout(resolve, 500));
    if (file.name === 'bad.pdf') {
      line = false;
      setTimeout(() => (line = true), 1_500);
    }
    if (!line) throw new UploadProblem('unanswered');
    return stored(file);
  });
  await add('bad.pdf', 'a.pdf', 'b.pdf', 'c.pdf', 'd.pdf');
  await wait(5 * 60_000);
  expect([...arrived].sort()).toEqual(['ref/a.pdf', 'ref/b.pdf', 'ref/c.pdf', 'ref/d.pdf']);
  expect(states()).toEqual({ 'bad.pdf': 'failed' });
  expect(timesOf('bad.pdf')).toBe(NO_ANSWER_MS.length + 1);
  expect(queue.snapshot().offline).toBe(false);
});

it('a file that gets no answer although the server can be reached holds nothing up either', async () => {
  send.mockImplementation(async (file: File) => {
    tried.push(file.name);
    if (file.name === 'bad.pdf') throw new UploadProblem('unanswered');
    return stored(file);
  });
  await add('bad.pdf', 'a.pdf', 'b.pdf');
  await wait(10);
  expect([...arrived].sort()).toEqual(['ref/a.pdf', 'ref/b.pdf']);
  expect(states()).toEqual({ 'bad.pdf': 'held' });
  expect(queue.snapshot().offline).toBe(false);
  await wait(NO_ANSWER_MS.reduce((sum, one) => sum + one, 0) + 1_000);
  expect(states()).toEqual({ 'bad.pdf': 'failed' });
  expect(timesOf('bad.pdf')).toBe(NO_ANSWER_MS.length + 1);
});

it('pressing Try now again and again does not use up the tries', async () => {
  line = false;
  await add('a.pdf');
  await wait(0);
  for (let press = 0; press < 12; press++) {
    queue.tryNow();
    await wait(0);
    expect(states()).toEqual({ 'a.pdf': 'held' });
  }
  line = true;
  queue.tryNow();
  await wait(0);
  expect(arrived).toEqual(['ref/a.pdf']);
});

it('an error from the server keeps its two short tries, and nobody looks for the line', async () => {
  send.mockImplementation(async (file: File) => {
    tried.push(file.name);
    throw new UploadProblem('lost');
  });
  await add('a.pdf');
  await wait(TRY_AGAIN_MS[0]! + TRY_AGAIN_MS[1]! + 10);
  expect(tried).toHaveLength(3);
  expect(states()).toEqual({ 'a.pdf': 'failed' });
  expect(reachable).not.toHaveBeenCalled();
});
