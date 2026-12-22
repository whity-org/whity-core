/**
 * WHIT-1762: the owner's numbers and the reminder switch, and the way back to a form
 * opened signed out from an email.
 */
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { UnfinishedCard, UnfinishedReminders } from '../../packages/features/src/forms/unfinished-forms';
import type { FormsScreenEnv } from '@whity/features/forms';
import { formIdFromPath, signInForFormPage } from '@/lib/form-return';

const SUMMARY = {
  total: 3,
  steps: [
    { key: 'about', title: { en: 'About you' }, count: 0 },
    { key: 'files', title: { en: 'Attachments' }, count: 2 },
  ],
  review: 1,
  can_remind: 2,
};

function env(summary: unknown): FormsScreenEnv {
  return {
    transport: { request: async () => (summary === null ? { status: 404, body: null } : { status: 200, body: { data: summary } }) },
    notify: jest.fn(),
    navigate: jest.fn(),
  } as unknown as FormsScreenEnv;
}

describe('the numbers', () => {
  it('say how many started and where they stopped', async () => {
    render(<UnfinishedCard env={env(SUMMARY)} formId={7} />);
    expect(await screen.findByText('Started, not sent: 3')).toBeInTheDocument();
    expect(screen.getByText('Attachments')).toBeInTheDocument();
    expect(screen.getByText('Review, before sending')).toBeInTheDocument();
    expect(screen.queryByText('About you')).not.toBeInTheDocument();
  });

  it('show nothing from a server without them', async () => {
    const { container } = render(<UnfinishedCard env={env(null)} formId={7} />);
    await waitFor(() => expect(container).toBeEmptyDOMElement());
  });
});

describe('the switch', () => {
  it('says how many already started, and leaves them out unless chosen', async () => {
    const onChange = jest.fn();
    render(<UnfinishedReminders env={env(SUMMARY)} formId={7} on={false} disabled={false} onChange={onChange} />);
    await screen.findByText('Started and not sent now: 3.');
    await userEvent.click(screen.getByRole('switch', { name: 'Remind them to finish it' }));
    expect(onChange).not.toHaveBeenCalled();
    await userEvent.click(await screen.findByRole('button', { name: 'Turn on' }));
    expect(onChange).toHaveBeenLastCalledWith({ draft_reminders: true });

    await userEvent.click(screen.getByRole('switch', { name: 'Remind them to finish it' }));
    await userEvent.click(await screen.findByRole('checkbox', { name: /Also remind those who already started \(2\)/ }));
    await userEvent.click(screen.getByRole('button', { name: 'Turn on' }));
    expect(onChange).toHaveBeenLastCalledWith({ draft_reminders: true, remind_started: true });
  });

  it('turns off at once', async () => {
    const onChange = jest.fn();
    render(<UnfinishedReminders env={env(SUMMARY)} formId={7} on disabled={false} onChange={onChange} />);
    await userEvent.click(screen.getByRole('switch', { name: 'Remind them to finish it' }));
    expect(onChange).toHaveBeenCalledWith({ draft_reminders: false });
  });
});

describe('the way back to a form', () => {
  const slug = 'ab12'.repeat(16);

  it('keeps the form, its link and a change that was asked for', () => {
    expect(signInForFormPage('/forms/7', `?form=${slug}`)).toBe(`/login?form=${slug}&next=%2Fforms%2F7`);
    expect(signInForFormPage('/forms/7', '')).toBe('/login?next=%2Fforms%2F7');
    expect(signInForFormPage('/forms/7', '?edit=12')).toBe('/login?next=%2Fforms%2F7%3Fedit%3D12');
  });

  it('is only ever a form', () => {
    expect(signInForFormPage('/dashboard', `?form=${slug}`)).toBeNull();
    expect(signInForFormPage('/forms/7', '?edit=//evil.test')).toBeNull();
    expect(formIdFromPath('/forms/7?edit=12')).toBe(7);
    expect(formIdFromPath('/forms/7?next=/x')).toBeNull();
    expect(formIdFromPath('//evil.test/forms/7')).toBeNull();
  });
});
