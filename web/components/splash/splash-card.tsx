'use client';

/**
 * The splash itself (WHIT-1803, docs/design/52-splash-screens.md section 1):
 * the picture, the words and the buttons. It lays itself out by the size of the
 * `@container-size` around it, not of the screen, so the editor's preview is the
 * same card.
 *
 * A required notice from the operator is read, not dismissed: "I've read it"
 * takes the place of Dismiss, in easy mode too.
 *
 * In easy mode there is one button and "Not now". The larger text comes from
 * the easy frame's own sizes.
 */
import type { ReactNode } from 'react';
import Link from 'next/link';
import { Button } from '@whity/ui/button';
import { cn } from '@whity/ui/utils';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';

export interface SplashTexts {
  heading: string;
  body: string;
  button: string;
  alt: string;
}

export interface SplashCardProps {
  /** One language is enough: people who read the other get the one there is. */
  texts: { en?: SplashTexts; ar?: SplashTexts };
  /** Who speaks: the workspace, or the installation for the operator's. */
  from: string;
  link: string;
  /** Without one the words have the whole card. */
  pictureUrl: string | null;
  /** For the author: keeps the picture's place while there is none yet. */
  pictureRoom?: boolean;
  easy?: boolean;
  /** A required notice from the operator. */
  required?: boolean;
  /** Wraps the heading, so a dialog can take its name from it. */
  heading?: (heading: ReactNode) => ReactNode;
  onOpen?: () => void;
  onLater?: () => void;
  onDismiss?: () => void;
  onNotNow?: () => void;
}

/** The host an outside address leads to, or null for a page in Whity. */
export function outsideHost(link: string): string | null {
  if (!/^https:\/\//i.test(link)) return null;
  try {
    return new URL(link).host;
  } catch {
    return null;
  }
}

const has = (texts: SplashTexts | undefined): texts is SplashTexts => !!texts && texts.heading !== '';

/** The person's language when it is written, otherwise the other one. */
export function splashWords(texts: SplashCardProps['texts'], language: string | null): { language: 'en' | 'ar'; words: SplashTexts } {
  const wanted = language === 'ar' ? 'ar' : 'en';
  const other = wanted === 'ar' ? 'en' : 'ar';
  const use = !has(texts[wanted]) && has(texts[other]) ? other : wanted;
  return { language: use, words: texts[use] ?? { heading: '', body: '', button: '', alt: '' } };
}

const TALL = 'min-h-11 @max-[40rem]:min-h-12';

export function SplashCard({ texts, from, link, pictureUrl, pictureRoom = false, easy = false, required = false, heading, onOpen, onLater, onDismiss, onNotNow }: SplashCardProps) {
  const t = useTranslation('common');
  const { language, words } = splashWords(texts, useLanguageCode());
  const host = outsideHost(link);
  const pictured = pictureUrl !== null || pictureRoom;
  const own = { lang: language, dir: language === 'ar' ? 'rtl' : 'ltr' } as const;
  const title = (
    <h2 {...own} className="text-2xl font-semibold text-balance">
      {words.heading}
    </h2>
  );

  return (
    <div className="grid min-h-full @min-[40rem]:place-items-center @min-[40rem]:p-8">
    <div
      className={cn(
        'grid w-full bg-card text-card-foreground @min-[40rem]:overflow-hidden @min-[40rem]:rounded-dialog @min-[40rem]:shadow-float',
        pictured ? '@max-[40rem]:grid-rows-[auto_1fr] @min-[40rem]:max-w-[920px] @min-[40rem]:grid-cols-2' : '@min-[40rem]:max-w-[480px]'
      )}
    >
      {pictured && (
        <div className="h-[31cqh] min-h-40 bg-muted @min-[40rem]:h-full @min-[40rem]:min-h-110">
          {pictureUrl !== null && (
            // eslint-disable-next-line @next/next/no-img-element -- an uploaded picture, served as it is
            <img src={pictureUrl} alt={words.alt} lang={language} className="size-full object-cover" />
          )}
        </div>
      )}
      <div className="flex min-w-0 flex-col gap-3 p-8 @max-[40rem]:px-5 @max-[40rem]:pt-6 @max-[40rem]:pb-[calc(1.75rem+env(safe-area-inset-bottom))]">
        <p className="text-xs text-muted-foreground">{t('splash.from', 'From {name}', { name: from })}</p>
        {heading ? heading(title) : title}
        <p {...own} className="text-lg leading-normal text-pretty">
          {words.body}
        </p>
        <div className="mt-auto grid gap-2.5 pt-4">
          <Button asChild size="lg" className={cn('w-full', easy ? 'min-h-15 text-lg' : TALL)}>
            {host === null ? (
              <Link href={link || '/'} onClick={onOpen}>
                <span {...own}>{words.button}</span>
              </Link>
            ) : (
              <a href={link} target="_blank" rel="noopener noreferrer" onClick={onOpen}>
                <span {...own}>{words.button}</span>
              </a>
            )}
          </Button>
          {host !== null && (
            <p className="text-xs break-words text-muted-foreground">
              {t('splash.opens', 'Opens {host} in a new tab', { host: `⁨${host}⁩` })}
            </p>
          )}
          {easy ? (
            <>
              {required && (
                <Button variant="outline" size="lg" className="min-h-15 w-full text-lg" onClick={onDismiss}>
                  {t('splash.read', 'I’ve read it')}
                </Button>
              )}
              <Button variant="ghost" size="lg" className="min-h-15 w-full text-lg underline underline-offset-4" onClick={onNotNow}>
                {t('splash.notNow', 'Not now')}
              </Button>
            </>
          ) : (
            <div className="grid grid-cols-2 gap-2.5">
              <Button variant="outline" size="lg" className={cn('h-auto w-full whitespace-normal', TALL)} onClick={onLater}>
                {t('splash.later', 'Show me later')}
              </Button>
              <Button variant="ghost" size="lg" className={cn('h-auto w-full whitespace-normal', TALL)} onClick={onDismiss}>
                {required ? t('splash.read', 'I’ve read it') : t('splash.dismiss', 'Dismiss')}
              </Button>
            </div>
          )}
        </div>
      </div>
    </div>
    </div>
  );
}
