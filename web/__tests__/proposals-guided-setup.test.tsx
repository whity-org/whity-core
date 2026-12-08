/**
 * Guided setup on the web (WHIT-1488, design section 44 §12 P6): the questions
 * one at a time, with Back keeping what was chosen; the customer's public page,
 * which answers once and says what happens next; the team answering them, or
 * sending them, when starting a proposal; and a template's questions page.
 */

import React, { Suspense } from 'react';
import { act, fireEvent, render, screen, within } from '@testing-library/react';

const push = jest.fn();
jest.mock('next/navigation', () => ({
  useRouter: () => ({ push, replace: jest.fn() }),
  useSearchParams: () => new URLSearchParams('customer=41'),
}));
jest.mock('@/lib/toast-context', () => ({ useToast: () => ({ addToast: jest.fn() }) }));
jest.mock('@/lib/branding-context', () => ({ useWorkspaceCurrency: () => 'JOD' }));
jest.mock('@/lib/auth-context', () => ({ useAuth: () => ({ user: null, isLoading: false }) }));
jest.mock('@whity/features/i18n', () => ({
  ...jest.requireActual('@whity/features/i18n'),
  useCurrentLanguage: () => ({ currentLanguage: 'en', availableLanguages: [], isLoading: false, error: null, setLanguage: jest.fn() }),
}));
// The shell (logo, language switcher) is the booking page's, tested there.
jest.mock('@/components/auth/public-shell', () => ({ PublicShell: ({ children }: { children: React.ReactNode }) => <main>{children}</main> }));
jest.mock('@whity/ui/lottie', () => ({ Lottie: ({ name }: { name: string }) => <div data-testid="scene">{name}</div> }));
jest.mock('@/lib/proposals/question-scenes', () => ({ QUESTION_SCENES: [], questionScene: (key: string | null) => (key === 'delivery' ? 'setup-done' : null) }));

let permissions: string[] = [];
jest.mock('@/hooks/useCapabilities', () => ({
  useCapabilities: () => ({ has: (p: string) => permissions.includes(p), hasPermission: (p: string) => permissions.includes(p), loading: false }),
}));

const GET = jest.fn();
const POST = jest.fn();
const PATCH = jest.fn();
jest.mock('@/lib/api/client', () => ({ api: { GET: (...a: unknown[]) => GET(...a), POST: (...a: unknown[]) => POST(...a), PATCH: (...a: unknown[]) => PATCH(...a) } }));
jest.mock('@/lib/contacts/api', () => ({ contactsApi: { list: async () => ({ data: [{ id: 41, name: 'Example Bakery' }] }) } }));

import PublicQuestionsPage from '@/app/proposal-questions/[token]/page';
import NewProposalPage from '@/app/(protected)/sales/proposals/new/page';
import TemplateQuestionsPage from '@/app/(protected)/sales/settings/catalog/[id]/templates/[templateId]/page';
import { SentQuestions, SetupAnswers } from '@/components/proposals/sent-questions';

const TOKEN = 'ab'.repeat(32);
const ok = (data: unknown, status = 200) => ({ data, error: undefined, response: new Response(null, { status }) });
const no = (status: number, code = '') => ({ data: undefined, error: { error: 'No', details: { code } }, response: new Response(null, { status }) });

