'use client';

/**
 * The one row at the top of a form being filled in (WHIT-1709), in both versions:
 * where they are, the sections, and the way between the normal form and the guided
 * one, with the progress under it. It stays at the top while the form scrolls.
 *
 * The words are the interface's, not the form's, so the row runs in the interface's
 * direction even when the form is written in the other language (WHIT-1379). On a
 * narrow screen the wording shortens; the full wording is still read out.
 */

import { useMemo, useRef, useState } from 'react';
import Link from 'next/link';
import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { ContentDirection } from '@whity/ui/content-direction';
import { Icon } from '@whity/ui/icon';
import { SearchField } from '@whity/ui/search-field';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle, SheetTrigger } from '@whity/ui/sheet';
import { useTranslation } from '@whity/features/i18n';
import { fold } from '@/lib/commands/parse';
import { useDirection } from '@/lib/direction-context';

/** A question that applies to this person right now. */
export interface FindableQuestion {
  key: string;
  label: string;
  /** Its place in the sections listed. */
  section: number;
  answered: boolean;
}

export interface FillSection {
  title: string;
  /** Something is answered here and nothing required is missing. */
  done: boolean;
}

/** Where "Finish later" goes. `saved` is false when what they typed is not kept. */
export interface LeaveForm {
  href: string;
  saved: boolean;
}

/** The interface's own direction, inside a form that may run the other way. */
export function InterfaceDirection({ className, children }: { className?: string; children: React.ReactNode }) {
  const { dir } = useDirection();

  return (
    <ContentDirection content={{ dir, lang: dir === 'rtl' ? 'ar' : 'en' }} className={className}>
      {children}
    </ContentDirection>
  );
}

export function FillHeader({
  words,
  shortWords,
  at,
  total,
  progress = (at + 1) / total,
  sections,
  current,
  questions,
  onSection,
  onQuestion,
  leave,
  version,
  onSwitch,
}: {
  /** "Section 3 of 10", and the shorter "3 of 10". Empty when something else on the page says it. */
  words: string;
  shortWords: string;
  /** Position and length of the whole form, for the progress bar. */
  at: number;
  total: number;
  /** How far along, from 0 to 1, when it is known more closely. */
  progress?: number;
  /** The sections, then the last step. Fewer than two is a form without sections. */
  sections: FillSection[];
  /** The section they are in. */
  current: number;
  questions: FindableQuestion[];
  onSection: (index: number) => void;
  onQuestion: (key: string) => void;
  leave?: LeaveForm;
  /** The version in use, when the form offers both. */
  version?: 'normal' | 'guided';
  onSwitch?: () => void;
}) {
  const t = useTranslation('forms');
  const guided = version === 'guided';
  const switchName = guided ? t('guided.toNormal', 'Switch to the normal form') : t('guided.try', 'Try the guided way (beta)');

  return (
    <InterfaceDirection className="sticky top-(--shell-top,0px) z-20 -mx-4 bg-card px-4 pt-1 pb-1">
      <nav aria-label={t('step.label', 'Steps of this form')} className="@container grid grid-cols-1 gap-1 text-sm" data-testid="fill-header">
        <div className="flex min-h-11 items-center gap-2">
          {words !== '' && (
            <p className="min-w-0 flex-1 truncate text-muted-foreground">
              <span className="sr-only @md:not-sr-only">{words}</span>
              <span aria-hidden className="@md:hidden">
                {shortWords}
              </span>
            </p>
          )}
          <FormFinder
            sections={sections}
            current={current}
            questions={questions}
            onSection={onSection}
            onQuestion={onQuestion}
            leave={leave}
          />
          {version !== undefined && (
            <span role="group" aria-label={t('guided.switchLabel', 'How you fill in this form')} className="ms-auto flex flex-none items-center gap-2">
              {/* The beta is the guided way, so the mark goes beside its name. */}
              <Badge variant="info" className="@max-md:px-1.5 @max-[17rem]:hidden">
                {t('guided.beta', 'Beta')}
              </Badge>
              <Button
                type="button"
                variant="outline"
                className="px-2 @md:px-3"
                aria-label={switchName}
                title={switchName}
                data-testid="version-switch"
                onClick={onSwitch}
              >
                {guided ? t('guided.normalShort', 'Normal form') : t('guided.tryShort', 'Guided way')}
              </Button>
            </span>
          )}
        </div>
        <div
          role="progressbar"
          aria-label={t('guided.progress', 'Progress')}
          aria-valuemin={0}
          aria-valuemax={total}
          aria-valuenow={at + 1}
          aria-valuetext={words === '' ? undefined : words}
          className="h-1.5 overflow-hidden rounded-full bg-muted"
        >
          <div className="h-full rounded-full bg-primary transition-[width]" style={{ width: `${progress * 100}%` }} />
        </div>
      </nav>
    </InterfaceDirection>
  );
}

/**
 * Every section, and a search over the questions asked of this person, by their text
 * or number. Opening one changes no answer; Send still checks the whole form.
 */
