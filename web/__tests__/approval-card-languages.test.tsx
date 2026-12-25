/**
 * WHIT-1965 — what an approval card shows follows its reader's language: a text
 * written in two languages is one text, never its code, and the labels are
 * Arabic in Arabic. The same on the card, in a list of calls, in Edit and in
 * easy mode, which all read the rows from `proposalChanges`.
 */

import React from 'react';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

let mockLanguage = 'ar';
jest.mock('@whity/features/i18n', () => ({
  ...jest.requireActual('@whity/features/i18n'),
  useFormattingLocale: () => mockLanguage,
}));
const mockApiClient = jest.fn();
jest.mock('@/lib/auth-context', () => ({ useAuth: () => ({ apiClient: mockApiClient, user: { id: 7 } }) }));
jest.mock('@/lib/api/client', () => jest.requireActual('./helpers/client-via-mock').clientVia(() => mockApiClient));
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast: jest.fn() }) }));

import ApprovalsPage from '@/app/(protected)/admin/approvals/page';
import { proposalChanges } from '@/components/agents/proposal-changes';
import type { AgentProposal } from '@/components/agents/proposals';

const NAME = { ar: 'طلب كعكة', en: 'Cake order' };

const proposal = (over: Record<string, unknown> = {}) =>
  ({
    id: 1,
    agent: { name: 'Sales agent', nameAr: null },
    status: 'waiting',
    tool: 'post_api_forms',
    tier: 1,
    summary: 'Create a form',
    arguments: { name: NAME, form_key: 'cake-order' },
    diff: null,
    permissions: [],
    undoWindowSeconds: 1800,
    result: null,
    decidedAt: null,
    expiresAt: '2099-01-01 00:00:00',
    createdAt: '2026-12-25 01:00:00',
    action: null,
    items: null,
    ...over,
  }) as unknown as AgentProposal;

let rows: AgentProposal[] = [];
let sent: unknown;
const json = (body: unknown) => Promise.resolve({ ok: true, status: 200, json: () => Promise.resolve(body) });
beforeEach(() => {
  mockLanguage = 'ar';
  sent = undefined;
  mockApiClient.mockImplementation((url: string, init?: RequestInit) => {
    if (init?.body) sent = JSON.parse(String(init.body));
    return json({ data: url === '/api/v1/me/agent-proposals' ? rows : [] });
  });
});

describe('the rows', () => {
  it('shows a two-language text in the reader’s language, with labels in Arabic', () => {
    expect(proposalChanges(proposal(), 'ar')).toEqual([
      { label: 'الاسم', after: 'طلب كعكة' },
      { label: 'رمز النموذج', after: 'cake-order' },
    ]);
    expect(proposalChanges(proposal(), 'en')).toEqual([
      { label: 'Name', after: 'Cake order' },
      { label: 'Form key', after: 'cake-order' },
    ]);
  });

  it('falls back to the language that has text', () => {
    expect(proposalChanges(proposal({ arguments: { name: { ar: '', en: 'Cake order' } } }), 'ar')[0].after).toBe('Cake order');
  });

  it('reads a two-language text a preview kept as one line of code', () => {
    const diff = [{ label: 'Title', before: JSON.stringify({ ar: 'قديم', en: 'Old' }), after: JSON.stringify(NAME) }];
    expect(proposalChanges(proposal({ diff }), 'ar')).toEqual([{ label: 'العنوان', before: 'قديم', after: 'طلب كعكة' }]);
  });

  it('says what is inside a group or a list instead of its code', () => {
    const shown = proposalChanges(proposal({ arguments: { fields: [{ label: NAME, required: true }, { label: { ar: 'الهاتف', en: 'Phone' } }] } }), 'ar');
    expect(shown[0].after).toBe('التسمية: طلب كعكة، مطلوب: نعم؛ التسمية: الهاتف');
    expect(proposalChanges(proposal({ arguments: { address: { city: 'Amman', zip: null } } }), 'en')[0].after).toBe('City: Amman, Zip: —');
  });

  it('leaves other text alone, also when it looks like code', () => {
    expect(proposalChanges(proposal({ arguments: { body: '{"port": 80}', code: '{en}' } }), 'ar').map((row) => row.after)).toEqual(['{"port": 80}', '{en}']);
  });

  it('knows a field by its camelCase name, and keeps an unknown one readable', () => {
    expect(proposalChanges(proposal({ arguments: { displayName: 'x', zorb_level: 'y' } }), 'ar').map((row) => row.label)).toEqual(['الاسم الظاهر', 'Zorb level']);
  });
});

describe('a field that ends in how it is stored', () => {
  it('says what it refers to, and how an amount is counted', () => {
    const labels = proposalChanges(proposal({ arguments: { contact_id: 4, amount_minor: 31200, discount_bp: 500 } }), 'ar').map((row) => row.label);
    expect(labels).toEqual(['جهة الاتصال', 'المبلغ (بأصغر وحدة للعملة)', 'الخصم (من 10,000)']);
  });
});

describe('Approvals in Arabic', () => {
  it('shows no code on the card', async () => {
    rows = [proposal()];
    const { container } = render(<ApprovalsPage />);
    expect(await screen.findByText('طلب كعكة')).toBeInTheDocument();
    expect(screen.getByText('الاسم')).toBeInTheDocument();
    expect(screen.queryByText('Name')).toBeNull();
    expect(container.textContent).not.toContain('{"');
  });

  it('edits each language on its own and sends both', async () => {
    rows = [proposal()];
    render(<ApprovalsPage />);
    await userEvent.click(await screen.findByRole('button', { name: 'Edit' }));
    const dialog = within(await screen.findByRole('dialog'));
    const english = dialog.getByRole('textbox', { name: 'الاسم English' });
    expect(dialog.getByRole('textbox', { name: 'الاسم Arabic' })).toHaveValue('طلب كعكة');
    await userEvent.clear(english);
    await userEvent.type(english, 'Cakes');
    await userEvent.click(dialog.getByRole('button', { name: 'Approve with changes' }));
    await waitFor(() => expect(sent).toEqual({ arguments: { name: { ar: 'طلب كعكة', en: 'Cakes' }, form_key: 'cake-order' } }));
  });

  it('names the calls of a list in the reader’s language, once', async () => {
    const name = JSON.stringify(NAME);
    rows = [
      proposal({
        items: [{ item: 1, name, arguments: {}, diff: [{ label: 'Name', after: name }], status: 'waiting', message: null }],
      }),
    ];
    render(<ApprovalsPage />);
    const list = await screen.findByRole('list', { name: 'What is in this list' });
    expect(list).toHaveTextContent(/^طلب كعكة$/);
  });
});
