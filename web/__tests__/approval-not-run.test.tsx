/** WHIT-2341: approving something that then can't be done never looks like it worked, wherever it is approved. */

import { act, renderHook } from '@testing-library/react';
import { useDecideProposal } from '@/components/agents/use-decide-proposal';
import { didNotRun } from '@/components/agents/not-run';
import type { AgentProposal } from '@/components/agents/proposals';

const mockApiClient = jest.fn();
jest.mock('@/lib/auth-context', () => ({ useAuth: () => ({ apiClient: mockApiClient, user: { id: 7 } }) }));
jest.mock('@/lib/api/client', () => jest.requireActual('./helpers/client-via-mock').clientVia(() => mockApiClient));
const addToast = jest.fn();
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast }) }));

const proposal = (over: Record<string, unknown> = {}) =>
  ({ id: 4, agent: null, status: 'waiting', tool: 'post_api_forms', tier: 1, summary: 'Create a form', arguments: {}, diff: null, permissions: [], result: null, items: null, action: null, ...over }) as unknown as AgentProposal;
const answer = (text: string) => ({ isError: true, content: [{ type: 'text', text }] });

async function approve(result: unknown) {
  const done = jest.fn();
  mockApiClient.mockResolvedValue({ ok: true, status: 200, json: async () => ({ data: proposal({ status: 'approved', result }) }) });
  const { result: hook } = renderHook(() => useDecideProposal(done));
  await act(async () => {
    await hook.current(proposal(), 'approve');
  });
  return done;
}

beforeEach(() => jest.clearAllMocks());

it.each([
  ['the operation’s own words', JSON.stringify({ error: 'That name is taken' }), /did not run: Create a form\. That name is taken/],
  ['a bare sentence', 'The app did not answer', /did not run: Create a form\. The app did not answer/],
  ['no reason', '', /did not run: Create a form$/],
])('says it did not run, with %s', async (_what, text, words) => {
  const done = await approve(answer(text));
  expect(addToast).toHaveBeenCalledTimes(1);
  expect(addToast).toHaveBeenCalledWith(expect.stringMatching(words), 'error', expect.anything());
  expect(done).toHaveBeenCalled();
});

it('says nothing of the kind when it ran', async () => {
  await approve({ content: [] });
  expect(addToast).not.toHaveBeenCalledWith(expect.anything(), 'error', expect.anything());
});

it('leaves a list to say it for each of its items', () => {
  expect(didNotRun(proposal({ status: 'approved', result: { isError: true }, items: [] }))).toBe(false);
  expect(didNotRun(proposal({ status: 'declined', result: { isError: true } }))).toBe(false);
});
