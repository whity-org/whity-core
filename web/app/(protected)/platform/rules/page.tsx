'use client';

/**
 * Platform › Rules (design section 45 §4.1, MK.6): what holds for every vendor,
 * from core and from plugins. A rule is never edited: a new value counts from a
 * moment on, now or later, and the old ones stay readable.
 */

import { useState } from 'react';
import { FieldSelect } from '@/components/field-select';
import { LoadProblem } from '@/components/load-problem';
import { BasisPoints, Labelled, Problem, useLocalName, usePlatformErrorText } from '@/components/platform/bits';
import { PlatformPage, usePlatform } from '@/components/platform/platform-frame';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { PLATFORM_RULES, parsePercent, parseWhole, percentText, platformApi, type PlatformRule } from '@/lib/platform/api';
import { useToast } from '@/lib/toast-context';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import { Avatar } from '@whity/ui/avatar';
import { Button } from '@whity/ui/button';
import { parseMoney, toDecimalString } from '@whity/ui/money/currency';
import { Money } from '@whity/ui/money/money';
import { MoneyInput } from '@whity/ui/money/money-input';

type Value = number | boolean | string;

export default function RulesPage() {
  const t = useTranslation('admin');
  const name = useLocalName();
  const toast = useToast();
  const dates = useDateDisplay();
  const { has } = useCapabilities();
  const [changing, setChanging] = useState<PlatformRule | null>(null);
  const [reading, setReading] = useState<PlatformRule | null>(null);
  const rules = useFetch(() => platformApi.rules(), []);

  return (
    <PlatformPage tab="rules" description={t('marketplace.rules.description', 'What holds for every vendor. A change counts from a day on, so what was agreed before stays as it was.')}>
      {rules.error ? (
        <LoadProblem
          forbidden={rules.forbidden}
          message={t('marketplace.error.rules', 'The rules could not be loaded.')}
          onRetry={() => void rules.refetch()}
          area={t('marketplace.area', 'the platform')}
        />
      ) : rules.data === null ? (
        <div className="h-40 animate-pulse rounded-lg bg-muted" aria-busy="true" />
      ) : (
        <ul className="divide-y divide-border rounded-lg border border-border bg-card" data-testid="rules">
          {rules.data.map((rule) => (
            <li key={rule.key} className="flex flex-wrap items-center justify-between gap-x-6 gap-y-3 px-4 py-4" data-testid={`rule-${rule.key}`}>
              <div className="min-w-0 flex-1 basis-72 space-y-1">
                <p className="font-medium">{name(rule.label)}</p>
                {rule.help && <p className="text-sm text-muted-foreground">{name(rule.help)}</p>}
                {rule.next && (
                  <p className="text-sm text-muted-foreground">
                    {t('marketplace.rule.next', 'From {date}:', { date: rule.next.from ? (dates.date(rule.next.from) ?? '') : '' })} <RuleValue rule={rule} value={rule.next.value} />
                  </p>
                )}
              </div>
              <div className="font-medium">
                <RuleValue rule={rule} value={rule.value} />
                {rule.is_default && <span className="ms-2 text-sm font-normal text-muted-foreground">{t('marketplace.rule.default', 'As it comes')}</span>}
              </div>
              <div className="flex gap-2">
                {!rule.is_default && (
                  <Button variant="outline" size="sm" onClick={() => setReading(rule)}>
                    {t('marketplace.rule.history', 'History')}
                  </Button>
                )}
                {has(PLATFORM_RULES) && (
                  <Button variant="outline" size="sm" onClick={() => setChanging(rule)} data-testid={`rule-change-${rule.key}`}>
                    {t('marketplace.change', 'Change')}
                  </Button>
                )}
              </div>
            </li>
          ))}
        </ul>
      )}
      {changing && (
        <RuleDialog
          rule={changing}
          onClose={() => setChanging(null)}
          onSaved={() => {
            setChanging(null);
            toast.addToast(t('marketplace.saved', 'Saved.'), 'success');
            void rules.refetchSilent();
          }}
        />
      )}
      {reading && <RuleHistoryDialog rule={reading} onClose={() => setReading(null)} />}
    </PlatformPage>
  );
}

function RuleValue({ rule, value }: { rule: PlatformRule; value: Value }) {
  const t = useTranslation('admin');
  const name = useLocalName();
  const { platform } = usePlatform();
  if (typeof value === 'boolean') return <>{value ? t('marketplace.rule.on', 'On') : t('marketplace.rule.off', 'Off')}</>;
  if (typeof value === 'string') {
    return <>{name(rule.choices.find((choice) => choice.value === value)?.label, value)}</>;
  }
  switch (rule.unit) {
    case 'percent':
      return <BasisPoints value={value} />;
    case 'money':
      return <Money minor={value} currency={platform.currency} />;
    case 'minutes':
      return <>{t('marketplace.rule.minutes', '{count} minutes', { count: value })}</>;
    case 'days':
      return <>{t('marketplace.rule.days', '{count} days', { count: value })}</>;
    default:
      return <bdi dir="ltr">{value}</bdi>;
  }
}

/** Today as the workspace's person sees it, for the earliest day a rule can start later. */
function tomorrow(): string {
  const day = new Date(Date.now() + 86_400_000);
  return `${day.getFullYear()}-${String(day.getMonth() + 1).padStart(2, '0')}-${String(day.getDate()).padStart(2, '0')}`;
}

