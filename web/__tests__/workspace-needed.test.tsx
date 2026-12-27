import { act, render, screen } from '@testing-library/react';
import { WorkspaceNeeded } from '@/components/plugin/workspace-needed';
import { WORKSPACE_NEEDED_EVENT } from '@/lib/api/client';

describe('a plugin screen that needs a workspace (WHIT-1994)', () => {
  it('shows the screen until one of its calls says it needs a workspace, then the way there', () => {
    render(
      <WorkspaceNeeded>
        <p>The plugin</p>
      </WorkspaceNeeded>
    );
    expect(screen.getByText('The plugin')).toBeInTheDocument();

    act(() => void window.dispatchEvent(new CustomEvent(WORKSPACE_NEEDED_EVENT)));

    expect(screen.queryByText('The plugin')).not.toBeInTheDocument();
    expect(screen.getByRole('heading', { name: 'Open this in a workspace' })).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'My workspaces' })).toHaveAttribute('href', '/workspaces');
  });
});
