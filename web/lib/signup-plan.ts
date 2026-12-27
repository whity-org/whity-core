/**
 * A sign-up link that comes with a plan (WHIT-1983): `/register?plan=team` is
 * where a plan's button on the website leads. The workspace is created on the
 * default plan as usual; once its owner is signed in, Billing opens with that
 * plan marked, and they choose it there or stay as they are.
 *
 * Nothing here chooses a plan or pays for one. The key is only kept in this
 * browser, for the workspace that sign-up creates, until its first sign-in or
 * for a week. It is then used only if it is one of the plans the workspace can
 * buy ({@link planToChoose}). A plan of ours that can't be bought here is said
 * once ({@link PlanNotHere}); anything else in the link is dropped in silence.
 *
 * Known limit: somebody who first signs in from another browser or device goes
 * to the usual page, without the plan marked.
 */
import { api } from '@/lib/api/client';

const STORAGE_KEY = 'whity.signupPlan';

/** As long as confirming the address could reasonably take; then it is forgotten. */
export const SIGNUP_PLAN_DAYS = 7;

/** The query parameter, on the sign-up link and on Billing. */
export const SIGNUP_PLAN_PARAM = 'plan';

/** A plan key as the plan list writes it: `team`, `starter_plus`. */
const KEY = /^[a-z0-9][a-z0-9._-]{0,63}$/;

interface Pending {
  plan: string;
  at: number;
  /** The workspace the sign-up created, once it exists. */
  workspace: number | null;
}

/** The parts of a purchasable plan that decide whether it can be offered here. */
interface OnSale {
  plan_key: string;
  is_addon: boolean;
  is_current?: boolean;
  unit_amount: number;
  name?: string;
}

/** The plans the website has buttons for. Only these are ever named back to the person. */
const OURS = ['team', 'business', 'enterprise'] as const;
export type OurPlan = (typeof OURS)[number];

/** They picked one of our plans, and this workspace can't buy it. */
export interface PlanNotHere {
  plan: OurPlan;
  /** The plan the workspace is on, when the server says. */
  current: { key: string; name: string } | null;
  /** The address for help, when the installation has one. */
  contact: string | null;
}

export interface SignupPlanEntry {
  path: string | null;
  notHere: PlanNotHere | null;
}

/** The plan key in an address, or null when there is none or it is malformed. */
export function planFrom(search: string): string | null {
  const value = new URLSearchParams(search).get(SIGNUP_PLAN_PARAM)?.trim() ?? '';

  return KEY.test(value) ? value : null;
}

/**
 * The asked-for plan, if this workspace can choose it: on sale to it, a plan
 * rather than an add-on, paid, and not the one it is already on.
 */
export function planToChoose(asked: string | null, onSale: OnSale[]): string | null {
  const found = onSale.some((p) => p.plan_key === asked && !p.is_addon && p.unit_amount > 0);
  const already = onSale.some((p) => p.plan_key === asked && p.is_current === true);

  return found && !already ? asked : null;
}

function store(pending: Pending): void {
  try {
    window.localStorage.setItem(STORAGE_KEY, JSON.stringify(pending));
  } catch {
    // Storage blocked: the plans are on Billing all the same.
  }
}

export function forgetSignupPlan(): void {
  try {
    window.localStorage.removeItem(STORAGE_KEY);
  } catch {
    // Nothing to forget.
  }
}

/**
 * On arrival at the sign-up page: the plan this link names replaces an earlier
 * one. An address without a plan, as after going back from signing in, leaves
 * the one waiting.
 */
export function arriveWithSignupPlan(search: string, now: number = Date.now()): void {
  if (!new URLSearchParams(search).has(SIGNUP_PLAN_PARAM)) return;
  const plan = planFrom(search);
  if (plan === null) forgetSignupPlan();
  else store({ plan, at: now, workspace: null });
}

export function pendingSignupPlan(now: number = Date.now()): Pending | null {
  try {
    const value = JSON.parse(window.localStorage.getItem(STORAGE_KEY) ?? 'null') as Partial<Pending> | null;
    if (value === null) return null;
    const age = typeof value.at === 'number' ? now - value.at : -1;
    if (typeof value.plan === 'string' && KEY.test(value.plan) && age >= 0 && age <= SIGNUP_PLAN_DAYS * 86_400_000) {
      return { plan: value.plan, at: now - age, workspace: typeof value.workspace === 'number' ? value.workspace : null };
    }
  } catch {
    // Not something this page wrote, or storage is blocked.
  }
  forgetSignupPlan();

  return null;
}

/** The sign-up created this workspace: its first sign-in may come later, from the login page. */
export function signupPlanIsFor(workspace: number): void {
  const pending = pendingSignupPlan();
  if (pending !== null) store({ ...pending, workspace });
}

/** The workspace this session is in, or null. */
async function currentWorkspace(): Promise<number | null> {
  const { data } = await api.GET('/api/v1/me');
  const id = (data as { user?: { tenant_id?: unknown } | null } | undefined)?.user?.tenant_id;

  return typeof id === 'number' ? id : null;
}

/** The installation's address for help, or null: none is set, or this person can't read it. */
async function helpAddress(): Promise<string | null> {
  try {
    const { data, response } = await api.GET('/api/v1/settings');
    const address = (data as { data?: { effective?: { support_email?: unknown } } } | undefined)?.data?.effective?.support_email;

    return response.ok && typeof address === 'string' && address.trim() !== '' ? address.trim() : null;
  } catch {
    return null;
  }
}

/**
 * Right after the owner's first sign-in: Billing, with the plan from the link
 * marked. No path when there is none, when it isn't for this workspace, or when
 * the workspace can't buy it, so the caller goes where it always did, and says
 * `notHere` if one of our plans was picked and isn't sold here. Nothing
 * waiting asks the server nothing. Forgotten once it was looked up, so a later
 * sign-in never opens Billing again.
 *
 * `here`: this session is in the workspace the link is for, because the caller
 * has just created it, or because the link was opened while signed in to it.
 */
export async function signupPlanEntry({ here = false }: { here?: boolean } = {}): Promise<SignupPlanEntry> {
  const nothing: SignupPlanEntry = { path: null, notHere: null };
  const pending = pendingSignupPlan();
  if (pending === null) return nothing;

  try {
    if (!here && (pending.workspace === null || pending.workspace !== (await currentWorkspace()))) return nothing;
    forgetSignupPlan();
    const { data, response } = await api.GET('/api/v1/billing/plans');
    // Somebody who may not see Billing, or no answer: nothing is known about the plan.
    if (!response.ok) return nothing;
    const onSale = ((data as { data?: OnSale[] } | undefined)?.data ?? []) as OnSale[];
    const plan = planToChoose(pending.plan, onSale);
    if (plan !== null) return { path: `/billing?${SIGNUP_PLAN_PARAM}=${encodeURIComponent(plan)}`, notHere: null };

    const ours = OURS.find((key) => key === pending.plan);
    const current = onSale.find((p) => p.is_current === true);
    if (ours === undefined || current?.plan_key === ours) return nothing;

    return {
      path: null,
      notHere: {
        plan: ours,
        current: current === undefined ? null : { key: current.plan_key, name: current.name ?? current.plan_key },
        contact: await helpAddress(),
      },
    };
  } catch {
    return nothing;
  }
}
