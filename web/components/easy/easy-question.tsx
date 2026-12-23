'use client';

/**
 * The question after sign-in (WHIT-1812, docs/design/53-easy-mode.md section 7):
 * Easy or Full. It takes the first place in the queue for that moment
 * (lib/after-sign-in.tsx), which keeps it to once for each sign-in and to Home.
 *
 * Asked where a workspace asks, until the person ticks "Don't ask me again".
 * Nothing is chosen for somebody who never answered, so nobody lands in easy
 * mode by pressing Continue. Escape leaves everything as it was.
 */
import { useId, useRef, useState } from 'react';
import { Dialog } from 'radix-ui';
import { Checkbox } from '@whity/ui/checkbox';
import { useDisplayPreferences, type AppMode } from '@whity/ui/display-preferences';
import { useTranslation } from '@whity/features/i18n';
import { ProductBrand } from '@/components/shell/product-brand';
import { useAfterSignIn } from '@/lib/after-sign-in';
import { EasyThemeSwitch } from './easy-frame';
import { EasyButton, EasyProblem } from './easy-parts';

export function EasyQuestion() {
  const { appModeAsked, askAppMode } = useDisplayPreferences();
  const wants = appModeAsked === false ? false : appModeAsked === true ? askAppMode !== false : null;
  const place = useAfterSignIn({ id: 'easy-mode', kind: 'question', wants });
  return place.active ? <Question onDone={place.done} /> : null;
}

function Question({ onDone }: { onDone: () => void }) {
  const t = useTranslation('common');
  const { appMode, update } = useDisplayPreferences();
  const [choice, setChoice] = useState<AppMode | null>(appMode ?? null);
  const [never, setNever] = useState(false);
  const [missing, setMissing] = useState(false);
  const title = useRef<HTMLHeadingElement>(null);
  const id = useId();

  const heading = t('easy.question.title', 'How would you like to use {product}?');
  const choices: { value: AppMode; label: string; line: string }[] = [
    { value: 'easy', label: t('easy.question.easy', 'Easy'), line: t('easy.question.easyLine', 'Large text and a few big buttons. One thing at a time.') },
    { value: 'full', label: t('easy.question.full', 'Full'), line: t('easy.question.fullLine', 'Everything on the screen, with the whole menu.') },
  ];

  const answer = () => {
    if (choice === null) {
      setMissing(true);
      return;
    }
    update({ appMode: choice, askAppMode: !never });
    onDone();
  };

  return (
    <Dialog.Root open onOpenChange={(open) => !open && onDone()}>
      <Dialog.Portal>
        <Dialog.Content
          data-easy-frame=""
          data-easy-question=""
          aria-describedby={undefined}
          onOpenAutoFocus={(event) => {
            event.preventDefault();
            title.current?.focus();
          }}
          className="fixed inset-0 z-50 overflow-auto bg-background pt-[env(safe-area-inset-top)] pr-[env(safe-area-inset-right)] pb-[env(safe-area-inset-bottom)] pl-[env(safe-area-inset-left)] text-base text-foreground outline-none"
        >
          <div className="flex min-h-18 items-center justify-between gap-3 border-b border-border bg-card px-3 py-2 sm:px-4">
            <div className="min-w-0 [&_p]:line-clamp-2 [&_p]:text-lg [&_p]:leading-tight">
              <ProductBrand />
            </div>
            <EasyThemeSwitch />
          </div>
          <div className="mx-auto grid w-full max-w-[53.75rem] gap-6 p-4 sm:p-8">
            <Dialog.Title asChild>
              <h1 ref={title} tabIndex={-1} className="text-xl leading-snug font-semibold text-balance text-heading outline-none sm:text-2xl">
                {heading}
              </h1>
            </Dialog.Title>
            <div role="radiogroup" aria-label={heading} data-easy-group="" className="grid auto-rows-fr gap-3 sm:grid-cols-2 sm:gap-5">
              {choices.map((one) => (
                <label
                  key={one.value}
                  className="grid cursor-pointer grid-cols-[7rem_minmax(0,1fr)] content-start gap-x-3.5 gap-y-1 rounded-dialog border border-input bg-card p-3.5 hover:bg-muted has-checked:border-primary has-checked:ring-2 has-checked:ring-primary has-checked:ring-inset has-focus-visible:outline-2 has-focus-visible:outline-offset-4 has-focus-visible:outline-ring sm:grid-cols-1 sm:gap-y-3 sm:p-5"
                >
                  <input
                    type="radio"
                    name={`${id}-mode`}
                    value={one.value}
                    className="peer sr-only"
                    aria-labelledby={`${id}-${one.value}`}
                    aria-describedby={`${id}-${one.value}-line`}
                    checked={choice === one.value}
                    onChange={() => {
                      setChoice(one.value);
                      setMissing(false);
                    }}
                  />
                  <Picture mode={one.value} />
                  <span className="flex items-center gap-2.5 text-lg font-semibold">
                    <span aria-hidden="true" className="grid size-7 shrink-0 place-items-center rounded-full border-2 border-input [:checked~*_&]:border-primary">
                      <span className="hidden size-3.5 rounded-full bg-primary [:checked~*_&]:block" />
                    </span>
                    <span id={`${id}-${one.value}`}>{one.label}</span>
                  </span>
                  <span id={`${id}-${one.value}-line`} className="text-sm max-sm:col-start-2">
                    {one.line}
                  </span>
                </label>
              ))}
            </div>
            {missing && <EasyProblem>{t('easy.question.missing', 'Choose Easy or Full first.')}</EasyProblem>}
            <label className="flex min-h-14 cursor-pointer items-center gap-4 justify-self-start">
              <Checkbox checked={never} onCheckedChange={(checked) => setNever(checked === true)} className="size-7 [&_svg]:size-5" />
              {t('easy.question.never', 'Don\'t ask me again')}
            </label>
            <div className="grid sm:max-w-72">
              <EasyButton main label={t('easy.question.continue', 'Continue')} onClick={answer} />
            </div>
            <p className="text-sm">{t('easy.question.later', 'You can change it any time in My settings.')}</p>
          </div>
        </Dialog.Content>
      </Dialog.Portal>
    </Dialog.Root>
  );
}

