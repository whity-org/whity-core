/** WHIT-2337: what happened to each file since a reviewer last acted, on both review pages, and opening the earlier ones. */
import React, { Suspense } from 'react';
import { act, render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

let mockSearch = '';
jest.mock('next/navigation', () => ({ usePathname: () => '/admin/routes/form_submission/14', useSearchParams: () => new URLSearchParams(mockSearch), useRouter: () => ({ push: jest.fn(), replace: jest.fn() }) }));
jest.mock('@/lib/auth-context', () => ({ useAuth: () => ({ user: { id: 11 } }) }));
jest.mock('@/lib/branding-context', () => ({ useHomePath: () => '/dashboard' }));
jest.mock('@/lib/direction-context', () => ({ useDirection: () => ({ dir: 'ltr' }) }));
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast: jest.fn() }) }));
jest.mock('@/components/chat/discuss-in-chat', () => ({ DiscussInChat: () => null, recordLink: () => '' }));
const mockFetch = jest.fn();
jest.mock('@/lib/api/client', () => ({
  api: jest.requireActual('./helpers/client-via-mock').clientVia(() => mockFetch).api,
  apiFetch: (...args: unknown[]) => mockFetch(...args),
}));

import RouteSubjectPage from '@/app/(protected)/admin/routes/[type]/[id]/page';
import { ChangedFiles, type ChangedFile } from '@/components/documents/changed-files';

const file = (id: number, filename: string, more: Partial<ChangedFile> = {}): ChangedFile => ({ id, filename, content_type: 'application/pdf', byte_size: 2048, status: 'unchanged', earlier: null, ...more });
const earlier = { id: 1, filename: 'Certificate.pdf', content_type: 'application/pdf', byte_size: 1024 };
const FILES = [
  file(5, 'Certificate new scan.pdf', { status: 'replaced', earlier }),
  file(6, 'Bank letter 2026.pdf', { status: 'new' }),
  file(3, 'Training.pdf'),
  file(2, 'Old letter.docx', { status: 'removed', content_type: 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' }),
];
const json = (body: unknown, status = 200) => new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });

beforeEach(() => {
  mockFetch.mockReset();
  URL.createObjectURL = jest.fn(() => 'blob:copy');
  URL.revokeObjectURL = jest.fn();
});
afterEach(() => jest.restoreAllMocks());

