/**
 * The final decision on the easy review pages, and the certificate signed by
 * hand (WHIT-1866): nothing is sent before the page that checks it, and the
 * applicant is told once, by whoever signed.
 */
import React from 'react';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';

let mockSearch = '';
const mockRouter = { push: jest.fn(), replace: jest.fn() };
jest.mock('next/navigation', () => ({ usePathname: () => '/admin/routes/form_submission/14', useSearchParams: () => new URLSearchParams(mockSearch), useRouter: () => mockRouter }));
jest.mock('@/lib/branding-context', () => ({ useHomePath: () => '/dashboard' }));
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast: jest.fn() }) }));
const mockFetch = jest.fn();
jest.mock('@/lib/api/client', () => ({
  api: jest.requireActual('./helpers/client-via-mock').clientVia(() => mockFetch).api,
  apiFetch: (...args: unknown[]) => mockFetch(...args),
}));

import { CertificateNotice } from '@/components/guided-review/certificate';
import { GuidedReview } from '@/components/guided-review/guided-review';
import { certificateRoute, type GuidedForm, type GuidedRoute, type GuidedView } from '@/components/guided-review/model';

const HEAD = 12;
const BASE = '/admin/routes/form_submission/14';
const PLACE = 'The office, 9 to 2.';
const json = (body: unknown, status = 200) => ({ ok: status < 400, status, headers: new Headers(), json: async () => body, text: async () => JSON.stringify(body) });
const answers: Record<string, (init?: RequestInit) => unknown> = {};
const posted = (end: string) =>
  mockFetch.mock.calls.filter(([url, init]) => String(url).endsWith(end) && (init as RequestInit | undefined)?.method === 'POST').map(([, init]) => JSON.parse(String((init as RequestInit).body)));

const stage = (id: number, position: number, over: Record<string, unknown>) => ({ id, position, label: null, decision: false, kind: 'review', opinion_role_id: null, ...over });
const event = (id: number, over: Record<string, unknown>) => ({ id, step_id: 21, action: 'issued', actor_profile_id: 10, note: null, verdict: null, occurred_at: '2026-12-20 08:00:00', ...over });
const waiting = { approved: false, told_at: null, told_by: null, place: null, can_tell: false };
function route(over: Partial<GuidedRoute> = {}): GuidedRoute {
  return {
    id: 5, guided: true, state: 4, my_item: { step_id: 22, on_behalf_of: null },
    steps: [stage(21, 1, {}), stage(22, 2, { decision: true, kind: 'decide' }), stage(23, 3, { kind: 'finalise' })],
    edges: [], trail: [event(1, {}), event(2, { action: 'forwarded', actor_profile_id: 11 })],
    recipients: [{ id: 2, route_id: 5, step_id: 22, profile_id: HEAD, role: 'step', open: true, created_by_event_id: 2, closed_by_event_id: null }],
    changes: { seen_version: null, current_version: 1, changes: [] }, finalisation: null, certificate: waiting, ...over,
  } as unknown as GuidedRoute;
}
const approved = (over: Record<string, unknown> = {}) => route({ my_item: null, recipients: [], certificate: { ...waiting, approved: true, can_tell: true, ...over } });

const form = { headline: 'Orbit study', fields: [{ field_key: 'a', label: { en: 'Title' }, field_type: 'text', options: [], multi_valued: false, position: 1, help_text: null, is_required: false }], sections: [], hidden: [], files: [], data: { a: 'Orbit study' } } as unknown as GuidedForm;
const view = (one: GuidedRoute) => ({ subject: { id: 14, title: 'Ethics form', author_profile_id: 10, form }, routes: [one], people: { '10': 'Huda Saleh', '11': 'Rana Coordinator', '12': 'Lina Head' } }) as GuidedView & { subject: { form: GuidedForm } };
const element = (one: GuidedRoute = route(), onChanged = jest.fn(), version = 0) => <GuidedReview view={view(one)} route={one} viewerId={HEAD} version={version} onChanged={onChanged} />;
const choose = (name: string) => userEvent.setup().click(screen.getByRole('radio', { name }));
const press = (name: string) => userEvent.setup().click(screen.getByRole('button', { name }));