function FormFinder({
  sections,
  current,
  questions,
  onSection,
  onQuestion,
  leave,
}: {
  sections: FillSection[];
  current: number;
  questions: FindableQuestion[];
  onSection: (index: number) => void;
  onQuestion: (key: string) => void;
  leave?: LeaveForm;
}) {
  const t = useTranslation('forms');
  const [open, setOpen] = useState(false);
  const [query, setQuery] = useState('');
  // Set while closing to go somewhere, so focus goes there and not back to the button.
  const going = useRef<(() => void) | null>(null);
  const bySection = sections.length > 1;
  // A form that numbers its own questions is searched by those numbers.
  const numbered = useMemo(() => questions.some((question) => /^\d/.test(fold(question.label))), [questions]);

  const words = fold(query).split(/\s+/).filter(Boolean);
  const searching = words.length > 0;
  const found = questions
    .map((question, index) => ({ ...question, number: index + 1 }))
    .filter((question) => {
      const text = fold(numbered ? question.label : `${question.number}. ${question.label}`);

      return words.every((word) => text.includes(word));
    });

  function go(there: () => void) {
    going.current = there;
    setOpen(false);
  }

  const row = 'flex min-h-12 w-full items-center gap-3 rounded-lg px-2 py-2 text-start text-base outline-none hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring';

  return (
    <Sheet
      open={open}
      onOpenChange={(next) => {
        setOpen(next);
        if (next) setQuery('');
      }}
    >
      <SheetTrigger asChild>
        <Button type="button" variant="outline" className="flex-none px-2 @md:px-3">
          <span className="sr-only @md:not-sr-only">{bySection ? t('step.all', 'All sections') : t('find.all', 'All questions')}</span>
          <span aria-hidden className="@md:hidden">
            {bySection ? t('step.allShort', 'Sections') : t('find.allShort', 'Questions')}
          </span>
          <Icon name="chevron-down" size={16} className="@max-[24rem]:hidden" aria-hidden />
        </Button>
      </SheetTrigger>
      <SheetContent
        closeLabel={t('find.close', 'Close')}
        className="gap-3 pb-[calc(1.25rem+env(safe-area-inset-bottom))] text-sm"
        data-testid="form-finder"
        onOpenAutoFocus={(event) => {
          // On a phone, focus in the search box would cover the sections with the keyboard.
          if (window.matchMedia?.('(pointer: coarse)').matches !== true) return;
          event.preventDefault();
          (event.currentTarget as HTMLElement).focus();
        }}
        onCloseAutoFocus={(event) => {
          const there = going.current;
          going.current = null;
          if (there === null) return;
          event.preventDefault();
          there();
        }}
      >
        <SheetHeader>
          <SheetTitle className="text-lg font-semibold">
            {bySection ? t('step.all', 'All sections') : t('find.all', 'All questions')}
          </SheetTitle>
          <SheetDescription className="text-sm">{t('find.keeps', 'Your answers stay as they are wherever you go.')}</SheetDescription>
        </SheetHeader>
        <SearchField
          value={query}
          onValueChange={setQuery}
          onSearch={() => {
            if (searching && found.length > 0) go(() => onQuestion(found[0].key));
          }}
          label={t('find.label', 'Find a question')}
          placeholder={t('find.label', 'Find a question')}
          clearLabel={t('find.clear', 'Clear')}
          className="flex-none [&_input]:h-12 [&_input]:text-base"
        />
        <p className="sr-only" role="status">
          {searching ? t('find.count', '{count} found', { count: found.length }) : ''}
        </p>
        <div className="-mx-2 min-h-0 flex-1 overflow-y-auto px-1">
          {bySection && !searching ? (
            <ul>
              {sections.map((section, index) => (
                <li key={`${index}-${section.title}`}>
                  <button
                    type="button"
                    className={`${row} ${index === current ? 'bg-primary-tint font-semibold text-primary-tint-foreground' : ''}`}
                    aria-current={index === current ? 'step' : undefined}
                    onClick={() => go(() => index !== current && onSection(index))}
                  >
                    <span className="w-6 flex-none text-muted-foreground tabular-nums">{index + 1}</span>
                    <bdi className="min-w-0 flex-1">{section.title}</bdi>
                    {section.done && (
                      <>
                        <Icon name="check" size={20} className="flex-none text-primary" aria-hidden />
                        <span className="sr-only">{t('step.done', 'Done')}</span>
                      </>
                    )}
                  </button>
                </li>
              ))}
            </ul>
          ) : found.length === 0 ? (
            <p className="px-2 py-3 text-base text-muted-foreground">{t('find.none', 'No question matches. Try another word or number.')}</p>
          ) : (
            <ul>
              {found.map((question) => (
                <li key={question.key}>
                  <button type="button" className={row} onClick={() => go(() => onQuestion(question.key))}>
                    <Icon
                      name={question.answered ? 'check' : 'minus'}
                      size={20}
                      className={`flex-none ${question.answered ? 'text-primary' : 'text-muted-foreground'}`}
                      aria-hidden
                    />
                    <span className="min-w-0 flex-1">
                      <bdi className="block">{numbered ? question.label : `${question.number}. ${question.label}`}</bdi>
                      <span className="block text-sm text-muted-foreground">
                        {question.answered ? t('find.answered', 'Answered') : t('find.notAnswered', 'Not answered yet')}
                        {bySection && (
                          <>
                            {' · '}
                            <bdi>{sections[question.section]?.title}</bdi>
                          </>
                        )}
                      </span>
                    </span>
                  </button>
                </li>
              ))}
            </ul>
          )}
        </div>
        {leave !== undefined && (
          <div className="grid flex-none gap-1 border-t border-border pt-3">
            <Button asChild variant="outline" size="lg">
              <Link href={leave.href}>{leave.saved ? t('find.later', 'Finish later') : t('find.leave', 'Leave this form')}</Link>
            </Button>
            <p className="text-center text-sm text-muted-foreground">
              {leave.saved
                ? t('find.laterSaved', 'Your answers are saved as a draft.')
                : t('find.leaveLost', 'What you changed here is not kept until you send it.')}
            </p>
          </div>
        )}
      </SheetContent>
    </Sheet>
  );
}