describe('the files of one question', () => {
  const show = () => render(<ChangedFiles label="Papers" files={FILES} address="/api/v1/routes/5/files" since={{ seen_version: 1, seen_at: '2026-12-12 08:00:00' }} />);

  it('says what each one is, with the earlier one under its replacement', () => {
    show();
    expect(screen.getByText('1 new, 1 replaced, 1 removed, 1 unchanged')).toBeInTheDocument();
    const rows = within(screen.getByRole('list', { name: 'Papers' })).getAllByRole('listitem');
    expect(rows.map((row) => /^(New|Replaced|Removed|Unchanged)/.exec(row.textContent ?? '')?.[0])).toEqual(['Replaced', 'New', 'Unchanged', 'Removed']);
    expect(rows[0]).toHaveTextContent('Earlier file');
    expect(rows[0]).toHaveTextContent('Certificate.pdf');
    expect(screen.getByText(/^From version 1, .*2026\. Earlier files are kept with the earlier version of the application\.$/)).toBeInTheDocument();
  });

  it('opens each in a window of its own, from its own address, and a Word file is saved', async () => {
    const other = { location: { href: '' }, close: jest.fn() };
    const opened = jest.spyOn(window, 'open').mockReturnValue(other as unknown as Window);
    const saved = jest.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => undefined);
    mockFetch.mockImplementation(async () => ({ ok: true, arrayBuffer: async () => new ArrayBuffer(2) }));
    show();
    // Each says which file: a screen reader hears the name with it.
    await userEvent.click(screen.getByRole('button', { name: 'Open earlier file Certificate.pdf' }));
    await waitFor(() => expect(other.location.href).toBe('blob:copy'));
    expect(mockFetch).toHaveBeenLastCalledWith('/api/v1/routes/5/files/1');
    await userEvent.click(screen.getByRole('button', { name: 'Open file Certificate new scan.pdf' }));
    expect(mockFetch).toHaveBeenLastCalledWith('/api/v1/routes/5/files/5');
    expect(opened).toHaveBeenCalledTimes(2);

    await userEvent.click(screen.getByRole('button', { name: 'Open earlier file Old letter.docx' }));
    await waitFor(() => expect(saved).toHaveBeenCalledTimes(1));
    expect(mockFetch).toHaveBeenLastCalledWith('/api/v1/routes/5/files/2');
    expect(opened).toHaveBeenCalledTimes(2);
  });

  it('says plainly that one did not open', async () => {
    const other = { location: { href: '' }, close: jest.fn() };
    jest.spyOn(window, 'open').mockReturnValue(other as unknown as Window);
    mockFetch.mockImplementation(async () => json({ error: 'File not found' }, 404));
    show();
    await userEvent.click(screen.getByRole('button', { name: 'Open earlier file Certificate.pdf' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('The file did not open. Try again.');
    expect(other.close).toHaveBeenCalled();
  });
});

describe('on the review pages', () => {
  const field = (field_key: string, en: string, field_type: string) => ({ field_key, label: { en }, field_type, options: [], multi_valued: false, position: 1, help_text: null, is_required: false });
  const event = (id: number, action: string, more: object = {}) => ({ id, step_id: 21, action, actor_profile_id: 11, note: null, verdict: null, to_author: false, occurred_at: '2026-12-20 08:00:00', ...more });
  const view = (guided: boolean) => ({
    data: {
      subject: {
        type: 'form_submission', id: 14, title: 'Supplier papers', document_id: null, version: 2, can_send_back: true, author_profile_id: 10, content: null,
        form: { fields: [field('papers', 'Certificates', 'file'), field('years', 'Years of experience', 'number')], files: [], data: { years: 6 }, sections: [], hidden: [], references: {}, headline: null },
      },
      routes: [
        {
          id: 5, title: 'Supplier papers', guided, state: 1, my_item: guided ? { step_id: 21, on_behalf_of: null } : null, edges: [], finalisation: null, can_send_back: true, values: [], certificate: null,
          steps: [{ id: 21, position: 1, label: 'Review', decision: false, kind: 'review', opinion_role_id: null }],
          recipients: [{ id: 1, route_id: 5, step_id: 21, profile_id: 11, role: 'step', open: true, created_by_event_id: 4, closed_by_event_id: null }],
          trail: [event(1, 'issued', { actor_profile_id: 10 }), event(3, 'sent_back', { note: 'Scan it again.' }), event(4, 'resubmitted', { actor_profile_id: 10 })],
          changes: { seen_version: 1, seen_at: '2026-12-12 08:00:00', current_version: 2, changes: [{ key: 'papers', before: ['Certificate.pdf'], after: ['Certificate new scan.pdf'], files: FILES }, { key: 'years', before: 4, after: 6 }] },
        },
      ],
      people: { 10: 'Huda Saleh', 11: 'Rana Coordinator' },
      my_opinions: [],
      opinion_ended: null,
    },
  });
  const open = async (guided: boolean, search: string) => {
    mockSearch = search;
    mockFetch.mockImplementation(async (url: unknown) => (String(url).includes('subject_type') ? json(view(guided)) : json({ data: null }, 404)));
    await act(async () => {
      render(
        <Suspense fallback={null}>
          <RouteSubjectPage params={Promise.resolve({ type: 'form_submission', id: '14' })} />
        </Suspense>
      );
    });
  };

  it.each([
    ['the easy one', true, 'at=changed', 'What changed since you sent it back'],
    ['the full one', false, '', 'Changed since version 1'],
  ])('%s shows the same rows, and other answers as before', async (_, guided, search, heading) => {
    await open(guided, search);
    expect(await screen.findByRole('heading', { name: heading })).toBeInTheDocument();
    const list = screen.getByRole('list', { name: 'Certificates' });
    expect(within(list).getByRole('button', { name: 'Open earlier file Certificate.pdf' })).toBeInTheDocument();
    expect(screen.getByText('1 new, 1 replaced, 1 removed, 1 unchanged')).toBeInTheDocument();
    expect(screen.getByText('4')).toBeInTheDocument();
    expect(screen.getAllByText('6').length).toBeGreaterThan(0);
  });
});