const email = (heading: string) => ({ language: 'en', subject: `${heading}: Ethics form`, heading, lines: ['Hello Huda Saleh, the centre decided.'], rows: [{ label: 'Decision', value: 'The decision itself' }], button: 'See what you sent', footnote: null });
const decision = { certificate: true, passed_on_by: 'Rana Coordinator', return_to: 'Rana Coordinator', emailed: true, approved: null as unknown, refused: email('Not approved') };
const ready = { language: 'en', subject: 'Your certificate is ready: Orbit study', heading: 'Your certificate is ready', before: 'Hello, ', title: 'Orbit study', after: ' is approved.', button: 'See what you sent' };
const unanswered = { printed: false, signed: false, reason: null, note: null, at: null, by: null };
const certificate = { document: 'ready', place: PLACE, told: null, paper: unanswered, emailed: true, email: ready };

beforeEach(() => {
  mockSearch = '';
  jest.clearAllMocks();
  for (const key of Object.keys(answers)) delete answers[key];
  answers['/decide'] = () => json({ data: decision });
  answers['/certificate'] = (init) => json({ data: init?.method === 'POST' ? { emailed: true } : certificate });
  answers['/certificate/paper'] = (init) => {
    const said = JSON.parse(String(init?.body)) as Record<string, unknown>;
    return json({ data: { printed: said.printed, signed: said.signed, reason: said.reason ?? null, note: said.note ?? null, at: '2026-12-21 09:00:00', by: 'Amal Najjar' } });
  };
  answers['/actions'] = () => json({ data: {} });
  answers['/me/reviews'] = () => json({ data: [] });
  mockFetch.mockImplementation(async (url: string, init?: RequestInit) => {
    const found = Object.keys(answers).find((end) => String(url).split('?')[0].endsWith(end));
    return found ? answers[found](init) : json({}, 404);
  });
});