const questions = [
  {
    key: 'q1',
    text: { en: 'How do customers get their order?' },
    hint: {},
    kind: 'one',
    required: true,
    animation: 'delivery',
    answers: [
      { key: 'a1', text: { en: 'They pick it up' }, hint: {}, add: [], remove: [] },
      { key: 'a2', text: { en: 'We deliver it' }, hint: { en: 'With your own drivers' }, add: ['driver'], remove: ['pickup'] },
    ],
  },
  {
    key: 'extras',
    text: { en: 'What else do you need?' },
    hint: {},
    kind: 'several',
    required: false,
    animation: null,
    answers: [
      { key: 'menu', text: { en: 'A menu page' }, hint: {}, add: ['menu'], remove: [] },
      { key: 'map', text: { en: 'A live map' }, hint: {}, add: ['map'], remove: [] },
    ],
  },
];
const page = (over: Record<string, unknown> = {}) => ({
  status: 'open',
  title: 'Ordering app',
  language: 'en',
  contact_name: 'Ibrahim Mansour',
  expires_at: '2026-12-17 09:00:00',
  version: 'v1',
  questions,
  workspace: { name: 'Example Studio', brand: null },
  ...over,
});
const option = (id: number, key: string, name: string) => ({ id, key, group_id: 1, position: id, archived_at: null, draft: null, current: { names: { en: name }, name } });
const catalog = {
  id: 2,
  name: 'Apps',
  names: { en: 'Apps' },
  currency: 'JOD',
  archived_at: null,
  groups: [],
  options: [option(1, 'driver', 'Driver app'), option(2, 'pickup', 'Pickup'), option(3, 'menu', 'Menu page'), option(4, 'map', 'Live map')],
  templates: [{ id: 5, catalog_id: 2, name: 'Bakery app', names: { en: 'Bakery app' }, picks: [], valid_days: 10, archived_at: null, questions }],
};

async function show(element: React.ReactElement) {
  await act(async () => {
    render(<Suspense fallback={null}>{element}</Suspense>);
  });
}
const click = async (element: HTMLElement) => {
  await act(async () => void fireEvent.click(element));
};
const next = () => click(screen.getByTestId('guided-next'));

beforeEach(() => {
  permissions = ['proposals:read', 'proposals:write', 'proposals:catalog'];
  push.mockReset();
  GET.mockReset();
  POST.mockReset();
  PATCH.mockReset();
});

describe('the customer', () => {
  const open = async (data: unknown) => {
    GET.mockResolvedValue(data);
    await show(<PublicQuestionsPage params={Promise.resolve({ token: TOKEN })} />);
  };
  const answerAll = async () => {
    await click(screen.getByRole('radio', { name: /We deliver it/ }));
    await next();
    await click(screen.getByRole('checkbox', { name: /A live map/ }));
    await next();
  };

  it('answers one question at a time, and Back keeps what was chosen', async () => {
    await open(ok({ data: page() }));
    expect(screen.getByText('Step 1 of 3')).toBeInTheDocument();
    expect(screen.getByTestId('scene')).toHaveTextContent('setup-done');
    await next();
    expect(screen.getByText('Choose an answer to go on.')).toBeInTheDocument();
    await answerAll();
    expect(screen.getByRole('heading', { name: 'Who is answering?' })).toHaveFocus();

    await click(screen.getByRole('button', { name: 'Back' }));
    expect(screen.queryByTestId('scene')).not.toBeInTheDocument();
    expect(screen.getByRole('checkbox', { name: /A live map/ })).toBeChecked();
    await next();

    await next();
    expect(screen.getByText('Write your name.')).toBeInTheDocument();
    expect(POST).not.toHaveBeenCalled();
    fireEvent.change(screen.getByLabelText('Your name'), { target: { value: 'Ibrahim Mansour' } });
    POST.mockResolvedValue(ok({ data: page({ status: 'answered', questions: [] }) }));
    await next();
    expect(POST).toHaveBeenCalledWith('/api/v1/public/proposal-questions/{token}', {
      params: { path: { token: TOKEN } },
      body: { version: 'v1', answers: { q1: ['a2'], extras: ['map'] }, name: 'Ibrahim Mansour', note: '' },
    });
    expect(screen.getByText('Thank you, your answers are in')).toBeInTheDocument();
    expect(screen.getByText(/Example Studio will prepare your proposal/)).toBeInTheDocument();
  });

  it('sees the questions as they are now when they changed meanwhile', async () => {
    await open(ok({ data: page() }));
    await answerAll();
    fireEvent.change(screen.getByLabelText('Your name'), { target: { value: 'Ibrahim Mansour' } });
    POST.mockResolvedValue(no(409, 'questions_changed'));
    GET.mockResolvedValue(ok({ data: page({ version: 'v2', questions: [questions[1]] }) }));
    await next();
    expect(screen.getByText(/The questions changed while you were answering/)).toBeInTheDocument();
    expect(screen.getByText('Step 1 of 2')).toBeInTheDocument();
  });

  it('is told what to do when the link opens nothing', async () => {
    await open(no(404));
    expect(screen.getByText('This link doesn’t open any questions')).toBeInTheDocument();
    expect(screen.getByText(/Ask the business that sent it for a new one/)).toBeInTheDocument();
  });
});

