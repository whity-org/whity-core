'use client';

/**
 * What a loyalty programme is (WHIT-1522): its name and a line for customers,
 * what a purchase earns (points only), how many can be added at once, how long
 * they last, and levels. Used to make one and to change one.
 */

import { Input } from '@/components/ui/input';
import type { LoyaltyKind, LoyaltyProgram, LoyaltyProgramRequest } from '@/lib/loyalty/api';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { parseMoney, toDecimalString } from '@whity/ui/money/currency';
import { MoneyInput } from '@whity/ui/money/money-input';
import { Switch } from '@whity/ui/switch';
import { useTranslation } from '@whity/features/i18n';

type Names = { en: string; ar: string };
export interface ProgramDraft {
  kind: LoyaltyKind;
  name: Names;
  description: Names;
  /** What a purchase earns; null when staff say how many. */
  earn: { points: string; per: string; currency: string } | null;
  most: string;
  /** Null when they last for ever. */
  days: string | null;
  tiers: { key: string; name: Names; from: string; percent: string }[];
}

const MOST_TIERS = 6;

export function draftOf(program: LoyaltyProgram): ProgramDraft {
  const names = (x: { en?: string; ar?: string } | null): Names => ({ en: x?.en ?? '', ar: x?.ar ?? '' });
  return {
    kind: program.kind,
    name: names(program.names),
    description: names(program.descriptions),
    earn: program.earn && { points: String(program.earn.points), per: toDecimalString(program.earn.per_amount_minor, program.earn.currency), currency: program.earn.currency },
    most: String(program.most_at_once),
    days: program.expire_days === null ? null : String(program.expire_days),
    tiers: program.tiers.map((tier, i) => ({ key: `t${i}`, name: names(tier.names), from: String(tier.from), percent: String(tier.earn_percent) })),
  };
}

export function emptyDraft(kind: LoyaltyKind): ProgramDraft {
  return { kind, name: { en: '', ar: '' }, description: { en: '', ar: '' }, earn: null, most: kind === 'stamps' ? '10' : '1000', days: null, tiers: [] };
}

/** A name with only the languages that were typed. */
export function typedNames(names: Names): { en?: string; ar?: string } {
  return { ...(names.en.trim() !== '' && { en: names.en.trim() }), ...(names.ar.trim() !== '' && { ar: names.ar.trim() }) };
}

const whole = (text: string, least: number, most: number): number | null => {
  const n = /^\d{1,9}$/.test(text.trim()) ? Number(text) : NaN;
  return n >= least && n <= most ? n : null;
};

/** The request for a draft, or what to change first. */
export function useProgramRequest(): (draft: ProgramDraft) => { body: LoyaltyProgramRequest } | { problem: string } {
  const t = useTranslation('admin');
  return (draft) => {
    const name = typedNames(draft.name);
    if (!name.en && !name.ar) return { problem: t('loyalty.form.needName', 'Give the programme a name, such as Coffee card.') };
    const most = whole(draft.most, 1, 1_000_000);
    if (most === null) return { problem: t('loyalty.form.badMost', 'Type the most that can be added at once, from 1 to 1,000,000.') };
    const days = draft.days === null ? null : whole(draft.days, 1, 3650);
    if (draft.days !== null && days === null) return { problem: t('loyalty.form.badDays', 'Type for how many days they last, from 1 to 3,650.') };
    let earn: LoyaltyProgramRequest['earn'] = null;
    if (draft.earn) {
      const points = whole(draft.earn.points, 1, 10_000);
      let per = 0;
      try {
        per = parseMoney(draft.earn.per, draft.earn.currency);
      } catch {
        per = 0;
      }
      if (points === null || per < 1) return { problem: t('loyalty.form.badEarn', 'Say how many points for how much spent, such as 1 point for each 1.00.') };
      earn = { points, per_amount_minor: per, currency: draft.earn.currency };
    }
    const tiers: NonNullable<LoyaltyProgramRequest['tiers']> = [];
    for (const tier of draft.tiers) {
      const tierName = typedNames(tier.name);
      const from = whole(tier.from, 0, 1_000_000);
      const percent = whole(tier.percent, 100, 1000);
      if ((!tierName.en && !tierName.ar) || from === null) return { problem: t('loyalty.form.badTier', 'Each level needs a name and where it starts.') };
      if (percent === null) return { problem: t('loyalty.form.badPercent', 'What a level earns is from 100 to 1,000 percent.') };
      tiers.push({ name: tierName, from, earn_percent: percent });
    }
    const description = typedNames(draft.description);
    return {
      body: { kind: draft.kind, name, description: description.en || description.ar ? description : null, earn, most_at_once: most, expire_days: days, tiers },
    };
  };
}