describe('the decision', () => {
  it('has three choices, each saying who hears of it', async () => {
    mockSearch = 'at=decide';
    render(element());
    expect(await screen.findByRole('link', { name: /Approve.*sign it by hand.*only when the certificate is ready/ })).toHaveAttribute('href', `${BASE}?at=approve`);
    expect(screen.getByRole('link', { name: /Return it to Rana Coordinator.*Not the applicant yet/ })).toHaveAttribute('href', `${BASE}?at=return`);
    expect(screen.getByRole('link', { name: /Refuse.*Told: Huda Saleh and Rana Coordinator/ })).toHaveAttribute('href', `${BASE}?at=refuse`);
  });

  it('is not there for somebody who doesn’t decide', () => {
    mockSearch = 'at=approve';
    render(element(route({ my_item: { step_id: 21, on_behalf_of: null } })));
    expect(screen.queryByRole('button', { name: 'Yes, approve' })).not.toBeInTheDocument();
    expect(mockFetch.mock.calls.some(([url]) => String(url).endsWith('/decide'))).toBe(false);
  });

  it('approves once, with what was read, and goes on to the certificate', async () => {
    mockSearch = 'at=approve';
    const onChanged = jest.fn();
    render(element(route(), onChanged));
    expect(await screen.findByText('The applicant is told when you say the certificate is ready.')).toBeInTheDocument();
    expect(document.querySelector('[data-slot="review-email"]')).toBeNull();
    await press('Yes, approve');
    await waitFor(() => expect(mockRouter.replace).toHaveBeenCalledWith(`${BASE}?at=paper`));
    expect(posted('/actions')).toEqual([{ action: 'acknowledged', verdict: 'approved', seen: 4 }]);
    expect(onChanged).toHaveBeenCalledTimes(1);
  });

  it('needs what the stage asks for, and sends it with the approval only', async () => {
    const inputs = [
      { key: 'meeting', label: 'Meeting number', label_ar: null, type: 'text', required: true, max_length: 20 },
      { key: 'conditions', label: 'Conditions', label_ar: null, type: 'text', required: false, max_length: 200 },
    ];
    const one = route();
    one.steps[1] = { ...one.steps[1], inputs } as never;
    mockSearch = 'at=approve';
    render(element(one));
    await screen.findByRole('button', { name: 'Yes, approve' });
    await press('Yes, approve');
    expect(screen.getByRole('alert')).toHaveTextContent('Fill in “Meeting number” first.');
    expect(posted('/actions')).toEqual([]);
    await userEvent.setup().type(screen.getByLabelText('Meeting number'), ' 12 ');
    await press('Yes, approve');
    await waitFor(() => expect(mockRouter.replace).toHaveBeenCalled());
    expect(posted('/actions')).toEqual([{ action: 'acknowledged', verdict: 'approved', values: { meeting: '12', conditions: '' }, seen: 4 }]);
  });

  it('shows the certificate before it is issued, with what was typed', async () => {
    answers['/decide'] = () => json({ data: { ...decision, preview: true } });
    answers['/certificate/preview'] = () => json({}, 503);
    const inputs = [{ key: 'conditions', label: 'Conditions', label_ar: null, type: 'text', required: true, max_length: 200 }];
    const one = route();
    one.steps[1] = { ...one.steps[1], inputs } as never;
    const opened = jest.spyOn(window, 'open');
    const pen = { clearRect: jest.fn(), drawImage: jest.fn(), save: jest.fn(), restore: jest.fn(), translate: jest.fn(), rotate: jest.fn(), fillText: jest.fn(), measureText: () => ({ width: 500 }) };
    const canvas = jest.spyOn(HTMLCanvasElement.prototype, 'getContext').mockReturnValue(pen as never);
    Object.assign(globalThis, { createImageBitmap: jest.fn(async () => ({ width: 1190, height: 1684 })) });
    mockSearch = 'at=approve';
    const { container } = render(element(one));
    await userEvent.setup().type(await screen.findByLabelText('Conditions'), 'Report in June');
    await press('See the certificate first');
    expect(await screen.findByRole('alert')).toHaveTextContent('The preview did not open. Try again.');
    expect(posted('/certificate/preview')).toEqual([{ values: { conditions: 'Report in June' } }]);

    answers['/certificate/preview'] = () => json({ data: { pages: [btoa('one'), btoa('two')] } });
    await press('See the certificate first');
    const sheets = await screen.findAllByRole('img', { name: /^The certificate, before it is issued [12]\/2$/ });
    expect(sheets).toHaveLength(2);
    expect(pen.fillText).toHaveBeenCalledWith('PREVIEW', 0, 0);
    // On this page only: no reader with a print button, and nothing of it on paper.
    expect(container.querySelector('iframe')).toBeNull();
    expect(opened).not.toHaveBeenCalled();
    expect(sheets[0].closest('section')).toHaveClass('print:hidden');
    expect(screen.getByText(/A preview can’t be printed/)).toHaveClass('hidden', 'print:block');
    await press('Close the preview');
    expect(screen.queryByRole('img', { name: /before it is issued/ })).toBeNull();
    expect(posted('/actions')).toEqual([]);
    opened.mockRestore();
    canvas.mockRestore();
  });

  it('has on top how many notes there were and what became of them', async () => {
    answers['/settled'] = () =>
      json({ data: { notes: 3, questions: 0, settled: 3, readers: 1, items: [
        { field: 'a', title: { en: '1.2a Start date' }, notes: 1, state: 'changed' },
        { field: 'b', title: { en: '3.6 Recruitment' }, notes: 1, state: 'changed' },
        { field: 'c', title: { en: '1.2b End date' }, notes: 1, state: 'left_out' },
      ] } });
    mockSearch = 'at=decide';
    render(element());
    expect(await screen.findByRole('heading', { name: 'All 3 notes are settled' })).toBeInTheDocument();
    expect(screen.getByText('1.2a, 3.6')).toBeInTheDocument();
    expect(screen.getByText('Left out')).toBeInTheDocument();
  });

  it('shows the approval email when no certificate is signed', async () => {
    answers['/decide'] = () => json({ data: { ...decision, certificate: false, approved: email('Approved') } });
    mockSearch = 'at=approve';
    render(element(route({ certificate: null })));
    expect(await screen.findByText('Approved: Ethics form')).toBeInTheDocument();
    await press('Yes, approve');
    expect(await screen.findByRole('heading', { level: 1, name: 'The application is approved' })).toBeInTheDocument();
    expect(screen.getByText('Told: Huda Saleh and Rana Coordinator')).toBeInTheDocument();
  });

  it('shows what was changed after it was read, and decides nothing', async () => {
    answers['/actions'] = () => json({ error: 'x', changed_at: '2026-12-20 09:00:00' }, 409);
    mockSearch = 'at=approve';
    const onChanged = jest.fn();
    render(element(route(), onChanged));
    await screen.findByRole('button', { name: 'Yes, approve' });
    await press('Yes, approve');
    expect(await screen.findByRole('alert')).toHaveTextContent(/^This was changed at .+ Look at it first\.$/);
    expect(onChanged).toHaveBeenCalledTimes(1);
    expect(mockRouter.replace).not.toHaveBeenCalled();
  });

  it('says who decided first, and keeps saying it once the decision has left', async () => {
    answers['/actions'] = () => json({ error: 'x', code: 'already_decided', decided_by: 'Omar Zaki' }, 422);
    answers['/certificate'] = () => json({ data: { ...certificate, document: 'waiting' } });
    mockSearch = 'at=approve';
    const { rerender } = render(element());
    await screen.findByRole('button', { name: 'Yes, approve' });
    await press('Yes, approve');
    expect(await screen.findByRole('alert')).toHaveTextContent('Omar Zaki already decided this. Nothing more is needed from you.');
    rerender(element(approved(), jest.fn(), 1));
    expect(await screen.findByRole('heading', { level: 1, name: 'The certificate is being made' })).toBeInTheDocument();
    expect(screen.getByRole('status')).toHaveTextContent('Omar Zaki already decided this. Nothing more is needed from you.');
  });

  it('returns it with a question', async () => {
    mockSearch = 'at=return';
    render(element());
    await screen.findByRole('heading', { level: 1, name: 'What do you need from Rana Coordinator?' });
    await press('Return to Rana Coordinator');
    expect(screen.getByRole('alert')).toHaveTextContent('Write what you need first.');
    await userEvent.setup().type(screen.getByLabelText('Your question or request'), 'Is it insured?');
    await press('Return to Rana Coordinator');
    expect(await screen.findByRole('heading', { level: 1, name: 'Returned to Rana Coordinator' })).toBeInTheDocument();
    expect(posted('/actions')).toEqual([{ action: 'returned', note: 'Is it insured?', seen: 4 }]);
  });

  it('refuses only with a reason, after the exact email', async () => {
    mockSearch = 'at=refuse';
    const shown = render(element());
    await screen.findByRole('heading', { level: 1, name: 'Why do you refuse it?' });
    await press('Check before refusing');
    expect(screen.getByRole('alert')).toHaveTextContent('Give a reason first.');
    await userEvent.setup().type(screen.getByLabelText('The reason'), 'The risk is too high.');
    await press('Check before refusing');
    expect(mockRouter.push).toHaveBeenCalledWith(`${BASE}?at=refusecheck`);
    mockSearch = 'at=refusecheck';
    shown.rerender(element());
    const mail = within(document.querySelector<HTMLElement>('[data-slot="review-email"]')!);
    for (const words of ['Not approved: Ethics form', 'Hello Huda Saleh, the centre decided.', 'The risk is too high.', 'The decision itself', 'See what you sent']) expect(mail.getByText(words)).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Don’t refuse, go back' })).toHaveAttribute('href', `${BASE}?at=decide`);
    expect(posted('/actions')).toEqual([]);
    await press('Refuse for good');
    expect(await screen.findByRole('heading', { level: 1, name: 'The application is refused' })).toBeInTheDocument();
    expect(posted('/actions')).toEqual([{ action: 'acknowledged', verdict: 'rejected', note: 'The risk is too high.', seen: 4 }]);
  });
});