describe('the team', () => {
  const start = async () => {
    GET.mockImplementation(async (path: string) => (path === '/api/v1/proposals' ? ok({ data: [], total: 0 }) : path === '/api/v1/proposals/catalogs' ? ok({ data: [catalog] }) : ok({ data: catalog })));
    await show(<NewProposalPage />);
    fireEvent.change(screen.getByLabelText('What it is for'), { target: { value: 'Ordering app' } });
  };

  it('answers the questions and opens the draft', async () => {
    await start();
    expect(screen.getByTestId('proposal-start-save')).toHaveTextContent('Go to the questions');
    await click(screen.getByTestId('proposal-start-save'));
    expect(POST).not.toHaveBeenCalled();
    await click(screen.getByRole('radio', { name: /They pick it up/ }));
    await next();
    POST.mockResolvedValue(ok({ data: { id: 70 }, skipped: [] }, 201));
    await next();
    expect(POST).toHaveBeenCalledWith('/api/v1/proposals', { body: expect.objectContaining({ template_id: 5, contact_id: 41, title: 'Ordering app', answers: { q1: ['a1'] } }) });
    expect(push).toHaveBeenCalledWith('/sales/proposals/70');
  });

  it('sends them to the customer instead, and shows the link once', async () => {
    await start();
    await click(screen.getByTestId('ask-customer'));
    POST.mockResolvedValue(ok({ data: { id: 3 }, link: `https://app.example.com/proposal-questions/${TOKEN}`, emailed: false }, 201));
    await click(screen.getByTestId('proposal-start-save'));
    expect(POST).toHaveBeenCalledWith('/api/v1/proposals/setups', { body: { template_id: 5, title: 'Ordering app', language: 'en', contact_id: 41 } });
    expect(screen.getByDisplayValue(`https://app.example.com/proposal-questions/${TOKEN}`)).toBeInTheDocument();
    await click(screen.getByRole('button', { name: 'Done' }));
    expect(push).toHaveBeenCalledWith('/sales/proposals');
  });

  it('starts without them', async () => {
    await start();
    await click(screen.getByTestId('ask-skip'));
    POST.mockResolvedValue(ok({ data: { id: 71 }, skipped: [] }, 201));
    await click(screen.getByTestId('proposal-start-save'));
    expect(POST.mock.calls[0][1].body).not.toHaveProperty('answers');
  });

  it('gives a new link to expired questions, and withdraws them after asking', async () => {
    const setup = { id: 3, title: 'Ordering app', template_names: {}, contact_name: 'Example Bakery', status: 'expired', expires_at: '2026-12-01 09:00:00' };
    GET.mockResolvedValue(ok({ data: [setup] }));
    await show(<SentQuestions canWrite />);
    expect(screen.getByText('Link expired')).toBeInTheDocument();
    POST.mockResolvedValue(ok({ data: setup, link: 'https://app.example.com/proposal-questions/new', emailed: false }));
    await click(screen.getByTestId('setup-link-3'));
    expect(screen.getByDisplayValue('https://app.example.com/proposal-questions/new')).toBeInTheDocument();
    await click(screen.getByRole('button', { name: 'Done' }));
    await click(screen.getByTestId('setup-withdraw-3'));
    expect(POST).toHaveBeenCalledTimes(1);
    GET.mockResolvedValue(ok({ data: [] }));
    await click(within(screen.getByRole('alertdialog')).getByRole('button', { name: 'Withdraw' }));
    expect(POST).toHaveBeenLastCalledWith('/api/v1/proposals/setups/{id}/withdraw', expect.objectContaining({ params: { path: { id: 3 } } }));
    expect(screen.queryByTestId('sent-questions')).not.toBeInTheDocument();
  });

  it('reads on the proposal what the customer answered', async () => {
    await show(
      <SetupAnswers
        setup={{
          answered_by: 'Ibrahim Mansour',
          note: 'We open in March.',
          skipped: ['Menu page'],
          questions: [
            { key: 'q1', text: { en: 'How do customers get their order?' }, answers: [{ key: 'a2', text: { en: 'We deliver it' } }] },
            { key: 'extras', text: { en: 'What else do you need?' }, answers: [] },
          ],
        }}
      />,
    );
    expect(screen.getByText(/By Ibrahim Mansour, from the link/)).toBeInTheDocument();
    expect(screen.getByText('We deliver it')).toBeInTheDocument();
    expect(screen.getByText('No answer')).toBeInTheDocument();
    expect(screen.getByText(/These could not be added.*Menu page/)).toBeInTheDocument();
  });
});

