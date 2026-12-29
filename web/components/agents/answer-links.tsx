'use client';

/**
 * What an approved call left for the person (WHIT-1892): the addresses in its
 * answer, and a word when its answer was private and could not be passed on.
 *
 * The answer comes from an app's request, so only an address in the workspace
 * itself can be pressed, on whatever domain the person has it open. Any other
 * is text, written out in full.
 */

import { useTranslation } from '@whity/features/i18n';

/** The full address when it is in the workspace itself, by origin and not by how it begins; else null. */
export function ownAddress(address: string, origin: string = window.location.origin): string | null {
  try {
    const url = new URL(address, origin);
    return url.origin === origin && url.username === '' && url.password === '' ? url.href : null;
  } catch {
    return null;
  }
}

export function AnswerLinks({ links }: { links?: string[] }) {
  const t = useTranslation('admin');
  if (!links?.length) return null;
  return (
    <span className="block text-sm break-words text-muted-foreground">
      {t('approvals.answer.links', 'In the answer:')}{' '}
      {links.map((address) => {
        const own = ownAddress(address);
        return (
          <bdi key={address} dir="ltr" className="me-3 inline-block max-w-full break-all">
            {own ? (
              <a href={own} className="inline-flex min-h-11 items-center text-foreground underline underline-offset-2">
                {address}
              </a>
            ) : (
              address
            )}
          </bdi>
        );
      })}
    </span>
  );
}

export function AnswerLost({ lost }: { lost?: boolean }) {
  const t = useTranslation('admin');
  if (!lost) return null;
  return (
    <span className="block text-sm break-words">
      {t('approvals.answer.lost', 'It ran, but its answer is private and could not be passed on, to you or to the app.')}
    </span>
  );
}
