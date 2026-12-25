'use client';

/**
 * Somebody who opens a form's public link while this browser is still signed in
 * goes on from there, with no new code.
 *
 * WHY THIS IS SAFE. It signs nobody in and makes no session longer. It asks two
 * routes that already answer only to this browser's own session, and offers links
 * to pages the same session opens by typing their address. The server still decides
 * whether the form is theirs to fill in: signed in to another workspace, no longer a
 * member, or not allowed, it answers 404 and the page asks for a sign-in as before.
 * Nothing opens by itself: the page names the account first, and "Not you?" signs
 * out, for a computer more than one person uses.
 */

import { useCallback, useEffect, useRef, useState } from 'react';
import { Button } from '@whity/ui/button';
import { useTranslation } from '@whity/features/i18n';
import { api } from '@/lib/api/client';
import { useOptionalAuth } from '@/lib/auth-context';
import { MY_SUBMISSIONS_PATH } from '@/lib/form-return';
import { openPage } from '@/lib/open-page';

export interface SignedInStart {
  name: string;
  email: string;
  hasDraft: boolean;
  hasSent: boolean;
}

/** The name they gave. An account made from an address alone is named after it, which is no name to greet by. */
function givenName(name: string | null | undefined, email: string): string {
  const given = (name ?? '').trim();

  return given.toLowerCase() === (email.split('@')[0] ?? '').toLowerCase() || given.toLowerCase() === email.toLowerCase() ? '' : given;
}

/** `start` is null while finding out, and false when they have to sign in. */
export function useSignedInStart(formId: number | null): { start: SignedInStart | false | null; leave: () => Promise<void> } {
  const auth = useOptionalAuth();
  const user = auth?.user ?? null;
  const waiting = auth?.isLoading === true;
  const [found, setFound] = useState<{ key: string; start: SignedInStart | false } | null>(null);
  const key = formId === null || user === null ? null : `${formId}:${user.id}:${user.tenant_id}`;
  const who = useRef(user);
  useEffect(() => {
    who.current = user;
  }, [user]);

  useEffect(() => {
    if (key === null || formId === null) return undefined;
    let cancelled = false;
    void (async () => {
      let start: SignedInStart | false = false;
      try {
        const [draft, sent] = await Promise.all([
          api.GET('/api/v1/me/forms/{id}/draft', { params: { path: { id: formId } } }),
          api.GET('/api/v1/me/form-submissions', { params: { query: { form_id: formId, limit: 1 } } }),
        ]);
        const person = who.current;
        if (draft.response.ok && person !== null) {
          start = {
            name: givenName(person.display_name, person.email),
            email: person.email,
            hasDraft: ((draft.data as { data?: unknown } | undefined)?.data ?? null) !== null,
            hasSent: sent.response.ok && ((sent.data as { data?: unknown[] } | undefined)?.data ?? []).length > 0,
          };
        }
      } catch {
        // Not knowing means signing in, as before.
      }
      if (!cancelled) setFound({ key, start });
    })();
    return () => {
      cancelled = true;
    };
  }, [key, formId]);

  const logout = auth?.logout;
  const leave = useCallback(async () => {
    await logout?.({ confirmed: true });
  }, [logout]);

  if (formId === null) return { start: false, leave };
  if (key === null) return { start: waiting ? null : false, leave };
  return { start: found?.key === key ? found.start : null, leave };
}

export function SignedInStartPanel({ formId, start, onLeave }: { formId: number; start: SignedInStart; onLeave: () => Promise<void> }) {
  const t = useTranslation('forms');
  const [leaving, setLeaving] = useState(false);
  const [stillIn, setStillIn] = useState(false);
  const fill = () => openPage(`/forms/${formId}`);
  const status = () => openPage(MY_SUBMISSIONS_PATH);

  return (
    <div className="space-y-4" data-testid="form-signed-in">
      <div className="space-y-1">
        <p className="text-lg font-semibold">
          {start.name === '' ? t('fill.back.title', 'Welcome back') : t('fill.back.titleNamed', 'Welcome back, {name}', { name: start.name })}
        </p>
        <p className="text-sm text-muted-foreground">
          {t('fill.back.as', 'You are signed in as')} <bdi className="break-words">{start.email}</bdi>
        </p>
      </div>
      <p className="text-sm">
        {start.hasDraft
          ? t('fill.back.draft', 'You started this form and have not sent it yet. Your answers are saved.')
          : start.hasSent
            ? t('fill.alreadySent', 'You have already sent this form. You can see where it stands, or fill in a new one.')
            : t('fill.back.new', 'You can fill in this form now. It is sent under your name.')}
      </p>
      <div className="flex flex-col gap-3 sm:flex-row sm:flex-wrap">
        {start.hasDraft ? (
          <Button type="button" onClick={fill}>{t('fill.back.continue', 'Carry on where you stopped')}</Button>
        ) : start.hasSent ? null : (
          <Button type="button" onClick={fill}>{t('fill.back.start', 'Fill in this form')}</Button>
        )}
        {start.hasSent && (
          <Button type="button" variant={start.hasDraft ? 'outline' : 'default'} onClick={status}>{t('fill.seeStatus', 'See where it stands')}</Button>
        )}
        {start.hasSent && !start.hasDraft && (
          <Button type="button" variant="outline" onClick={fill}>{t('fill.fillNew', 'Fill in a new one')}</Button>
        )}
      </div>
      <Button
        type="button"
        variant="link"
        className="h-auto min-h-10 whitespace-normal px-0 text-start leading-6"
        disabled={leaving}
        onClick={() => {
          setLeaving(true);
          setStillIn(false);
          void onLeave()
            .catch(() => setStillIn(true))
            .finally(() => setLeaving(false));
        }}
      >
        {t('fill.back.notYou', 'Not you? Sign out and use another account')}
      </Button>
      {stillIn && (
        // Said plainly: the next person at this computer would trust a page that looked signed out.
        <p className="text-sm text-destructive" role="alert">
          {t('fill.back.stillIn', 'Signing out did not work, and this account is still signed in here. Check your connection and try again.')}
        </p>
      )}
    </div>
  );
}
