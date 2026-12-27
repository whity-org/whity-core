/**
 * WHIT-1156: a sign-up link with a plugin (/register?plan=free&plugin=salons)
 * starts that plugin's trial once the owner is signed in, and opens its setup.
 */
import { continueSignupPlugin, pendingSignupPlugin, rememberSignupPlugin, SIGNUP_PLUGIN_DAYS, signupPluginFrom, signupPluginIsFor } from '@/lib/signup-plugin';
import { api } from '@/lib/api/client';

jest.mock('@/lib/api/client', () => ({
  api: { GET: jest.fn(), POST: jest.fn() },
}));

const mockGet = api.GET as jest.Mock;
const mockPost = api.POST as jest.Mock;

const SALONS = { name: 'Salons', product: 'plugin.salons', enabled: false, trialAvailable: true, mayTurnOn: false, onboarding: { steps: [] } };

describe('signup plugin', () => {
  beforeEach(() => {
    window.localStorage.clear();
    mockGet.mockReset();
    mockPost.mockReset();
  });

  it('reads only a well-formed slug from the link', () => {
    expect(signupPluginFrom('?plan=free&plugin=salons')).toBe('salons');
    expect(signupPluginFrom('?plugin=Front-Office')).toBe('front-office');
    expect(signupPluginFrom('?plugin=../admin')).toBeNull();
    expect(signupPluginFrom('?plan=free')).toBeNull();
  });

  it('starts the trial and opens the setup, once', async () => {
    rememberSignupPlugin('salons');
    mockGet.mockResolvedValue({ data: { data: [SALONS] } });
    mockPost.mockResolvedValue({ error: undefined });

    await expect(continueSignupPlugin({ created: true })).resolves.toBe('/admin/setup/Salons');
    expect(mockPost).toHaveBeenCalledWith('/api/v1/workspace/code-plugins/{plugin}/trial', { params: { path: { plugin: 'Salons' } } });
    expect(pendingSignupPlugin()).toBeNull();
    await expect(continueSignupPlugin({ created: true })).resolves.toBeNull();
  });

  /** Signed in to this workspace, which could start the trial. */
  const signedInTo = (workspace: number) => {
    mockGet.mockImplementation(async (path: string) => ({ data: path === '/api/v1/me' ? { user: { tenant_id: workspace } } : { data: [SALONS] } }));
    mockPost.mockResolvedValue({ error: undefined });
  };

  it('changes nothing in a workspace somebody already had when they opened the link', async () => {
    rememberSignupPlugin('salons');
    signedInTo(4);
    await expect(continueSignupPlugin()).resolves.toBeNull();

    // Nor when the sign-up made another workspace.
    signupPluginIsFor(9);
    await expect(continueSignupPlugin()).resolves.toBeNull();
    expect(mockPost).not.toHaveBeenCalled();
  });

  it('starts the trial at the first sign-in to the workspace the sign-up created', async () => {
    rememberSignupPlugin('salons');
    signupPluginIsFor(9);
    signedInTo(9);
    await expect(continueSignupPlugin()).resolves.toBe('/admin/setup/Salons');
    expect(mockPost).toHaveBeenCalledTimes(1);
  });

  it('forgets a link after a week, and anything it did not write itself', () => {
    rememberSignupPlugin('salons', Date.now() - (SIGNUP_PLUGIN_DAYS * 86_400_000 + 1000));
    expect(pendingSignupPlugin()).toBeNull();
    window.localStorage.setItem('whity.signupPlugin', 'salons');
    expect(pendingSignupPlugin()).toBeNull();
    expect(window.localStorage.getItem('whity.signupPlugin')).toBeNull();
  });

  it('goes to the Plugins page when the trial is refused or the plugin is missing', async () => {
    rememberSignupPlugin('salons');
    mockGet.mockResolvedValue({ data: { data: [SALONS] } });
    mockPost.mockResolvedValue({ error: { error: 'Not available' } });
    await expect(continueSignupPlugin({ created: true })).resolves.toBe('/admin/plugins');

    rememberSignupPlugin('gardens');
    await expect(continueSignupPlugin({ created: true })).resolves.toBe('/admin/plugins');
  });

  it('does nothing without a plugin link', async () => {
    await expect(continueSignupPlugin()).resolves.toBeNull();
    expect(mockGet).not.toHaveBeenCalled();
  });
});
