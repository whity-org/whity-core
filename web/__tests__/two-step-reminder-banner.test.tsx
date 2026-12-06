import React from 'react';
import { render, screen } from '@testing-library/react';
import { TwoStepReminderBanner } from '@/components/auth/two-step-reminder-banner';

/**
 * WC-525: while a two-step rule's grace period runs, the app says by when and
 * links to setting up the authenticator.
 */
let deadline: number | null = null;
jest.mock('@/lib/auth-context', () => ({
  useAuth: () => ({ twoFactorEnrollmentDeadline: deadline }),
}));

describe('TwoStepReminderBanner', () => {
  test('says by when and links to the authenticator set-up', () => {
    deadline = Math.floor(Date.UTC(2026, 11, 20, 12) / 1000);
    render(<TwoStepReminderBanner />);

    expect(screen.getByTestId('two-step-reminder-banner')).toHaveTextContent('Set up two-step sign-in by');
    expect(screen.getByTestId('two-step-reminder-banner')).toHaveTextContent('2026');
    expect(screen.getByRole('link', { name: 'Set up authenticator' })).toHaveAttribute('href', '/settings/security');
  });

  test('shows nothing without a grace period', () => {
    deadline = null;
    render(<TwoStepReminderBanner />);

    expect(screen.queryByTestId('two-step-reminder-banner')).not.toBeInTheDocument();
  });
});