export function ProgramForm({
  draft,
  currency,
  readOnly = false,
  onChange,
}: {
  draft: ProgramDraft;
  /** The workspace's, for what a purchase earns. */
  currency: string;
  readOnly?: boolean;
  onChange: (draft: ProgramDraft) => void;
}) {
  const t = useTranslation('admin');
  const stamps = draft.kind === 'stamps';
  const set = (patch: Partial<ProgramDraft>) => onChange({ ...draft, ...patch });
  const setTier = (i: number, patch: Partial<ProgramDraft['tiers'][number]>) => set({ tiers: draft.tiers.map((tier, at) => (at === i ? { ...tier, ...patch } : tier)) });

  return (
    <fieldset disabled={readOnly} className="min-w-0 space-y-6" data-testid="loyalty-program-form">
      <div className="grid gap-4 sm:grid-cols-2">
        <Input id="loyalty-name-en" dir="ltr" lang="en" label={t('loyalty.form.nameEn', 'Name in English')} value={draft.name.en} onChange={(e) => set({ name: { ...draft.name, en: e.target.value } })} maxLength={120} />
        <Input id="loyalty-name-ar" dir="rtl" lang="ar" label={t('loyalty.form.nameAr', 'Name in Arabic')} value={draft.name.ar} onChange={(e) => set({ name: { ...draft.name, ar: e.target.value } })} maxLength={120} />
        <Input
          id="loyalty-about-en"
          dir="ltr"
          lang="en"
          label={t('loyalty.form.aboutEn', 'A line for customers, in English (optional)')}
          value={draft.description.en}
          onChange={(e) => set({ description: { ...draft.description, en: e.target.value } })}
          maxLength={500}
        />
        <Input
          id="loyalty-about-ar"
          dir="rtl"
          lang="ar"
          label={t('loyalty.form.aboutAr', 'A line for customers, in Arabic (optional)')}
          value={draft.description.ar}
          onChange={(e) => set({ description: { ...draft.description, ar: e.target.value } })}
          maxLength={500}
        />
      </div>

      <div className="space-y-4 border-t border-border pt-6">
        <h3 className="font-semibold">{t('loyalty.form.earning', 'How they are earned')}</h3>
        {!stamps && (
          <div className="space-y-3">
            <label className="flex min-h-10 items-center gap-3">
              <Switch
                checked={draft.earn !== null}
                onCheckedChange={(on) => set({ earn: on ? { points: '1', per: '', currency } : null })}
                disabled={readOnly}
                data-testid="loyalty-by-spend"
              />
              <span>{t('loyalty.form.bySpend', 'Work the points out from what the customer spent')}</span>
            </label>
            {draft.earn && (
              <div className="flex flex-wrap items-end gap-3">
                <div className="w-28">
                  <Input
                    id="loyalty-earn-points"
                    inputMode="numeric"
                    dir="ltr"
                    label={t('loyalty.add.points', 'Points')}
                    value={draft.earn.points}
                    onChange={(e) => draft.earn && set({ earn: { ...draft.earn, points: e.target.value } })}
                  />
                </div>
                <div className="flex w-48 flex-col gap-1">
                  <label htmlFor="loyalty-earn-per" className="text-xs font-semibold text-foreground">
                    {t('loyalty.form.per', 'For each')}
                  </label>
                  <MoneyInput id="loyalty-earn-per" currency={draft.earn.currency} value={draft.earn.per} onValueChange={(per) => draft.earn && set({ earn: { ...draft.earn, per } })} />
                </div>
              </div>
            )}
          </div>
        )}
        <div className="sm:w-72">
          <Input id="loyalty-most" inputMode="numeric" dir="ltr" label={t('loyalty.form.most', 'The most that can be added at once')} value={draft.most} onChange={(e) => set({ most: e.target.value })} />
        </div>
      </div>

      <div className="space-y-3 border-t border-border pt-6">
        <h3 className="font-semibold">{t('loyalty.form.lasting', 'How long they last')}</h3>
        <label className="flex min-h-10 items-center gap-3">
          <Switch checked={draft.days !== null} onCheckedChange={(on) => set({ days: on ? '365' : null })} disabled={readOnly} data-testid="loyalty-expires" />
          <span>{stamps ? t('loyalty.form.stampsExpire', 'Stamps expire') : t('loyalty.form.pointsExpire', 'Points expire')}</span>
        </label>
        {draft.days !== null && (
          <div className="sm:w-72">
            <Input id="loyalty-days" inputMode="numeric" dir="ltr" label={t('loyalty.form.days', 'Days after they were given')} value={draft.days} onChange={(e) => set({ days: e.target.value })} />
          </div>
        )}
        <p className="text-sm text-muted-foreground">{t('loyalty.form.lastingHint', 'A change counts from now on. What customers have keeps the last day it had.')}</p>
      </div>

      <div className="space-y-3 border-t border-border pt-6">
        <h3 className="font-semibold">{t('loyalty.form.tiers', 'Levels (optional)')}</h3>
        <p className="text-sm text-muted-foreground">{t('loyalty.form.tiersHint', 'Customers reach a level by everything they ever collected. Using a reward doesn’t lower it.')}</p>
        {draft.tiers.map((tier, i) => (
          <div key={tier.key} className="flex flex-wrap items-end gap-3 rounded-lg border border-border p-4" data-testid="loyalty-tier">
            <div className="min-w-40 flex-1">
              <Input id={`loyalty-tier-en-${i}`} dir="ltr" lang="en" label={t('loyalty.form.nameEn', 'Name in English')} value={tier.name.en} onChange={(e) => setTier(i, { name: { ...tier.name, en: e.target.value } })} maxLength={120} />
            </div>
            <div className="min-w-40 flex-1">
              <Input id={`loyalty-tier-ar-${i}`} dir="rtl" lang="ar" label={t('loyalty.form.nameAr', 'Name in Arabic')} value={tier.name.ar} onChange={(e) => setTier(i, { name: { ...tier.name, ar: e.target.value } })} maxLength={120} />
            </div>
            <div className="w-32">
              <Input id={`loyalty-tier-from-${i}`} inputMode="numeric" dir="ltr" label={t('loyalty.form.from', 'Starts at')} value={tier.from} onChange={(e) => setTier(i, { from: e.target.value })} />
            </div>
            {draft.earn && (
              <div className="w-36">
                <Input id={`loyalty-tier-percent-${i}`} inputMode="numeric" dir="ltr" label={t('loyalty.form.percent', 'Earns, in percent')} value={tier.percent} onChange={(e) => setTier(i, { percent: e.target.value })} />
              </div>
            )}
            {!readOnly && (
              <Button type="button" variant="outline" onClick={() => set({ tiers: draft.tiers.filter((_, at) => at !== i) })}>
                {t('loyalty.form.removeTier', 'Remove')}
              </Button>
            )}
          </div>
        ))}
        {!readOnly && draft.tiers.length < MOST_TIERS && (
          <Button
            type="button"
            variant="outline"
            onClick={() => set({ tiers: [...draft.tiers, { key: `n${Date.now()}`, name: { en: '', ar: '' }, from: '', percent: '100' }] })}
            data-testid="loyalty-add-tier"
          >
            <Icon name="plus" />
            {t('loyalty.form.addTier', 'Add a level')}
          </Button>
        )}
      </div>
    </fieldset>
  );
}
