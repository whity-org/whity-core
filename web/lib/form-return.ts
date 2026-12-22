/**
 * Coming back to a form after signing in or making an account (#2355,
 * WHIT-1616). The form's public link, the sign-in page, the join page and the
 * emailed confirmation link hand the form on in the address. Only exact shapes
 * are read, so an address can't be made to send anyone off the site.
 */

/** A form's public slug or short address (WHIT-1618), or null. */
export function readFormSlug(value: string | null): string | null {
  return value !== null && /^(?:[0-9a-f]{64}|(?=.{3,40}$)[a-z0-9]+(?:-[a-z0-9]+)*)$/i.test(value) ? value.toLowerCase() : null;
}

/** The id in `/forms/<id>`, also while changing or copying a submission, or null for any other path. */
export function formIdFromPath(path: string | null): number | null {
  const id = /^\/forms\/([1-9][0-9]{0,9})(?:\?(?:edit|from)=[1-9][0-9]{0,17})?$/.exec(path ?? '')?.[1];
  return id === undefined ? null : Number(id);
}

/**
 * WHIT-1762: where to sign in for a form's own page, opened signed out from an email.
 * It comes back to the same page. `?form=` names the form's public link, so the
 * sign-in offers a code there. Null for any other page.
 */
export function signInForFormPage(pathname: string, search: string): string | null {
  const query = new URLSearchParams(search);
  const kept = ['edit', 'from'].flatMap((key) => (query.get(key) === null ? [] : [`${key}=${query.get(key)}`]))[0];
  const next = kept === undefined ? pathname : `${pathname}?${kept}`;

  return formIdFromPath(next) === null ? null : withReturn('/login', { form: readFormSlug(query.get('form')), next });
}

/** Where a person follows what they sent. */
export const MY_SUBMISSIONS_PATH = '/admin/x/my-form-submissions';

/** A workspace slug, or null. */
export function readJoinSlug(value: string | null): string | null {
  return value !== null && /^[a-z0-9][a-z0-9-]{0,99}$/i.test(value) ? value : null;
}

function withReturn(path: string, values: Record<string, string | null | undefined>): string {
  const query = new URLSearchParams();
  for (const [key, value] of Object.entries(values)) {
    if (value) query.set(key, value);
  }
  const text = query.toString();
  return text === '' ? path : `${path}?${text}`;
}

/** The join page, bringing the person back to the form they came from. */
export function joinHref(workspace: string, from: { form?: string | null; next?: string | null }): string {
  return withReturn(`/join/${encodeURIComponent(workspace)}`, {
    form: from.form,
    next: formIdFromPath(from.next ?? null) === null ? null : from.next,
  });
}

/** The sign-in page, bringing the person back to the form they came from. */
export function formSignInHref(from: {
  form?: string | null;
  formId: number | null;
  join?: string | null;
  choose?: boolean;
  /** WHIT-1617: a right emailed code still needs the two-step code. */
  twoStep?: boolean;
}): string {
  return withReturn('/login', {
    form: from.form,
    next: from.formId === null ? null : `/forms/${from.formId}`,
    join: from.join,
    choose: from.choose ? '1' : null,
    step: from.twoStep ? '2fa' : null,
  });
}