function RuleDialog({ rule, onClose, onSaved }: { rule: PlatformRule; onClose: () => void; onSaved: () => void }) {
  const t = useTranslation('admin');
  const name = useLocalName();
  const errorText = usePlatformErrorText();
  const { platform } = usePlatform();
  const [text, setText] = useState(() =>
    typeof rule.value !== 'number' ? String(rule.value) : rule.unit === 'percent' ? percentText(rule.value) : rule.unit === 'money' ? toDecimalString(rule.value, platform.currency) : String(rule.value)
  );
  const [from, setFrom] = useState('');
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  const typed = (): Value | null => {
    if (rule.type === 'bool') return text === 'true';
    if (rule.type === 'choice') return text;
    if (rule.unit === 'percent') return parsePercent(text);
    if (rule.unit !== 'money') return parseWhole(text);
    try {
      return parseMoney(text, platform.currency);
    } catch {
      return null;
    }
  };
  const save = async () => {
    const value = typed();
    if (value === null) {
      setProblem(
        rule.unit === 'percent' ? t('marketplace.badPercent', 'A commission is a percentage from 0 to 100, such as 12.5.') : t('marketplace.rule.bad', 'That doesn’t look right. Type a number, such as 30.')
      );
      return;
    }
    setBusy(true);
    setProblem(null);
    try {
      // The start of that day where the person is.
      await platformApi.setRule(rule.key, value, from === '' ? null : new Date(`${from}T00:00:00`).toISOString());
      onSaved();
    } catch (e) {
      setProblem(errorText(e));
      setBusy(false);
    }
  };
  const label = t('marketplace.rule.value', 'New value');

  return (
    <Dialog open onOpenChange={(o) => !o && onClose()}>
      <DialogContent data-testid="rule-dialog">
        <DialogHeader>
          <DialogTitle>{name(rule.label)}</DialogTitle>
          {rule.help && <DialogDescription>{name(rule.help)}</DialogDescription>}
        </DialogHeader>
        <div className="grid gap-4">
          {rule.type === 'bool' || rule.type === 'choice' ? (
            <Labelled id="rule-value" label={label}>
              <FieldSelect
                id="rule-value"
                value={text}
                onChange={setText}
                options={
                  rule.type === 'choice'
                    ? rule.choices.map((choice) => ({ value: choice.value, label: name(choice.label) }))
                    : [
                        { value: 'true', label: t('marketplace.rule.on', 'On') },
                        { value: 'false', label: t('marketplace.rule.off', 'Off') },
                      ]
                }
              />
            </Labelled>
          ) : rule.unit === 'money' ? (
            <Labelled id="rule-value" label={label}>
              <MoneyInput id="rule-value" currency={platform.currency} value={text} onValueChange={setText} />
            </Labelled>
          ) : (
            <Input
              id="rule-value"
              dir="ltr"
              inputMode="decimal"
              label={
                rule.unit === 'percent'
                  ? t('marketplace.rule.valuePercent', 'New value, %')
                  : rule.unit === 'minutes'
                    ? t('marketplace.rule.valueMinutes', 'New value, in minutes')
                    : rule.unit === 'days'
                      ? t('marketplace.rule.valueDays', 'New value, in days')
                      : label
              }
              value={text}
              onChange={(e) => setText(e.target.value)}
              data-testid="rule-value"
            />
          )}
          <Input
            id="rule-from"
            type="date"
            min={tomorrow()}
            label={t('marketplace.rule.from', 'From which day')}
            helperText={t('marketplace.rule.fromHint', 'Leave it empty to start now.')}
            value={from}
            onChange={(e) => setFrom(e.target.value)}
          />
        </div>
        <Problem>{problem}</Problem>
        <DialogFooter>
          <Button variant="outline" onClick={onClose} disabled={busy}>
            {t('action.cancel', 'Cancel')}
          </Button>
          <Button onClick={() => void save()} loading={busy} data-testid="rule-save">
            {t('marketplace.save', 'Save changes')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

function RuleHistoryDialog({ rule, onClose }: { rule: PlatformRule; onClose: () => void }) {
  const t = useTranslation('admin');
  const name = useLocalName();
  const dates = useDateDisplay();
  const history = useFetch(() => platformApi.ruleHistory(rule.key), [rule.key]);

  return (
    <Dialog open onOpenChange={(o) => !o && onClose()}>
      <DialogContent data-testid="rule-history" className="max-h-[90vh] overflow-y-auto">
        <DialogHeader>
          <DialogTitle>{name(rule.label)}</DialogTitle>
          <DialogDescription>{t('marketplace.rule.historyHint', 'Every value it has had, newest first.')}</DialogDescription>
        </DialogHeader>
        {history.error && <Problem>{t('marketplace.error.history', 'The history could not be loaded. Close this and try again.')}</Problem>}
        {history.loading && <div className="h-24 animate-pulse rounded-lg bg-muted" aria-busy="true" />}
        <ul className="divide-y divide-border">
          {(history.data ?? []).map((entry, index) => (
            <li key={index} className="flex min-h-12 flex-wrap items-center justify-between gap-3 py-2">
              <span className="font-medium">
                <RuleValue rule={rule} value={entry.value} />
              </span>
              <span className="inline-flex flex-wrap items-center gap-2 text-sm text-muted-foreground">
                {entry.from && t('marketplace.rule.since', 'From {date}', { date: dates.date(entry.from) ?? '' })}
                {entry.set_by && (
                  <span className="inline-flex items-center gap-2 text-foreground">
                    <Avatar name={entry.set_by.name} personId={entry.set_by.id} size={24} />
                    {entry.set_by.name}
                  </span>
                )}
              </span>
            </li>
          ))}
        </ul>
        <DialogFooter>
          <Button variant="outline" onClick={onClose}>
            {t('marketplace.close', 'Close')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
