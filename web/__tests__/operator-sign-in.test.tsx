import React from 'react';
import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import OperatorSignInPage from '@/app/operator-sign-in/page';
import { IdentityLinkCard } from '@/components/settings/identity-link-card';

/**
 * WHIT-1350: a platform operator with no Whity ID gets a one-time link from
 * the server, signs in with it, and links Whity ID in Settings › Security.
 */

let searchParams = new URLSearchParams();
jest.mock('next/navigation', () => ({
  useSearchParams: () => searchParams,
}));

jest.mock('@/lib/branding-context', () => ({
  useBranding: () => ({ siteName: 'Whity', logoWideUrl: null }),
}));

const post = jest.fn();
const get = jest.fn();
const del = jest.fn();
jest.mock('@/lib/api/client', () => ({
  api: {
    POST: (...args: unknown[]) => post(...args),
    GET: (...args: unknown[]) => get(...args),
    DELETE: (...args: unknown[]) => del(...args),
  },
}));

describe('the operator sign-in page', () => {
  beforeEach(() => {
    post.mockReset();
  });

  test('sends the token only when the operator presses the button, then clears it', async () => {
    window.history.replaceState(null, '', '/operator-sign-in#token=abc.def.ghi');
    post.mockResolvedValue({ data: { next: '/settings/security?link=whity_id' }, response: { ok: false, status: 410 } });
    render(<OperatorSignInPage />);

    expect(post).not.toHaveBeenCalled();
    fireEvent.click(await screen.findByRole('button', { name: 'Sign in' }));

    await waitFor(() => expect(post).toHaveBeenCalledWith('/api/v1/auth/operator-link', { body: { token: 'abc.def.ghi' } }));
    expect(window.location.hash).toBe('');
    expect(await screen.findByTestId('operator-sign-in-refused')).toBeInTheDocument();
  });

  test('says how to get a new link when there is no token', async () => {
    window.history.replaceState(null, '', '/operator-sign-in');
    render(<OperatorSignInPage />);

    expect(await screen.findByTestId('operator-sign-in-refused')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Sign in' })).not.toBeInTheDocument();
  });
});

describe('linking Whity ID in Settings › Security', () => {
  beforeEach(() => {
    get.mockReset();
    get.mockImplementation(async (path: string) =>
      path === '/api/v1/auth/sso/providers'
        ? { data: { data: [{ provider_key: 'whity_id', display_name: 'Whity ID' }] }, response: { ok: true } }
        : { data: { data: [] }, response: { ok: true } },
    );
  });

  test('offers to link the server provider, and nudges an operator who came in with a one-time link', async () => {
    searchParams = new URLSearchParams('link=whity_id');
    render(<IdentityLinkCard />);

    const link = await screen.findByRole('link', { name: /Link Whity ID/ });
    expect(link).toHaveAttribute('href', '/api/v1/auth/sso/whity_id/start?link=1');
    expect(screen.getByTestId('identity-link-operator')).toBeInTheDocument();
  });

  describe('on an address that belongs to one workspace (WHIT-2339)', () => {
    /** The workspace's own list, what may be linked, and what is linked already. */
    const answers = (own: unknown[], linkable: unknown[], linked: unknown[]) =>
      get.mockImplementation(async (path: string, options?: { params?: { query?: { link?: string } } }) => ({
        data: { data: path !== '/api/v1/auth/sso/providers' ? linked : options?.params?.query?.link === '1' ? linkable : own },
        response: { ok: true },
      }));
    const whityId = { provider_key: 'whity_id', display_name: 'Whity ID' };

    beforeEach(() => {
      searchParams = new URLSearchParams();
    });

    test('offers the server provider although the workspace lists none', async () => {
      answers([], [whityId], []);
      render(<IdentityLinkCard />);

      expect(await screen.findByRole('link', { name: /Link Whity ID/ })).toBeInTheDocument();
    });

    test('never offers the workspace’s own provider, which cannot be linked', async () => {
      answers([{ provider_key: 'acme', display_name: 'Acme' }], [whityId], []);
      render(<IdentityLinkCard />);

      await screen.findByRole('link', { name: /Link Whity ID/ });
      expect(screen.queryByText(/Link Acme/)).not.toBeInTheDocument();
    });

    test('an account linked through the workspace does not hide the server provider with the same key', async () => {
      answers(
        [{ provider_key: 'google', display_name: 'Acme Google' }],
        [{ provider_key: 'google', display_name: 'Google' }],
        [{ id: 1, provider_key: 'google', email: 'a@acme.test', from_workspace: true }],
      );
      render(<IdentityLinkCard />);

      expect(await screen.findByRole('link', { name: 'Link Google' })).toBeInTheDocument();
      expect(screen.getByText('Acme Google')).toBeInTheDocument();
    });

    test('an account linked at the server provider is not offered again', async () => {
      answers([], [whityId], [{ id: 1, provider_key: 'whity_id', email: 'a@acme.test', from_workspace: false }]);
      render(<IdentityLinkCard />);

      expect(await screen.findByText('Whity ID')).toBeInTheDocument();
      expect(screen.queryByRole('link')).not.toBeInTheDocument();
      expect(screen.queryByTestId('identity-link-stopped')).not.toBeInTheDocument();
    });

    it('says when AI apps can no longer use an account that was linked automatically, and offers linking it', async () => {
      answers([], [whityId], [{ id: 1, provider_key: 'whity_id', email: 'a@acme.test', from_workspace: false, stopped: true }]);
      render(<IdentityLinkCard />);

      expect(await screen.findByTestId('identity-link-stopped')).toHaveTextContent(/you must link it yourself/);
      expect(screen.getByRole('link', { name: 'Link Whity ID' })).toBeInTheDocument();
      expect(screen.getByRole('button', { name: 'Remove' })).toBeInTheDocument();
    });

    test('shows nothing when nothing may be linked', async () => {
      answers([{ provider_key: 'acme', display_name: 'Acme' }], [], []);
      const { container } = render(<IdentityLinkCard />);

      await waitFor(() => expect(get).toHaveBeenCalledTimes(3));
      await waitFor(() => expect(container).toBeEmptyDOMElement());
    });
  });

  describe('with two services (WHIT-2344)', () => {
    let linked: unknown[] = [];
    beforeEach(() => {
      linked = [];
      del.mockReset();
      del.mockResolvedValue({ response: { status: 204 } });
      get.mockImplementation(async (path: string) => ({
        data: {
          data:
            path === '/api/v1/auth/sso/providers'
              ? [
                  { provider_key: 'whity_id', display_name: 'Orbit', display_names: { ar: 'مدار' } },
                  { provider_key: 'google', display_name: 'Google' },
                ]
              : linked,
        },
        response: { ok: true },
      }));
    });
    const row = (id: number, key: string) => ({ id, provider_key: key, email: `${key}@example.test`, from_workspace: false });

    test('offers both, and the other one once one is linked', async () => {
      searchParams = new URLSearchParams();
      const { unmount } = render(<IdentityLinkCard />);
      expect((await screen.findAllByRole('link')).map((a) => a.getAttribute('href'))).toEqual([
        '/api/v1/auth/sso/whity_id/start?link=1',
        '/api/v1/auth/sso/google/start?link=1',
      ]);
      unmount();

      linked = [row(1, 'whity_id')];
      render(<IdentityLinkCard />);
      expect((await screen.findAllByRole('link')).map((a) => a.textContent)).toEqual(['Link Google']);
    });

    test.each([
      ['linked', 'google', 'Google is linked. You can now sign in with it too.'],
      ['failed', 'whity_id', 'Orbit wasn’t linked. Try again.'],
      ['already_linked', 'google', 'You already have an account at Google linked.'],
      // An older server doesn't say which, and a made-up one is never repeated.
      ['linked', null, 'Linked. From now on, sign in with it.'],
      ['linked', '<b>x</b>', 'Linked. From now on, sign in with it.'],
    ])('the result %s for %s names the right service', async (outcome, provider, words) => {
      searchParams = new URLSearchParams({ identity_link: outcome, ...(provider !== null && { provider }) });
      render(<IdentityLinkCard />);
      expect(await screen.findByTestId('identity-link-outcome')).toHaveTextContent(words);
    });

    test('removing one leaves the other and offers the removed one again', async () => {
      searchParams = new URLSearchParams();
      linked = [row(1, 'whity_id'), row(2, 'google')];
      render(<IdentityLinkCard />);
      await screen.findByText('Google');
      expect(screen.queryByRole('link')).not.toBeInTheDocument();

      fireEvent.click(screen.getAllByRole('button', { name: 'Remove' })[0]!);
      expect(await screen.findByRole('link', { name: 'Link Orbit' })).toBeInTheDocument();
      expect(del).toHaveBeenCalledWith('/api/v1/me/identities/{id}', { params: { path: { id: 1 } } });
      expect(screen.getByText('google@example.test')).toBeInTheDocument();
      expect(screen.getAllByRole('button', { name: 'Remove' })).toHaveLength(1);
    });
  });

  describe('when the operator keeps the provider for AI apps only (WHIT-2339)', () => {
    beforeEach(() => {
      get.mockImplementation(async (path: string, options?: { params?: { query?: { link?: string } } }) => ({
        data:
          path === '/api/v1/auth/sso/providers' && options?.params?.query?.link === '1'
            ? { data: [{ provider_key: 'whity_id', display_name: 'Whity ID' }], link_only: true }
            : { data: [] },
        response: { ok: true },
      }));
    });

    test('offers the link, and never says it signs the person in', async () => {
      searchParams = new URLSearchParams('link=whity_id');
      render(<IdentityLinkCard />);

      expect(await screen.findByRole('link', { name: /Link Whity ID/ })).toBeInTheDocument();
      expect(screen.getByText('Account for AI apps')).toBeInTheDocument();
      expect(screen.queryByTestId('identity-link-operator')).not.toBeInTheDocument();
    });

    test('says after linking what it is for', async () => {
      searchParams = new URLSearchParams('identity_link=linked');
      render(<IdentityLinkCard />);

      const outcome = await screen.findByTestId('identity-link-outcome');
      expect(outcome).toHaveTextContent('AI apps that sign in with it can now work for you here');
      expect(outcome).not.toHaveTextContent('From now on, sign in with it');
    });
  });

  test('says what happened when the provider sends the person back', async () => {
    searchParams = new URLSearchParams('identity_link=taken');
    render(<IdentityLinkCard />);

    expect(await screen.findByTestId('identity-link-outcome')).toHaveTextContent('already linked to someone else');
  });
});
