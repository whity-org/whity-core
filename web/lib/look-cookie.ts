/** A person's look in a comparison (WHIT-1819), as `GET /api/v1/branding` answers it. */
export interface Look {
  /** The skin they see now. */
  shown: string;
  /** The skin they were given first. */
  given: string;
  /** They have had it for two weeks and weren't asked about it yet. */
  ask: boolean;
}

/** Holds the name of a skin and nothing about the person. */
export const LOOK_COOKIE = 'whity_look';

export function parseLook(value: unknown): Look | null {
  const look = typeof value === 'object' && value !== null ? (value as Record<string, unknown>) : null;
  return typeof look?.shown === 'string' && typeof look.given === 'string' ? { shown: look.shown, given: look.given, ask: look.ask === true } : null;
}

/** Keeps the look for the page's first paint, which is drawn before the browser says who is signed in. */
export function rememberLook(look: Look | null): void {
  const had = document.cookie.includes(`${LOOK_COOKIE}=`);
  if (look) document.cookie = `${LOOK_COOKIE}=${encodeURIComponent(look.shown)}; Path=/; Max-Age=31536000; SameSite=Lax`;
  else if (had) document.cookie = `${LOOK_COOKIE}=; Path=/; Max-Age=0; SameSite=Lax`;
}
