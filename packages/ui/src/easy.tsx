"use client"

/**
 * What every easy screen is made of (docs/design/53-easy-mode.md, section 3 and
 * "Rules every easy screen keeps"): a page whose title is the question, buttons
 * and choices large enough for any thumb, facts, and the page after something
 * was done. Core's own easy screens and a plugin's `easyScreens` use the same
 * parts (SDK 1.252). Text is always the ink colour and nothing is under 18px.
 *
 * Cards in one group are the same size (EZ.16): each group is a grid whose rows
 * all take the tallest card's height, so a longer text makes every card taller
 * and is never cut.
 *
 * The large text comes from easy mode's own frame, so show these only there.
 */
import { createContext, useContext, useEffect, useId, useRef, type ComponentType, type ReactNode } from 'react';
import { Button } from './button';
import { Icon, type IconName } from './icon';
import { PageTitle } from './page-title';
import { cn } from './utils';

/** The few words the parts bring themselves. */
export interface EasyWords {
  back: string;
  home: string;
  undo: string;
  tryAgain: string;
  loading: string;
  failed: string;
  failedHint: string;
}

export interface EasyPartsValue {
  /** The app's link, such as Next's, so a page changes without a reload. */
  link: ComponentType<{ href: string; className?: string; children?: ReactNode }> | 'a';
  /** The address of Home. */
  home: string;
  words: EasyWords;
}

const EasyPartsContext = createContext<EasyPartsValue>({
  link: 'a',
  home: '/dashboard',
  words: {
    back: 'Back',
    home: 'Go to Home',
    undo: 'Undo',
    tryAgain: 'Try again',
    loading: 'One moment…',
    failed: 'This page did not open.',
    failedHint: 'Check the internet connection, then try again.',
  },
});

/** The app gives its link, its Home and the words in the person's language once, around every page. */
export const EasyPartsProvider = EasyPartsContext.Provider;

function useEasyParts(): EasyPartsValue {
  return useContext(EasyPartsContext);
}

// Takes every prop, because a Button with `asChild` hands its own to it.
export function EasyAnchor(props: { href: string; className?: string; children?: ReactNode }) {
  const { link: Anchor } = useEasyParts();
  return <Anchor {...props} />;
}

/**
 * One easy page. Give it a `key` that changes with what it asks: the focus goes
 * to the title, so a screen reader starts there and the page starts at its top.
 */
export function EasyPage({
  title,
  above,
  wide = false,
  children,
}: {
  title: string;
  /** A short line over the title, such as who asks. */
  above?: ReactNode;
  /** 860px for lists; otherwise 680px, for one question. */
  wide?: boolean;
  children: ReactNode;
}) {
  const heading = useRef<HTMLHeadingElement>(null);
  useEffect(() => {
    heading.current?.focus({ preventScroll: true });
    heading.current?.closest('main')?.scrollTo?.({ top: 0 });
  }, []);
  return (
    <div data-easy-page="" className={cn('mx-auto grid w-full gap-6 text-base text-foreground', wide ? 'max-w-[53.75rem]' : 'max-w-[42.5rem]')}>
      <header className="grid gap-2">
        {above && <div className="flex items-center gap-2 text-sm font-medium">{above}</div>}
        <h1 ref={heading} tabIndex={-1} className="text-xl leading-snug font-semibold text-balance text-heading outline-none sm:text-2xl">
          <PageTitle>{title}</PageTitle>
        </h1>
      </header>
      {children}
    </div>
  );
}

// 60px: the frame's own 48px minimum is stronger than a min-height here, so the padding makes the height.
const TALL = 'h-auto w-full px-6 py-3.5 text-base whitespace-normal';
// The filled button keeps room for its plane with a margin; here that would make it smaller than its neighbours and out of line.
const TALL_MAIN = `${TALL} mb-0 ml-0`;

