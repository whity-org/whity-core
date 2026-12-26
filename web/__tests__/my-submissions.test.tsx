/**
 * What a person sent, where each one is, and taking one back. Example Bakery's supplier
 * form, with invented answers.
 */

import React from 'react';
import { cleanup, render, screen, waitFor, within } from '@testing-library/react';
import { userEvent } from '@testing-library/user-event';
import { MySubmissionsScreen, type FormsScreenEnv } from '@whity/features/forms';

const row = (overrides: Record<string, unknown> = {}) => ({
  id: 5,
  form_id: 7,
  form_version: 1,
  submitted_by_profile_id: 11,
  document_id: null,
  reference: 'SUP-0005',
  data: {},
  submitted_at: '2026-11-05T08:00:00Z',
  state: 'not routed',
  current_step: null,
  form_key: 'supplier_request',
  form_name: { en: 'Supplier request' },
  ...overrides,
});

const draft = { form_id: 9, form_name: { en: 'Leave request' }, step: 1, updated_at: '2026-11-05T08:00:00Z' };

function setUp(rows: unknown[], drafts: unknown[] = [], withdrawStatus = 200, withdrawBody: unknown = { data: row({ state: 'withdrawn' }) }, progress?: unknown) {
  const calls: Array<[string, string]> = [];
  let current = rows;
  const notify = jest.fn();
  const navigate = jest.fn();
  const env: FormsScreenEnv = {
    notify,
    navigate,
    transport: {
      request: async (method: string, path: string) => {
        calls.push([method, path]);
        if (path.startsWith('/api/v1/me/form-drafts')) return { status: 200, body: { data: drafts } };
        if (path.endsWith('/withdraw')) {
          if (withdrawStatus === 200) current = (current as Array<Record<string, unknown>>).map((r) => ({ ...r, state: 'withdrawn' }));
          return { status: withdrawStatus, body: withdrawBody };
        }
        if (method === 'DELETE') return { status: 200, body: { data: { deleted: true } } };
        if (/\/me\/form-submissions\/\d+$/.test(path)) {
          return {
            status: 200,
            body: {
              data: {
                ...row({ data: { supplier: 'Example Mill', delivery: '2026-11-20', licence: true } }),
                form_version_now: 1,
                progress,
                fields: [
                  { field_key: 'supplier', field_type: 'text', label: { en: 'Supplier' }, options: [], validation: [] },
                  { field_key: 'delivery', field_type: 'date', label: { en: 'Delivery day' }, options: [], validation: [] },
                  { field_key: 'licence', field_type: 'file', label: { en: 'Licence' }, options: [], validation: [] },
                  { field_key: 'customs', field_type: 'text', label: { en: 'Customs number' }, options: [], validation: [], visible_when: { field: 'imports', equals: true } },
                ],
                files: [{ id: 31, field_key: 'licence', content_type: 'application/pdf', byte_size: 9, filename: 'licence.pdf' }],
              },
            },
          };
        }
        return { status: 200, body: { data: current } };
      },
    } as FormsScreenEnv['transport'],
  };
  render(<MySubmissionsScreen env={env} />);

  return { calls, notify, navigate };
}

async function openMenu(name: string) {
  await userEvent.click(await screen.findByRole('button', { name: `More actions for ${name}` }));
}

