'use client';

/**
 * Starting a comparison of looks (WHIT-1819): which looks, how many people
 * each, the days, and who takes part. Workspaces with a look of their own are
 * named with the reason, and with nobody in it the button stays off.
 */
import { useEffect, useRef, useState } from 'react';
import type { components } from '@whity/api-client';
import { useLanguageCode, useTranslation, type TranslateFn } from '@whity/features/i18n';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@whity/ui/card';
import { Checkbox } from '@whity/ui/checkbox';
import { resolveText } from '@whity/plugin-sdk';
import { Input } from '@/components/ui/input';
import { api } from '@/lib/api/client';
import { useToast } from '@/lib/toast-context';
import { refusedText } from '@/lib/refused-text';

type Preview = components['schemas']['LookPreview'];
export type Skin = { id: string; name: Record<string, string> };

/** The day in the browser's own calendar, plus some days: what `<input type="date">` takes. */
export function dayAhead(days: number, from = new Date()): string {
  const day = new Date(from.getFullYear(), from.getMonth(), from.getDate() + days);
  return [day.getFullYear(), String(day.getMonth() + 1).padStart(2, '0'), String(day.getDate()).padStart(2, '0')].join('-');
}

function why(own: Preview['left_out'][number]['own'], t: TranslateFn): string {
  const words = {
    name: t('looks.own.name', 'its own name'),
    logo: t('looks.own.logo', 'its own logo'),
    look: t('looks.own.look', 'its own look'),
    theme: t('looks.own.theme', 'its own theme'),
    colour: t('looks.own.colour', 'its own colour'),
  };
  return own.length === 0 ? t('looks.own.nobody', 'nobody works there') : own.map((what) => words[what]).join(' · ');
}