interface EasyButtonProps {
  label: string;
  icon?: IconName;
  href?: string;
  onClick?: () => void;
  loading?: boolean;
  disabled?: boolean;
  /** The one filled button of the page: the usual next step, or the safe one before what can't be undone. */
  main?: boolean;
}

export function EasyButton({ label, icon, href, onClick, loading, disabled, main = false }: EasyButtonProps) {
  const variant = main ? 'default' : 'outline';
  const className = main ? TALL_MAIN : TALL;
  if (href !== undefined) {
    return (
      <Button asChild variant={variant} className={className}>
        <EasyAnchor href={href}>
          {icon && <Icon name={icon} size={24} className="size-6" />}
          {label}
        </EasyAnchor>
      </Button>
    );
  }
  return (
    <Button type="button" variant={variant} className={className} onClick={onClick} loading={loading} disabled={disabled}>
      {icon && !loading && <Icon name={icon} size={24} className="size-6" />}
      {label}
    </Button>
  );
}

/** The page's buttons, under each other and all the same size. */
export function EasyButtons({ children }: { children: ReactNode }) {
  return <div data-easy-group="" className="grid auto-rows-fr gap-3.5">{children}</div>;
}

/** A quieter way on, such as "See the whole document": underlined, and as tall as a thumb needs. */
export function EasyLink({ href, label }: { href: string; label: string }) {
  return (
    <EasyAnchor href={href} className="flex min-h-12 items-center justify-self-start rounded-control underline underline-offset-4 outline-none focus-visible:ring-2 focus-visible:ring-ring">
      {label}
    </EasyAnchor>
  );
}

/** Back, on every page that isn't Home. */
export function EasyBack({ href, onClick }: { href?: string; onClick?: () => void }) {
  const { words } = useEasyParts();
  return <EasyButton icon="chevron-left" label={words.back} href={href} onClick={onClick} />;
}

export interface EasyChoice {
  key: string;
  title: string;
  line?: ReactNode;
  icon?: IconName;
  /** Before the words, such as a booking's time. */
  start?: ReactNode;
  count?: number;
  href: string;
}

/** Large things to choose from: two in a row on a computer when `pairs`, else a list. */
export function EasyChoices({ label, choices, pairs = false }: { label: string; choices: EasyChoice[]; pairs?: boolean }) {
  return (
    <ul data-easy-group="" aria-label={label} className={cn('grid auto-rows-fr gap-3.5', pairs && 'sm:grid-cols-2')}>
      {choices.map((choice) => (
        <li key={choice.key} className="grid min-w-0">
          <EasyAnchor
            href={choice.href}
            className="flex min-h-22 items-center gap-4 rounded-card border border-input bg-card px-5 py-4 outline-none hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
          >
            {choice.icon && <Icon name={choice.icon} size={28} />}
            {choice.start && <span className="shrink-0 font-semibold tabular-nums">{choice.start}</span>}
            <span className="grid min-w-0 flex-1 gap-0.5">
              <span className="font-semibold break-words">{choice.title}</span>
              {choice.line && <span className="text-sm break-words">{choice.line}</span>}
            </span>
            {choice.count !== undefined && choice.count > 0 && (
              <span aria-hidden="true" className="grid h-9 min-w-9 shrink-0 place-items-center rounded-full bg-foreground px-2 text-sm font-semibold text-background tabular-nums">
                {choice.count}
              </span>
            )}
            <Icon name="chevron-right" size={24} />
          </EasyAnchor>
        </li>
      ))}
    </ul>
  );
}

export function EasyCard({ dashed = false, children }: { dashed?: boolean; children: ReactNode }) {
  return <div className={cn('grid gap-4 rounded-card border bg-card p-5 sm:p-7', dashed ? 'border-dashed border-input' : 'border-border')}>{children}</div>;
}