describe('the certificate', () => {
  /** Opened in a later visit: it asks at once, and only an answer closes it. */
  async function toTell(onChanged = jest.fn()) {
    mockSearch = 'at=paper';
    const shown = render(element(approved(), onChanged));
    await screen.findByRole('alertdialog', { name: 'Is the certificate printed and signed?' });
    await userEvent.setup().keyboard('{Escape}');
    expect(screen.getByRole('alertdialog')).toBeInTheDocument();
    await press('Save');
    expect(screen.getByRole('alert')).toHaveTextContent('Choose one first.');
    await choose('Yes, printed and signed');
    await press('Save');
    await waitFor(() => expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument());
    expect(screen.getByText('The certificate is printed and signed.')).toBeInTheDocument();
    expect(screen.getByText(/^Amal Najjar, /)).toBeInTheDocument();
    expect(posted('/certificate/paper')).toEqual([{ printed: true, signed: true }]);
    expect(posted('/certificate')).toEqual([]);
    expect(mockRouter.push).not.toHaveBeenCalled();
    return shown;
  }

  it('goes back to the list when it waits, with why', async () => {
    mockSearch = 'at=paper';
    render(element(approved()));
    await screen.findByRole('alertdialog');
    await choose('Not printed yet');
    await press('Save');
    expect(screen.getByRole('alert')).toHaveTextContent('Choose why first.');
    for (const why of ['A printing problem', 'I’m not at the office now', 'Another reason']) expect(screen.getByRole('radio', { name: why })).toBeInTheDocument();
    await choose('Another reason');
    await press('Save');
    expect(screen.getByRole('alert')).toHaveTextContent('Write the reason first.');
    await userEvent.setup().type(screen.getByLabelText('What is the reason?'), 'The stamp is missing.');
    await press('Save');
    await waitFor(() => expect(mockRouter.push).toHaveBeenCalledWith('/admin/reviews'));
    expect(posted('/certificate/paper')).toEqual([{ printed: false, signed: false, reason: 'other', note: 'The stamp is missing.' }]);
  });

  it('asks before they leave or tell the applicant, and not when it was answered', async () => {
    const said = { printed: true, signed: false, reason: 'away', note: null, at: '2026-12-20 09:00:00', by: 'Amal Najjar' };
    answers['/certificate'] = () => json({ data: { ...certificate, paper: said } });
    mockSearch = 'at=paper';
    render(element(approved()));
    expect(await screen.findByText('Printed, not signed yet: not at the office')).toBeInTheDocument();
    expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument();
    await press('Do this later');
    expect(await screen.findByRole('alertdialog')).toBeInTheDocument();
    expect(screen.getByRole('radio', { name: 'Printed, not signed yet' })).toBeChecked();
    expect(screen.getByRole('radio', { name: 'I’m not at the office now' })).toBeChecked();
    await choose('Yes, printed and signed');
    await press('Save');
    await waitFor(() => expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument());
    expect(screen.getByRole('link', { name: 'Do this later' })).toHaveAttribute('href', '/admin/reviews');
  });

  it('opens with what the button says, not with an older answer', async () => {
    const said = { printed: false, signed: false, reason: 'away', note: null, at: '2026-12-20 09:00:00', by: 'Amal Najjar' };
    answers['/certificate'] = () => json({ data: { ...certificate, paper: said } });
    mockSearch = 'at=paper';
    render(element(approved()));
    await screen.findByText('Not printed yet: not at the office');
    await press('It is printed and signed');
    expect(await screen.findByRole('radio', { name: 'Yes, printed and signed' })).toBeChecked();
    await press('Save');
    await waitFor(() => expect(posted('/certificate/paper')).toEqual([{ printed: true, signed: true }]));
  });

  it('is printed, signed and told about on one page', async () => {
    await toTell();
    const where = screen.getByLabelText('3. Where can the applicant collect it?');
    expect(where).toHaveValue(PLACE);
    expect(screen.getByText(/Huda Saleh gets this in an email\. The certificate itself is not in the email\./)).toBeInTheDocument();
    await userEvent.setup().clear(where);
    await press('Tell Huda Saleh it is ready');
    expect(screen.getByRole('alert')).toHaveTextContent('Write where it can be collected.');
    await userEvent.setup().type(where, 'Room 4.');
    expect(posted('/certificate')).toEqual([]);
    await press('Tell Huda Saleh it is ready');
    expect(await screen.findByRole('heading', { level: 1, name: 'Huda Saleh is told' })).toBeInTheDocument();
    expect(posted('/certificate')).toEqual([{ place: 'Room 4.', seen: 4 }]);
  });

  it('says who was first when somebody else told them', async () => {
    const onChanged = jest.fn();
    const shown = await toTell(onChanged);
    answers['/certificate'] = (init) => (init?.method === 'POST' ? json({ error: 'The applicant was already told by Rana Coordinator.' }, 409) : json({ data: certificate }));
    await press('Tell Huda Saleh it is ready');
    expect(await screen.findByRole('alert')).toHaveTextContent('The applicant was already told by Rana Coordinator.');
    expect(onChanged).toHaveBeenCalledTimes(1);
    shown.rerender(element(approved({ can_tell: false, told_at: '2026-12-22 08:00:00', told_by: 11, place: PLACE })));
    expect(await screen.findByRole('heading', { level: 1, name: 'The applicant knows the certificate is ready' })).toBeInTheDocument();
    expect(screen.getByText(/^Rana Coordinator told them on /)).toBeInTheDocument();
    expect(screen.getByText(PLACE)).toBeInTheDocument();
  });

  it('is asked for again after a reload, and says when it is still being made or failed', async () => {
    mockSearch = 'at=tell';
    const { unmount } = render(element(approved()));
    expect(await screen.findByRole('alertdialog')).toBeInTheDocument();
    unmount();
    answers['/certificate'] = () => json({ data: { ...certificate, document: 'waiting' } });
    const again = render(element(approved()));
    expect(await screen.findByRole('heading', { level: 1, name: 'The certificate is being made' })).toBeInTheDocument();
    expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument();
    again.unmount();
    answers['/certificate'] = () => json({ data: { ...certificate, document: 'failed' } });
    render(element(approved()));
    expect(await screen.findByText(/^Whity could not make the certificate\./)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Print the certificate' })).not.toBeInTheDocument();
  });

  it('is the first page for whoever signs, and nobody else’s', async () => {
    const { unmount } = render(element(approved()));
    expect(await screen.findByText('Print the certificate and sign it')).toBeInTheDocument();
    unmount();
    mockSearch = 'at=paper';
    render(element(approved({ can_tell: false })));
    expect(await screen.findByText('Approved. The applicant is told when the signed certificate is ready.')).toBeInTheDocument();
    expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument();
  });

  it('shows the days the applicant wrote when the document shows others', () => {
    const nameOf = () => 'Rana Coordinator';
    const dates = { start: { wrote: '2026-10-01', printed: '2027-01-02' }, end: null };
    const { rerender } = render(<CertificateNotice route={approved({ dates })} nameOf={nameOf} />);
    expect(screen.getByText(/^Start: the applicant wrote .*2026.* The document shows .*2027/)).toBeInTheDocument();
    expect(screen.queryByText(/^End:/)).not.toBeInTheDocument();
    rerender(<CertificateNotice route={approved({ dates: null })} nameOf={nameOf} />);
    expect(screen.queryByText(/the applicant wrote/)).not.toBeInTheDocument();
  });

  it('opens where the easy pages are off, from a line on the ordinary page', () => {
    const off = { ...approved(), guided: false };
    expect(certificateRoute(view(off))).toBe(off);
    expect(certificateRoute(view(route()))).toBeNull();
    const nameOf = () => 'Rana Coordinator';
    const { container, rerender } = render(<CertificateNotice route={off} nameOf={nameOf} />);
    expect(screen.getByRole('link', { name: 'Go to the certificate' })).toHaveAttribute('href', `${BASE}?at=paper`);
    rerender(<CertificateNotice route={approved({ can_tell: false })} nameOf={nameOf} />);
    expect(screen.queryByRole('link')).not.toBeInTheDocument();
    rerender(<CertificateNotice route={route()} nameOf={nameOf} />);
    expect(container).toBeEmptyDOMElement();
  });
});