describe('My submissions', () => {
  it('withdraws only after a dialog that says it cannot be undone', async () => {
    const { calls, notify } = setUp([row()]);

    await openMenu('Supplier request');
    await userEvent.click(await screen.findByRole('menuitem', { name: 'Withdraw' }));

    const dialog = await screen.findByRole('alertdialog');
    expect(within(dialog).getByText(/can't be undone/)).toBeTruthy();
    expect(calls.some(([, path]) => path.endsWith('/withdraw'))).toBe(false);

    await userEvent.click(within(dialog).getByRole('button', { name: 'Withdraw submission' }));

    await waitFor(() => expect(calls).toContainEqual(['POST', '/api/v1/me/form-submissions/5/withdraw']));
    await waitFor(() => expect(notify).toHaveBeenCalledWith('Supplier request was withdrawn.', 'success'));
    expect(await screen.findByText('Withdrawn')).toBeTruthy();
  });

  it('says a withdrawn one is withdrawn, not that it went nowhere, and offers nothing more', async () => {
    setUp([row({ state: 'withdrawn' })]);

    expect(await screen.findByText('Withdrawn')).toBeTruthy();
    expect(screen.queryByText('Not sent anywhere')).toBeNull();

    await openMenu('Supplier request');
    expect(screen.queryByRole('menuitem', { name: 'Withdraw' })).toBeNull();
  });

  it('does not offer to withdraw a finished one', async () => {
    setUp([row({ state: 'completed' })]);

    await openMenu('Supplier request');

    expect(screen.queryByRole('menuitem', { name: 'Withdraw' })).toBeNull();
  });

  it('explains when somebody has acted on it since the list loaded', async () => {
    const { notify } = setUp([row()], [], 409, { error: 'decided', details: { reason: 'already_decided' } });

    await openMenu('Supplier request');
    await userEvent.click(await screen.findByRole('menuitem', { name: 'Withdraw' }));
    await userEvent.click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'Withdraw submission' }));

    await waitFor(() => expect(notify).toHaveBeenCalledWith("Somebody has already acted on this, so it can't be withdrawn.", 'error'));
  });

  it('opens a sent one from its own address, with what was answered', async () => {
    const { calls } = setUp([row()]);

    await userEvent.click(await screen.findByText('SUP-0005'));

    expect(await screen.findByText('Example Mill')).toBeTruthy();
    expect(screen.getByRole('link', { name: 'Download licence.pdf' }).getAttribute('href')).toBe('/api/v1/me/form-submissions/5/files/31');
    expect(screen.getByText('20 Nov 2026')).toBeTruthy();
    // A question its rule hid wasn't asked, so it isn't reported as unanswered.
    expect(screen.queryByText('Customs number')).toBeNull();
    expect(calls).toContainEqual(['GET', '/api/v1/me/form-submissions/5']);
    expect(calls.some(([, path]) => path.startsWith('/api/v1/form-submissions/'))).toBe(false);
  });

  describe('while the final document is being made (WHIT-1613)', () => {
    const making = (final_document: Record<string, unknown>) => ({
      state: 'approved',
      stages: [{ position: 2, label: null, kind: 'finalise', status: 'current', outcome: null }],
      notes: [],
      can_resubmit: false,
      resume_from: null,
      shows_reviewers: false,
      final_document: { status: 'waiting', can_open: false, ...final_document },
    });
    const open = async (final_document: Record<string, unknown>) => {
      setUp([row()], [], 200, undefined, making(final_document));
      await userEvent.click(await screen.findByText('SUP-0005'));
      await screen.findByText('Final document waiting');
    };

    it('says it will appear here when the form gives it to the sender', async () => {
      await open({ to_applicant: true });
      expect(screen.getByText(/will appear here/)).toBeTruthy();
    });

    it.each([[{ to_applicant: false }], [{}]])('does not promise it otherwise: %j', async (flag) => {
      await open(flag);
      expect(screen.getByText('It has been approved. The final document is being made.')).toBeTruthy();
      expect(screen.queryByText(/will appear here/)).toBeNull();
    });
  });

  it('lists drafts first, and opening one carries on with it', async () => {
    const { navigate } = setUp([row()], [draft]);

    expect(await screen.findByText('Draft · step 2')).toBeTruthy();
    const cells = screen.getAllByRole('row').map((r) => r.textContent ?? '');
    expect(cells[1]).toContain('Leave request');

    await userEvent.click(screen.getByText('Leave request'));

    expect(navigate).toHaveBeenCalledWith('/forms/9');
  });

  it('deletes a draft after asking', async () => {
    const { calls } = setUp([], [draft]);

    await openMenu('Leave request');
    await userEvent.click(await screen.findByRole('menuitem', { name: 'Delete draft' }));
    await userEvent.click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'Delete draft' }));

    await waitFor(() => expect(calls).toContainEqual(['DELETE', '/api/v1/me/forms/9/draft']));
  });

  it('finds one by its name or reference', async () => {
    setUp([row(), row({ id: 6, reference: 'EXP-0219', form_name: { en: 'Expense claim' } })]);

    await screen.findByText('SUP-0005');
    await userEvent.type(screen.getByRole('searchbox', { name: 'Search your submissions' }), 'exp-02');

    expect(screen.queryByText('SUP-0005')).toBeNull();
    expect(screen.getByText('EXP-0219')).toBeTruthy();
  });
});

