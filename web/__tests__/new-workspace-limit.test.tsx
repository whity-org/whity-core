import '@testing-library/jest-dom';
import { fireEvent, render, screen } from '@testing-library/react';
import NewWorkspacePage from '@/app/(protected)/workspaces/new/page';

/** The limit counts free and trial workspaces only, and the page says so (WHIT-1817). */

let createState: Record<string, unknown> | null = null;
const mockPost = jest.fn();

jest.mock('@/lib/use-workspace-create', () => ({
  useWorkspaceCreateState: () => createState,
  invalidateWorkspaceCreateState: () => {
    createState = null;
  },
}));
jest.mock('@/lib/api/client', () => ({ api: { POST: (...args: unknown[]) => mockPost(...args) } }));
jest.mock('next/navigation', () => ({ useRouter: () => ({ push: jest.fn() }) }));
jest.mock('@/lib/auth-context', () => ({ useAuth: () => ({ switchTenant: jest.fn() }) }));
jest.mock('@/lib/navigation-context', () => ({ useNavigation: () => ({ refresh: jest.fn() }) }));
jest.mock('@/lib/branding-context', () => ({ useHomePath: () => '/dashboard' }));

const state = { allowed: true, reason: null, owned: 4, counted: 2, limit: 3, next_plan: null };

test('at the limit it gives the counted workspaces, not all the owned ones', () => {
  createState = { ...state, allowed: false, reason: 'limit_reached', owned: 5, counted: 3 };
  render(<NewWorkspacePage />);

  const said = screen.getByTestId('workspace-new-limit');
  expect(said).toHaveTextContent('Free or trial workspaces you own: 3.');
  expect(said).toHaveTextContent('Paid workspaces don’t count.');
});

test('a refusal on creating shows its own numbers while the state is read again', async () => {
  createState = state;
  mockPost.mockResolvedValue({
    error: { details: { code: 'limit_reached', counted: 3, limit: 3 } },
    response: { status: 409 },
  });
  render(<NewWorkspacePage />);
  fireEvent.change(screen.getByLabelText('Workspace name'), { target: { value: 'Example Cafe' } });
  fireEvent.submit(screen.getByTestId('workspace-new-form'));

  expect(await screen.findByTestId('workspace-new-limit')).toHaveTextContent(/you own: 3\. This .+ allows 3\./);
});