export function LookStart({ skins, onStarted }: { skins: Skin[]; onStarted: () => void }) {
  const t = useTranslation('admin');
  const language = useLanguageCode() ?? 'en';
  const { addToast } = useToast();
  const [shares, setShares] = useState<Record<string, string>>(() => Object.fromEntries(skins.slice(0, 2).map((skin) => [skin.id, '50'])));
  const [without, setWithout] = useState<number[]>([]);
  const [startsOn, setStartsOn] = useState(() => dayAhead(0));
  const [endsOn, setEndsOn] = useState(() => dayAhead(30));
  const [preview, setPreview] = useState<Preview | null>(null);
  const [counts, setCounts] = useState<Pick<Preview, 'people' | 'in_several'> | null>(null);
  const [problem, setProblem] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const asked = useRef(0);
  const failed = t('looks.didNot', 'That didn’t work. Try again.');

  useEffect(() => {
    let left = false;
    api
      .POST('/api/v1/look-comparisons/preview', { body: {} })
      .then(({ data }) => {
        if (left) return;
        if (data) {
          setPreview(data.data);
          setCounts(data.data);
        }
        else setProblem(failed);
      })
      .catch(() => !left && setProblem(failed));
    return () => {
      left = true;
    };
  }, [failed]);

  const chosen = Object.entries(shares);
  const total = chosen.reduce((sum, [, share]) => sum + (Number(share) || 0), 0);
  const taking = preview?.taking_part.filter((one) => !without.includes(one.id)) ?? [];

  // Somebody can be in two workspaces, so only the server can count the people again.
  const choose = (id: number, now: boolean) => {
    const out = now ? without.filter((one) => one !== id) : [...without, id];
    const ids = preview?.taking_part.map((one) => one.id).filter((one) => !out.includes(one)) ?? [];
    setWithout(out);
    setCounts(ids.length === 0 ? { people: 0, in_several: 0 } : null);
    asked.current += 1;
    const mine = asked.current;
    if (ids.length === 0) return;
    void api
      .POST('/api/v1/look-comparisons/preview', { body: { tenant_ids: ids } })
      .then(({ data }) => mine === asked.current && data && setCounts(data.data))
      .catch(() => undefined);
  };
  const ready = chosen.length >= 2 && total === 100 && taking.length > 0;

  const start = async () => {
    setBusy(true);
    setProblem(null);
    try {
      const { response, error } = await api.POST('/api/v1/look-comparisons', {
        body: {
          looks: chosen.map(([skin, share]) => ({ skin, share: Number(share) })),
          tenant_ids: without.length === 0 ? null : taking.map((one) => one.id),
          starts_on: startsOn,
          ends_on: endsOn,
        },
      });
      if (!response.ok) {
        const said = error as { error?: string; details?: { fields?: Record<string, string> } } | undefined;
        const words = {
          fix_looks: t('looks.refused.looks', 'Choose at least two installed looks whose shares add up to 100.'),
          fix_tenant_ids: t('looks.refused.workspaces', 'A workspace you chose isn’t here any more. Load the page again.'),
          fix_starts_on: t('looks.refused.starts', 'Choose today or a later day to start.'),
          fix_ends_on: t('looks.refused.ends', 'The last day must be after the first one.'),
          look_not_chosen: t('looks.refused.lookNotChosen', 'Choose the look of this installation first.'),
          nobody_takes_part: t('looks.refused.nobody', 'Nobody would take part: every workspace has a look of its own, or nobody working in it.'),
          running_already: t('looks.refused.running', 'A comparison is running already. Stop it first.'),
        };
        const sentence = Object.values(said?.details?.fields ?? {})[0] ?? said?.error;
        setProblem(refusedText({ ...said, error: sentence }, language, words, failed, response.status));
        return;
      }
      addToast(t('looks.started', 'The comparison starts on the first day you chose.'), 'success');
      onStarted();
    } catch {
      setProblem(failed);
    } finally {
      setBusy(false);
    }
  };

  return (
    <Card data-testid="look-start">
      <CardHeader>
        <CardTitle>{t('looks.start.title', 'Start a comparison')}</CardTitle>
        <CardDescription>
          {t('looks.start.text', 'Each person gets one look and keeps it on every device. Sign-in, emails, printed papers, the name and the logos stay the same for everybody.')}
        </CardDescription>
      </CardHeader>
      <CardContent className="grid gap-6">
        <fieldset className="grid gap-3">
          <legend className="mb-2 text-sm font-semibold">{t('looks.start.looks', 'Looks, and how many of every 100 people get each')}</legend>
          {skins.map((skin) => {
            const label = resolveText(skin.name, language) ?? skin.id;
            const on = skin.id in shares;
            return (
              <div key={skin.id} className="flex min-h-11 flex-wrap items-center gap-3">
                <label className="flex min-w-48 items-center gap-2 text-sm">
                  <Checkbox
                    checked={on}
                    onCheckedChange={(now) =>
                      setShares((all) => (now === true ? { ...all, [skin.id]: '' } : Object.fromEntries(Object.entries(all).filter(([id]) => id !== skin.id))))
                    }
                  />
                  {label}
                </label>
                {on && (
                  <Input
                    type="number"
                    min={1}
                    max={99}
                    inputMode="numeric"
                    className="w-32"
                    aria-label={t('looks.start.share', 'Share for {look}, in percent', { look: label })}
                    value={shares[skin.id]}
                    onChange={(event) => setShares((all) => ({ ...all, [skin.id]: event.target.value }))}
                  />
                )}
              </div>
            );
          })}
          {chosen.length < 2 && <p className="text-sm text-error-text">{t('looks.start.two', 'Choose at least two looks.')}</p>}
          {chosen.length >= 2 && total !== 100 && (
            <p className="text-sm text-error-text">{t('looks.start.hundred', 'The shares add up to {total}. They must add up to 100.', { total: String(total) })}</p>
          )}
        </fieldset>

        <div className="flex flex-wrap gap-4">
          <label className="grid gap-1.5 text-sm font-medium">
            {t('looks.start.from', 'First day')}
            <Input type="date" value={startsOn} min={dayAhead(0)} onChange={(event) => setStartsOn(event.target.value)} />
          </label>
          <label className="grid gap-1.5 text-sm font-medium">
            {t('looks.start.to', 'Last day')}
            <Input type="date" value={endsOn} min={startsOn} onChange={(event) => setEndsOn(event.target.value)} />
          </label>
        </div>

        <fieldset className="grid gap-2" data-testid="look-who">
          <legend className="mb-2 text-sm font-semibold">{t('looks.who.title', 'Who takes part')}</legend>
          {preview === null ? (
            problem === null && <div className="h-16 animate-pulse rounded-lg bg-muted" aria-busy="true" />
          ) : (
            <>
              <p className="text-sm">
                {t('looks.who.all', 'Workspaces: {workspaces}. People: {people}.', { workspaces: String(taking.length), people: counts ? String(counts.people) : '…' })}{' '}
                {counts?.in_several === 1 && t('looks.who.twice', '1 person is in more than one of them and counts once.')}
                {(counts?.in_several ?? 0) > 1 && t('looks.who.several', '{n} people are in more than one of them and count once.', { n: String(counts?.in_several) })}
              </p>
              {taking.length === 0 && (
                <Alert variant="destructive">
                  <AlertDescription>{t('looks.who.nobody', 'Nobody would take part, so this can’t start.')}</AlertDescription>
                </Alert>
              )}
              {preview.taking_part.map((one) => (
                <label key={one.id} className="flex min-h-9 items-center gap-2 text-sm">
                  <Checkbox
                    checked={!without.includes(one.id)}
                    onCheckedChange={(now) => choose(one.id, now === true)}
                  />
                  <bdi>{one.name}</bdi>
                  <span className="text-muted-foreground">{t('looks.who.people', 'People: {n}', { n: String(one.people) })}</span>
                </label>
              ))}
              {preview.left_out.length > 0 && (
                <div className="mt-2 grid gap-1 text-sm">
                  <p className="font-medium">{t('looks.who.out', 'Left out: {n}', { n: String(preview.left_out.length) })}</p>
                  <ul className="grid gap-1 text-muted-foreground">
                    {preview.left_out.map((one) => (
                      <li key={one.id}>
                        <bdi>{one.name}</bdi>: {why(one.own, t)}
                      </li>
                    ))}
                  </ul>
                </div>
              )}
            </>
          )}
        </fieldset>

        {problem && (
          <Alert variant="destructive">
            <AlertDescription>{problem}</AlertDescription>
          </Alert>
        )}
        <div>
          <Button disabled={!ready || busy} loading={busy} onClick={() => void start()}>
            {t('looks.start.do', 'Start the comparison')}
          </Button>
        </div>
      </CardContent>
    </Card>
  );
}
