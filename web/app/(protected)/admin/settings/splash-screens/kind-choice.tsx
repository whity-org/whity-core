'use client';

/**
 * What the operator's splash is (docs/design/52-splash-screens.md section 3).
 * Nothing is chosen at first, and it can't be published without a choice: a
 * workspace may turn off every kind but a required notice, so that one says
 * what it is about and why.
 */
import { Alert, AlertDescription } from '@whity/ui/alert';
import { RadioGroup, RadioGroupItem } from '@whity/ui/radio-group';
import { Textarea } from '@whity/ui/textarea';
import { useTranslation } from '@whity/features/i18n';
import { Choice, Field } from './fields';
import { useSplashWords, type Splash, type SplashKind } from './splash-shared';

const REASON_MAX = 240;

export function KindChoice({
  splash,
  wrong,
  disabled,
  onChange,
}: {
  splash: Pick<Splash, 'kind' | 'notice_for' | 'reason'>;
  wrong: Record<string, string>;
  disabled: boolean;
  onChange: (patch: Partial<Pick<Splash, 'kind' | 'notice_for' | 'reason'>>) => void;
}) {
  const t = useTranslation('admin');
  const words = useSplashWords(true);
  const kinds: readonly (readonly [SplashKind, string])[] = [
    ['required', t('splashes.kind.requiredHint', 'Security, maintenance, changed terms or a payment problem. Always shown, on every plan.')],
    ['new', t('splashes.kind.newHint', 'A new feature. Paid workspaces can turn these off.')],
    ['tips', t('splashes.kind.tipsHint', 'How to do something better. Paid workspaces can turn these off.')],
    ['offers', t('splashes.kind.offersHint', 'A plan, a price or an event. Paid workspaces can turn these off.')],
  ];

  return (
    <div className="grid gap-4 rounded-card border border-border bg-card p-4">
      <div className="grid gap-2">
        <span id="splash-kind-label" className="text-sm font-medium">
          {t('splashes.kind', 'What kind it is')}
        </span>
        <RadioGroup
          value={splash.kind ?? ''}
          disabled={disabled}
          onValueChange={(kind) => onChange({ kind: kind as SplashKind })}
          aria-labelledby="splash-kind-label"
          aria-describedby={wrong.kind ? 'splash-kind-error' : undefined}
          className="gap-1"
        >
          {kinds.map(([kind, hint]) => (
            <label key={kind} className="flex min-h-12 items-start gap-3 rounded-control py-1.5 text-sm">
              <RadioGroupItem value={kind} className="mt-0.5" aria-labelledby={`splash-kind-${kind}`} aria-describedby={`splash-kind-${kind}-hint`} />
              <span className="grid gap-0.5">
                <span id={`splash-kind-${kind}`} className="font-medium">
                  {words.kind(kind)}
                </span>
                <span id={`splash-kind-${kind}-hint`} className="text-xs text-muted-foreground">
                  {hint}
                </span>
              </span>
            </label>
          ))}
        </RadioGroup>
        {wrong.kind && (
          <p id="splash-kind-error" className="text-xs text-error-text">
            {wrong.kind}
          </p>
        )}
      </div>

      {splash.kind === 'required' && (
        <div className="grid gap-4 border-t border-divider pt-4">
          <Alert>
            <AlertDescription>
              {t('splashes.required.rule', 'Only for what people must know. An offer or a new feature must not go out as a required notice.')}
            </AlertDescription>
          </Alert>
          <Choice
            id="splash-notice-for"
            label={t('splashes.required.about', 'What it is about')}
            value={splash.notice_for}
            placeholder={t('splashes.required.choose', 'Choose one')}
            error={wrong.notice_for}
            disabled={disabled}
            onChange={(about) => onChange({ notice_for: about })}
            options={[
              ['security', t('splashes.required.security', 'Security')],
              ['maintenance', t('splashes.required.maintenance', 'Maintenance')],
              ['terms', t('splashes.required.terms', 'Changed terms')],
              ['payment', t('splashes.required.payment', 'A payment problem')],
            ]}
          />
          <Field
            id="splash-reason"
            label={t('splashes.required.reason', 'Why everybody must see it')}
            error={wrong.reason}
            hint={t('splashes.required.reasonHint', 'Kept in the audit log with your name. The people who see the notice don’t see this.')}
          >
            <Textarea
              id="splash-reason"
              rows={2}
              maxLength={REASON_MAX}
              value={splash.reason}
              disabled={disabled}
              aria-invalid={wrong.reason !== undefined}
              aria-describedby="splash-reason-hint"
              onChange={(event) => onChange({ reason: event.target.value })}
            />
          </Field>
        </div>
      )}
    </div>
  );
}
