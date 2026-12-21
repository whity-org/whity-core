import { useState } from 'react';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { ResponsePage, type FormsScreenEnv } from '@whity/features/forms';
import { PaperFormCard } from '@/app/(protected)/admin/document-themes/paper-form-card';
import { changedKeys, withFormPart, withPrintPart, type FormSchema, type ThemeTokens } from '@/app/(protected)/admin/document-themes/model';
import { isResponsePath } from '@/lib/response-path';
import SCHEMA from '@/components/documents/document-theme-schema.fixture.json';

/** WHIT-1708: what an official paper form sets, and the page its QR code opens. */
const form = SCHEMA.form as unknown as FormSchema;

function Card({ onTokens }: { onTokens: (t: ThemeTokens) => void }) {
  const [tokens, setTokens] = useState<ThemeTokens>({ form: { questions: 'paper', prints: { 'form:leave': { control: ['HR-1'] } } } });
  const [chosen, setChosen] = useState('');
  return (
    <PaperFormCard
      schema={form}
      tokens={tokens}
      disabled={false}
      ar={false}
      targets={{
        forms: [
          { key: 'form:supplier', name: 'Supplier form' },
          { key: 'form:leave', name: 'Leave request' },
        ],
        templates: [{ key: 'template:5', name: 'Invoice' }],
      }}
      chosen={chosen}
      onChoose={setChosen}
      onChange={(next) => {
        setTokens(next);
        onTokens(next);
      }}
    />
  );
}

describe('the official form card', () => {
  it('stores the department for the theme, and control lines and the stamp for one form', async () => {
    let last: ThemeTokens = {};
    const user = userEvent.setup();
    render(<Card onTokens={(t) => (last = t)} />);

    await user.type(screen.getByRole('textbox', { name: 'Department, under the logo (English)' }), 'HR');
    expect(screen.queryByRole('textbox', { name: 'Control line 2' })).not.toBeInTheDocument();
    await user.click(screen.getByRole('combobox', { name: 'Details of one document' }));
    await user.click(await screen.findByRole('option', { name: 'Form: Supplier form' }));
    expect(screen.getByRole('textbox', { name: 'Control line 1' })).toHaveValue('');
    await user.type(screen.getByRole('textbox', { name: 'Control line 2' }), 'R1');
    await user.click(screen.getByRole('checkbox', { name: 'Print the stamp on this document' }));
    const leave = { 'form:leave': { control: ['HR-1'] } };
    expect(last.form).toEqual({ questions: 'paper', department: { en: 'HR' }, prints: { ...leave, 'form:supplier': { control: ['', 'R1', ''], stamp: true } } });

    await user.clear(screen.getByRole('textbox', { name: 'Department, under the logo (English)' }));
    await user.clear(screen.getByRole('textbox', { name: 'Control line 2' }));
    await user.click(screen.getByRole('checkbox', { name: 'Print the stamp on this document' }));
    expect(last.form).toEqual({ questions: 'paper', prints: leave });
    expect(screen.getByRole('button', { name: 'Add a stamp' })).toBeEnabled();
  });

  it.each([
    ['Certificate of approval', 'certificate'],
    ['Template: Invoice', 'template:5'],
  ])('sets the stamp and control lines of %s, which has no office box', async (option, key) => {
    let last: ThemeTokens = {};
    const user = userEvent.setup();
    render(<Card onTokens={(t) => (last = t)} />);
    await user.click(screen.getByRole('combobox', { name: 'Details of one document' }));
    await user.click(await screen.findByRole('option', { name: option }));
    expect(screen.queryByRole('textbox', { name: /Committee/ })).not.toBeInTheDocument();
    await user.click(screen.getByRole('checkbox', { name: 'Print the stamp on this document' }));
    expect(last.form?.prints).toEqual({ 'form:leave': { control: ['HR-1'] }, [key]: { stamp: true } });
  });

  it('names a changed part for the save bar', () => {
    const draft = withPrintPart(withFormPart({}, 'answerColor', '#0070C0'), 'form:a', 'control', ['F-1']);
    expect(changedKeys({}, draft, { tokens: [], form })).toEqual(['form.answerColor', 'form.prints']);
  });
});

describe('the page a printout’s QR code opens', () => {
  const env = (allow: 'mine' | 'reader' | 'none'): FormsScreenEnv => ({
    notify: jest.fn(),
    navigate: jest.fn(),
    transport: {
      request: async (_method: string, path: string) => {
        const mine = path.startsWith('/api/v1/me/');
        if ((mine && allow === 'mine') || (!mine && allow === 'reader')) {
          return { status: 200, body: { data: { id: 7, form_id: 1, reference: 'SUP-7', data: { name: 'Sunrise Foods' }, submitted_at: '2026-11-05T08:00:00Z', state: 'not routed', fields: [{ field_key: 'name', field_type: 'text', label: { en: 'Company' }, options: [], validation: [] }], files: [] } } };
        }
        return { status: 404, body: { error: 'Submission not found' } };
      },
    },
  });

  it.each(['mine', 'reader'] as const)('shows the response to its sender and to a reader (%s)', async (who) => {
    render(<ResponsePage env={env(who)} submissionId={7} home="/dashboard" />);
    expect(await screen.findByText('Sunrise Foods')).toBeInTheDocument();
  });

  it('tells anybody else only that they can’t open it', async () => {
    render(<ResponsePage env={env('none')} submissionId={7} home="/dashboard" />);
    expect(await screen.findByText('You can’t open this response')).toBeInTheDocument();
    expect(screen.queryByText('Sunrise Foods')).not.toBeInTheDocument();
  });

  it('comes back after the sign-in to that page only', () => {
    expect(isResponsePath('/forms/responses/7')).toBe(true);
    for (const path of ['/forms/responses/', '/forms/responses/7/x', '//evil.example/forms/responses/7', '/forms/responses/0', null]) {
      expect(isResponsePath(path)).toBe(false);
    }
  });
});
