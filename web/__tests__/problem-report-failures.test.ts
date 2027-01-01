/**
 * @jest-environment node
 *
 * WHIT-2180: a failed request leaves its status and its reference among the last steps, and nothing else of it.
 */
import { requestWith } from '@/lib/api/client';
import { lastSteps } from '@/lib/problem-reports/steps';

beforeAll(() => {
  (globalThis as { window?: unknown }).window = { location: { origin: 'http://localhost' }, dispatchEvent: () => true };
});
afterAll(() => {
  delete (globalThis as { window?: unknown }).window;
});

it('keeps a failure’s status and reference only', async () => {
  const answer = (status: number, headers: Record<string, string> = {}) => async () => new Response('{"error":"SECRET"}', { status, headers });
  const ask = (status: number, method: string, headers?: Record<string, string>) => requestWith(answer(status, headers), '/api/v1/x/SECRET?q=SECRET', { method, ...(method === 'GET' ? {} : { body: 'SECRET' }) });
  await ask(500, 'GET', { 'X-Error-Reference': '7f3a-91c2' });
  await ask(422, 'POST', { 'X-Error-Reference': 'SECRET' });
  await ask(404, 'GET');
  await ask(200, 'POST');
  await expect(requestWith(async () => Promise.reject(new TypeError('SECRET')), '/api/v1/x')).rejects.toThrow();
  expect(lastSteps().map(({ status, reference, label }) => [status, reference, label])).toEqual([
    [500, '7f3a-91c2', null],
    [422, null, null],
    [null, null, null],
  ]);
  expect(JSON.stringify(lastSteps())).not.toContain('SECRET');
});
