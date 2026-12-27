/**
 * A sign-up link that comes with a plugin (WHIT-1156): for example
 * `/register?plan=free&plugin=salons` is the link shared with salons. The
 * workspace is created on the Free plan as usual; once its owner is signed
 * in, the plugin's free trial starts (or it is turned on, if it needs no
 * trial) and its guided setup opens.
 *
 * The slug is remembered between the register page and the first sign-in,
 * because email verification can put a day between them. Storage can fail
 * (private windows, blocked site data); then the link still creates the
 * workspace, and the plugin waits on Settings › Plugins.
 *
 * It is only ever for the workspace that sign-up creates. Opening the link
 * changes nothing in a workspace somebody already has: the page that creates
 * one says so ({@link continueSignupPlugin} with `created`), and a later
 * sign-in counts only when it is into the workspace the sign-up made
 * ({@link signupPluginIsFor}).
 *
 * Nothing here can grant access the workspace may not have: the trial and
 * enable routes apply every rule the Plugins page applies.
 */
import { api } from '@/lib/api/client';

const STORAGE_KEY = 'whity.signupPlugin';

/** As long as a confirmation could reasonably take; then it is forgotten. */
export const SIGNUP_PLUGIN_DAYS = 7;

interface Pending {
  slug: string;
  at: number;
  /** The workspace the sign-up created, once it exists. */
  workspace: number | null;
}

/** The query parameter a plugin sign-up link carries. */
export const SIGNUP_PLUGIN_PARAM = 'plugin';

/** A plugin slug as links write it: `salons`, `front-office`. */
const SLUG = /^[a-z][a-z0-9-]{0,39}$/;

/** The slug from a sign-up link, or null when there is none or it is malformed. */
export function signupPluginFrom(search: string): string | null {
  const value = new URLSearchParams(search).get(SIGNUP_PLUGIN_PARAM)?.trim().toLowerCase() ?? '';

  return SLUG.test(value) ? value : null;
}

function store(pending: Pending): void {
  try {
    window.localStorage.setItem(STORAGE_KEY, JSON.stringify(pending));
  } catch {
    // Storage blocked: the plugin waits on Settings › Plugins instead.
  }
}

/** On arrival from the link: kept for the workspace this visit may create. */
export function rememberSignupPlugin(slug: string, now: number = Date.now()): void {
  store({ slug, at: now, workspace: null });
}

/** The sign-up created this workspace: its first sign-in may come later, from the login page. */
export function signupPluginIsFor(workspace: number, now: number = Date.now()): void {
  const pending = pendingSignupPlugin(now);
  if (pending !== null) store({ ...pending, workspace });
}

export function pendingSignupPlugin(now: number = Date.now()): Pending | null {
  try {
    const value = JSON.parse(window.localStorage.getItem(STORAGE_KEY) ?? 'null') as Partial<Pending> | null;
    if (value === null) return null;
    const age = typeof value.at === 'number' ? now - value.at : -1;
    if (typeof value.slug === 'string' && SLUG.test(value.slug) && age >= 0 && age <= SIGNUP_PLUGIN_DAYS * 86_400_000) {
      return { slug: value.slug, at: now - age, workspace: typeof value.workspace === 'number' ? value.workspace : null };
    }
  } catch {
    // Not something this page wrote, or storage is blocked.
  }
  forgetSignupPlugin();

  return null;
}

function forgetSignupPlugin(): void {
  try {
    window.localStorage.removeItem(STORAGE_KEY);
  } catch {
    // Nothing to forget.
  }
}

/** The workspace this session is in, or null. */
async function currentWorkspace(): Promise<number | null> {
  try {
    const { data } = await api.GET('/api/v1/me');
    const id = (data as { user?: { tenant_id?: unknown } | null } | undefined)?.user?.tenant_id;

    return typeof id === 'number' ? id : null;
  } catch {
    return null;
  }
}

/**
 * Right after the owner's first sign-in: start the remembered plugin's trial
 * (or turn it on) and say where to go next, its setup or the Plugins page.
 * Null when there was no plugin link, or it isn't for this workspace, so the
 * caller goes where it always did. Forgotten once it was tried, so a later
 * sign-in never tries again.
 *
 * `created`: the caller has just created the workspace this session is in.
 * Otherwise the session must be in the workspace the sign-up created.
 */
export async function continueSignupPlugin({ created = false }: { created?: boolean } = {}): Promise<string | null> {
  const pending = pendingSignupPlugin();
  if (pending === null) {
    return null;
  }
  if (!created && (pending.workspace === null || pending.workspace !== (await currentWorkspace()))) {
    return null;
  }
  const { slug } = pending;
  forgetSignupPlugin();

  try {
    const { data } = await api.GET('/api/v1/workspace/code-plugins');
    const plugin = (data?.data ?? []).find(
      (p) => p.product === `plugin.${slug}` || p.name.toLowerCase() === slug.replace(/-/g, ''),
    );
    if (plugin === undefined) {
      return '/admin/plugins';
    }

    let on = plugin.enabled === true;
    if (!on && plugin.trialAvailable === true) {
      const { error } = await api.POST('/api/v1/workspace/code-plugins/{plugin}/trial', {
        params: { path: { plugin: plugin.name } },
      });
      on = error === undefined;
    } else if (!on && plugin.mayTurnOn === true) {
      const { error } = await api.POST('/api/v1/workspace/code-plugins/{plugin}/enable', {
        params: { path: { plugin: plugin.name } },
      });
      on = error === undefined;
    }

    return on && plugin.onboarding ? `/admin/setup/${encodeURIComponent(plugin.name)}` : '/admin/plugins';
  } catch {
    return '/admin/plugins';
  }
}