describe('a template’s questions', () => {
  const open = async () => {
    GET.mockResolvedValue(ok({ data: catalog }));
    await show(<TemplateQuestionsPage params={Promise.resolve({ id: '2', templateId: '5' })} />);
  };

  it('say what each answer does, and can be moved', async () => {
    await open();
    expect(screen.getByText('Adds Driver app · Takes out Pickup')).toBeInTheDocument();
    expect(screen.getByText('Changes nothing')).toBeInTheDocument();
    PATCH.mockResolvedValue(ok({ data: { ...catalog.templates[0], questions: [questions[1], questions[0]] } }));
    await click(screen.getByRole('button', { name: 'Move down: How do customers get their order?' }));
    expect(PATCH).toHaveBeenCalledWith('/api/v1/proposals/templates/{id}', { params: { path: { id: 5 } }, body: { questions: [questions[1], questions[0]] } });
    expect(within(screen.getByTestId('question-0')).getByText('What else do you need?')).toBeInTheDocument();
  });

  it('are changed with their keys kept, and an empty answer is asked about', async () => {
    await open();
    await click(within(screen.getByTestId('question-0')).getByRole('button', { name: 'Change' }));
    await click(screen.getByTestId('answer-new'));
    await click(screen.getByTestId('question-dialog-save'));
    expect(screen.getByText('Write every answer, or remove the empty ones.')).toBeInTheDocument();
    fireEvent.change(screen.getByLabelText('Answer 3, English'), { target: { value: 'Both' } });
    PATCH.mockResolvedValue(ok({ data: catalog.templates[0] }));
    await click(screen.getByTestId('question-dialog-save'));
    const saved = PATCH.mock.calls[0][1].body.questions;
    expect(saved).toHaveLength(2);
    expect(saved[0].key).toBe('q1');
    expect(saved[0].answers).toEqual([
      { key: 'a1', text: { en: 'They pick it up' }, hint: {}, add: [], remove: [] },
      { key: 'a2', text: { en: 'We deliver it' }, hint: { en: 'With your own drivers' }, add: ['driver'], remove: ['pickup'] },
      { text: { en: 'Both' }, hint: {}, add: [], remove: [] },
    ]);
  });

  it('are only read without the catalog permission', async () => {
    permissions = ['proposals:read'];
    await open();
    expect(screen.queryByTestId('question-new')).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Change' })).not.toBeInTheDocument();
  });
});