/** What matters, a word and its value on each line. Rows without a value are left out. */
export function EasyFacts({ facts }: { facts: { label: string; value: ReactNode }[] }) {
  const shown = facts.filter((fact) => fact.value !== null && fact.value !== undefined && fact.value !== '');
  if (shown.length === 0) return null;
  return (
    <dl className="grid gap-x-6 gap-y-3 sm:grid-cols-[auto_1fr]">
      {shown.map((fact) => (
        <div key={fact.label} className="contents">
          <dt className="text-sm">{fact.label}</dt>
          <dd className="min-w-0 font-semibold break-words max-sm:-mt-2.5">{fact.value}</dd>
        </div>
      ))}
    </dl>
  );
}

/** What will happen, or what to know first. */
export function EasyNote({ icon = 'info', children }: { icon?: IconName; children: ReactNode }) {
  return (
    <p className="flex items-start gap-4 rounded-card bg-warning-tint p-5">
      <Icon name={icon} size={24} className="mt-0.5" />
      <span className="min-w-0">{children}</span>
    </p>
  );
}

/** What went wrong and what to do, read out at once. */
export function EasyProblem({ children }: { children: ReactNode }) {
  return (
    <p role="alert" className="flex items-start gap-4 rounded-card border border-destructive bg-card p-5 font-medium">
      <Icon name="alert" size={24} className="mt-0.5 text-destructive" />
      <span className="min-w-0">{children}</span>
    </p>
  );
}

export function EasyLoading() {
  const { words } = useEasyParts();
  return (
    <p role="status" data-easy-page="" className="mx-auto w-full max-w-[42.5rem] text-base">
      {words.loading}
    </p>
  );
}

/** A page that couldn't be read: one way on. */
export function EasyFailed({ onRetry }: { onRetry: () => void }) {
  const { words, home } = useEasyParts();
  return (
    <EasyPage title={words.failed}>
      <p>{words.failedHint}</p>
      <EasyButtons>
        <EasyButton main label={words.tryAgain} onClick={onRetry} />
        <EasyButton label={words.home} href={home} />
      </EasyButtons>
    </EasyPage>
  );
}

/** After something was done: what happened, then Home, and Undo for as long as it lasts. */
export function EasyDone({ title, line, undo, next }: { title: string; line?: ReactNode; undo?: { onClick: () => void; busy: boolean; problem?: string | null }; next?: { label: string; href: string } }) {
  const { words, home } = useEasyParts();
  return (
    <EasyPage
      title={title}
      above={
        <span aria-hidden="true" className="mb-2 grid size-16 place-items-center rounded-full bg-success-tint text-success-text">
          <Icon name="check" size={32} />
        </span>
      }
    >
      {line && <p>{line}</p>}
      {undo?.problem && <EasyProblem>{undo.problem}</EasyProblem>}
      <EasyButtons>
        {next ? <EasyButton main label={next.label} href={next.href} /> : <EasyButton main label={words.home} href={home} />}
        {undo && <EasyButton icon="undo" label={words.undo} onClick={undo.onClick} loading={undo.busy} />}
        {next && <EasyButton label={words.home} href={home} />}
      </EasyButtons>
    </EasyPage>
  );
}

/** One large box to write in, with its label always in view. */
export function EasyText({ label, hint, value, onChange, maxLength, rows = 4 }: { label: string; hint?: string; value: string; onChange: (value: string) => void; maxLength?: number; rows?: number }) {
  const id = useId();
  return (
    <div className="grid gap-2">
      <label htmlFor={id} className="font-semibold">
        {label}
      </label>
      <textarea
        id={id}
        rows={rows}
        dir="auto"
        value={value}
        maxLength={maxLength}
        aria-describedby={hint ? `${id}-hint` : undefined}
        onChange={(event) => onChange(event.target.value)}
        className="w-full rounded-control border border-input bg-card px-4 py-3 text-base outline-none focus-visible:border-ring focus-visible:ring-2 focus-visible:ring-ring"
      />
      {hint && (
        <p id={`${id}-hint`} className="text-sm">
          {hint}
        </p>
      )}
    </div>
  );
}
