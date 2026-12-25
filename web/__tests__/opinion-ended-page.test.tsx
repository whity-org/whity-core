/** WHIT-1871: the button in a reviewer's email, after nobody waits for their opinion any more. */
import React, { Suspense } from 'react';
import { act, render, screen } from '@testing-library/react';

let mockSearch = '';
let mockDir = 'ltr';
jest.mock('next/navigation', () => ({ usePathname: () => '/admin/routes/form_submission/14', useSearchParams: () => new URLSearchParams(mockSearch), useRouter: () => ({ push: jest.fn(), replace: jest.fn() }) }));
jest.mock('@/lib/auth-context', () => ({ useAuth: () => ({ user: { id: 30 } }) }));
jest.mock('@/lib/direction-context', () => ({ useDirection: () => ({ dir: mockDir }) }));
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast: jest.fn() }) }));
jest.mock('@/components/chat/discuss-in-chat', () => ({ DiscussInChat: () => null, recordLink: () => '' }));
const mockFetch = jest.fn();
jest.mock('@/lib/api/client', () => ({
  api: jest.requireActual('./helpers/client-via-mock').clientVia(() => mockFetch).api,
  apiFetch: (...args: unknown[]) => mockFetch(...args),
}));

import RouteSubjectPage from '@/app/(protected)/admin/routes/[type]/[id]/page';

const answer = (body: unknown, status: number) => mockFetch.mockResolvedValue(new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } }));
const open = async () => {
  await act(async () => {
    render(
      <Suspense fallback={null}>
        <RouteSubjectPage params={Promise.resolve({ type: 'form_submission', id: '14' })} />
      </Suspense>
    );
  });
};

describe('a request for an opinion that ended', () => {
  beforeEach(() => {
    mockSearch = '';
  });

  it.each([
    ['cancelled', 'This request was taken back', /no longer needed/],
    ['moved_on', 'Your opinion is no longer needed', /went on without it/],
  ])('%s: the page says so', async (how, title, line) => {
    answer({ error: 'Your opinion is no longer needed.', opinion_ended: how }, 410);
    await open();
    expect(await screen.findByRole('heading', { name: title })).toBeInTheDocument();
    expect(screen.getByText(line)).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Back to the list' })).toHaveAttribute('href', '/admin/reviews');
    expect(screen.queryByRole('link', { name: 'Show everything' })).toBeNull();
  });

  it('keeps everything one step away for somebody who may read it', async () => {
    answer({ data: { subject: { type: 'form_submission', id: 14, title: 'Research request', document_id: null, version: 1, can_send_back: false, form: null }, routes: [], people: {}, my_opinions: [], opinion_ended: 'cancelled' } }, 200);
    await open();
    expect(await screen.findByRole('heading', { name: 'This request was taken back' })).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Show everything' })).toHaveAttribute('href', '/admin/routes/form_submission/14?whole=1');
  });

  it('still says when it was never theirs', async () => {
    answer({ error: 'Not found' }, 404);
    await open();
    expect(await screen.findByText('This could not be found')).toBeInTheDocument();
  });
});

describe('the name at the top of a request', () => {
  const names = { en: 'Research application', ar: 'طلب بحث' };
  const view = (more: object) => ({ data: { subject: { type: 'form_submission', id: 14, title: 'Research application', document_id: null, version: 1, can_send_back: false, form: null, ...more }, routes: [], people: {}, my_opinions: [] } });
  afterEach(() => {
    mockDir = 'ltr';
  });

  it.each([
    ['rtl', { names }, 'طلب بحث'],
    ['ltr', { names }, 'Research application'],
    ['rtl', {}, 'Research application'],
  ])('%s: is the form’s name in the reader’s language', async (dir, more, name) => {
    mockSearch = '';
    mockDir = dir;
    answer(view(more), 200);
    await open();
    expect(await screen.findByRole('heading', { name })).toBeInTheDocument();
  });
});
