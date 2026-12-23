'use client';

/**
 * The one question about the look somebody has had for two weeks (WHIT-1819,
 * docs/design/55-compare-two-looks.md), in the moment after sign-in. Closing it
 * is "Not now", an answer too: it never comes back.
 */
import { useState } from 'react';
import { useTranslation } from '@whity/features/i18n';
import { Button } from '@whity/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@whity/ui/dialog';
import { RadioGroup, RadioGroupItem } from '@whity/ui/radio-group';
import { Textarea } from '@whity/ui/textarea';
import { useAfterSignIn } from '@/lib/after-sign-in';
import { api } from '@/lib/api/client';
import { useBranding } from '@/lib/branding-context';
import { LOOK_COOKIE } from '@/lib/look-cookie';

const STEPS = ['1', '2', '3', '4', '5'] as const;

export function LookQuestion() {
  const { look } = useBranding();
  const t = useTranslation('common');
  const [ease, setEase] = useState('');
  const [note, setNote] = useState('');
  // The page is drawn before the look is known. Only somebody who had one last time is worth waiting for.
  const [had] = useState(() => typeof document !== 'undefined' && document.cookie.includes(`${LOOK_COOKIE}=`));
  const title = t('look.ask.title', 'How easy is {product} to use with this look?');
  const place = useAfterSignIn({ id: 'look', kind: 'question', wants: look ? look.ask : had ? null : false });

  if (!place.active) return null;

  const answer = (number: string) => {
    void api
      .POST('/api/v1/me/look/answer', { body: number === '' ? {} : { ease: Number(number), note: note.trim() }, keepalive: true })
      .catch(() => undefined);
    place.done();
  };

  return (
    <Dialog open onOpenChange={(open) => !open && answer('')}>
      <DialogContent
        closeLabel={t('look.ask.notNow', 'Not now')}
        data-testid="look-question"
        // On the window, not on "1": a ring there looks like an answer already given.
        onOpenAutoFocus={(event) => {
          event.preventDefault();
          (event.currentTarget as HTMLElement | null)?.focus();
        }}
      >
        <DialogHeader>
          <DialogTitle>{title}</DialogTitle>
          <DialogDescription>{t('look.ask.lead', 'We are comparing two looks. We ask this once, and the result never shows who answered.')}</DialogDescription>
        </DialogHeader>
        <div>
          <RadioGroup value={ease} onValueChange={setEase} aria-label={title} className="grid grid-cols-5 gap-2">
            {STEPS.map((step) => (
              <label
                key={step}
                className="flex min-h-12 cursor-pointer flex-col items-center justify-center gap-1.5 rounded-control border border-input py-2 text-base font-semibold has-data-[state=checked]:border-primary has-data-[state=checked]:bg-muted"
              >
                {step}
                <RadioGroupItem value={step} />
              </label>
            ))}
          </RadioGroup>
          <div className="mt-1.5 flex justify-between text-sm text-muted-foreground">
            <span>{t('look.ask.hard', 'Hard')}</span>
            <span>{t('look.ask.easy', 'Easy')}</span>
          </div>
        </div>
        <label className="grid gap-1.5 text-sm font-medium">
          {t('look.ask.note', 'What would make it easier? (optional)')}
          <Textarea rows={3} maxLength={1000} dir="auto" value={note} onChange={(event) => setNote(event.target.value)} />
          <span className="font-normal text-muted-foreground">{t('look.ask.names', 'Please don’t write anybody’s name.')}</span>
        </label>
        <DialogFooter>
          <Button variant="ghost" onClick={() => answer('')}>
            {t('look.ask.notNow', 'Not now')}
          </Button>
          <Button disabled={ease === ''} onClick={() => answer(ease)}>
            {t('look.ask.send', 'Send')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