/** A small drawing of each: a few large blocks, or a menu and many small ones. It mirrors in Arabic. */
function Picture({ mode }: { mode: AppMode }) {
  const className = 'h-auto max-h-56 w-full rounded-control border border-border bg-background max-sm:row-span-2 rtl:-scale-x-100';
  if (mode === 'easy') {
    return (
      <svg viewBox="0 0 160 100" aria-hidden="true" className={className}>
        <rect x="16" y="13" width="74" height="9" rx="4.5" className="fill-foreground" />
        <rect x="16" y="30" width="128" height="24" rx="6" className="fill-primary" />
        {[16, 84].map((x) => (
          <rect key={x} x={x} y="63" width="60" height="25" rx="6" className="fill-card stroke-input" />
        ))}
      </svg>
    );
  }
  return (
    <svg viewBox="0 0 160 100" aria-hidden="true" className={className}>
      <rect width="36" height="100" className="fill-card" />
      {[10, 20, 30, 40, 50, 60, 70].map((y) => (
        <rect key={y} x="7" y={y} width="22" height="4" rx="2" className="fill-input" />
      ))}
      <rect x="44" y="9" width="40" height="6" rx="3" className="fill-foreground" />
      {[44, 82, 120].map((x) => (
        <rect key={x} x={x} y="22" width="33" height="20" rx="3" strokeWidth="0.6" className="fill-card stroke-input" />
      ))}
      <rect x="44" y="48" width="109" height="44" rx="3" strokeWidth="0.6" className="fill-card stroke-input" />
      {[55, 63, 71, 79, 87].map((y) => (
        <rect key={y} x="49" y={y} width="99" height="2" rx="1" className="fill-input" />
      ))}
    </svg>
  );
}