it('opens the easy page for one that has it, and says when it is too late to withdraw', async () => {
  const user = userEvent.setup();
  const { navigate, notify } = setUp([row({ easy: true, state: 'in progress' })], [], 409, { error: 'x', details: { reason: 'too_late' } });
  await user.click(await screen.findByRole('button', { name: 'More actions for Supplier request' }));
  await user.click(await screen.findByRole('menuitem', { name: 'Open' }));
  expect(navigate).toHaveBeenCalledWith('/admin/x/my-form-submissions?id=5');
  await user.click(screen.getByRole('button', { name: 'More actions for Supplier request' }));
  await user.click(await screen.findByRole('menuitem', { name: 'Withdraw' }));
  await user.click(await screen.findByRole('button', { name: 'Withdraw submission' }));
  await waitFor(() => expect(notify).toHaveBeenCalledWith(expect.stringMatching(/^This is nearly finished/), 'info'));
});

describe('where it is (WHIT-1873)', () => {
  const stage = (position: number, label: string, status: string, since: string | null = null) => ({ position, label, status, outcome: null, since });
  const progress = (over: Record<string, unknown>) => ({ state: 'in progress', stages: [], notes: [], can_resubmit: false, resume_from: null, shows_reviewers: false, final_document: null, easy: false, certificate: null, ...over });
  const openIt = async (over: Record<string, unknown>) => {
    setUp([row()], [], 200, undefined, progress(over));
    await openMenu('Supplier request');
    await userEvent.click(await screen.findByRole('menuitem', { name: 'Open' }));
    return screen.findByRole('region', { name: 'Where it is' });
  };

  it('says who has it, since when and what comes next', async () => {
    const where = await openIt({ stages: [stage(1, 'Clerk check', 'done', '2026-12-01 08:00:00'), stage(2, 'Committee', 'current', '2026-12-14 08:00:00'), stage(3, 'Head', 'waiting')] });
    // Above the answers, so a long form doesn't hide it.
    const answers = screen.getByRole('dialog').querySelector('dl');
    expect(where.compareDocumentPosition(answers!) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    const now = screen.getByTestId('progress-now');
    expect(now).toHaveTextContent(/With Committee since .*14/);
    expect(now).toHaveTextContent('Next: Head');
    expect(now).toHaveTextContent('Nothing is needed from you now. We tell you when there is news.');
  });

  it('says how long an answer usually takes, only when the office said so (WHIT-1970)', async () => {
    const at = { stages: [stage(1, 'Committee', 'current', '2026-12-14 08:00:00')] };
    await openIt({ ...at, usual_answer_days: 10 });
    expect(screen.getByTestId('progress-now')).toHaveTextContent('An answer usually takes 10 working days.');
    cleanup();
    // Past it, the usual time would be a false sentence.
    await openIt({ ...at, usual_answer_days: 10, longer_than_usual: true });
    expect(screen.getByTestId('progress-now')).toHaveTextContent('This is taking longer than usual.');
    expect(screen.getByTestId('progress-now')).not.toHaveTextContent('usually takes');
    cleanup();
    await openIt({ ...at, usual_answer_days: null });
    expect(screen.getByTestId('progress-now')).not.toHaveTextContent('usually');
  });

  it('puts what is asked now, and the way to do it, before a long form', async () => {
    const asked = (note: string) => ({ kind: 'sent_back', stage: 'Clerk check', from: null, note, at: '2026-12-14 08:00:00' });
    const where = await openIt({
      state: 'sent back',
      can_resubmit: true,
      stages: [stage(1, 'Clerk check', 'sent_back', '2026-12-14 08:00:00')],
      notes: [asked('Add the licence.'), asked('1. Sign it.\n2. Name the driver.')],
    });
    const heading = screen.getByRole('heading', { name: 'What to change' });
    const note = heading.nextElementSibling as HTMLElement;
    expect(note.textContent).toBe('1. Sign it.\n2. Name the driver.');
    expect(note.className).toContain('whitespace-pre-line');
    const edit = screen.getAllByRole('button', { name: 'Edit and send again' });
    expect(edit).toHaveLength(1);
    expect(edit[0].compareDocumentPosition(where) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    // The time before is still there; what is asked now isn't said twice.
    expect(where).toHaveTextContent(/Asked earlier · Clerk check · 14 Dec 2026, .*Add the licence\./);
    expect(where).not.toHaveTextContent('Changes asked for');
    expect(within(where).getAllByText(/14 Dec 2026/).map((one) => one.tagName)).toEqual(['BDI', 'BDI']);
    expect(where).not.toHaveTextContent('Name the driver.');
  });

  it('says nothing of the kind once something is needed from them, or it ended', async () => {
    await openIt({ state: 'sent back', can_resubmit: true, stages: [stage(1, 'Clerk check', 'sent_back', '2026-12-14 08:00:00'), stage(2, 'Committee', 'waiting')] });
    expect(screen.queryByTestId('progress-now')).not.toBeInTheDocument();
  });
});
