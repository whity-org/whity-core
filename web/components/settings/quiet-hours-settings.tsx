'use client';

/**
 * My settings › Notifications › Quiet hours (design section 47 §6, WHIT-1499):
 * when nothing is pushed to this person's devices, in every workspace. Days off
 * are whole days. A change is saved with Save, since the parts belong together.
 */

import { useEffect, useState } from 'react';
import { Button } from '@whity/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@whity/ui/card';
import { Input } from '@whity/ui/input';
import { Skeleton } from '@whity/ui/skeleton';
import { Switch } from '@whity/ui/switch';
import { deviceTimeZone } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import type { components } from '@whity/api-client';
import { FieldSelect } from '@/components/field-select';
import { api } from '@/lib/api/client';
import { useToast } from '@/lib/toast-context';
import { zoneNames } from '@/lib/time-zones';
import { cn } from '@/lib/utils';

type Hours = components['schemas']['QuietHours'];

export function QuietHoursSettings() {
  const t = useTranslation('auth');
  const { addToast } = useToast();
  const [saved, setSaved] = useState<Hours | null>(null);
  const [hours, setHours] = useState<Hours | null>(null);
  const [failed, setFailed] = useState(false);
  const [busy, setBusy] = useState(false);

  useEffect(() => {
    let live = true;
    void api.GET('/api/v1/me/quiet-hours').then(({ data }) => {
      if (!live) return;
      if (!data) {
        setFailed(true);
        return;
      }
      setSaved(data.data);
      setHours(data.data);
    });
    return () => {
      live = false;
    };
  }, []);

  const save = async (next: Hours) => {
    setBusy(true);
    const { data } = await api.PUT('/api/v1/me/quiet-hours', { body: next });
    setBusy(false);
    if (data) {
      setSaved(data.data);
      setHours(data.data);
      addToast(t('settings.quiet.saved', 'Quiet hours saved'), 'success');
    } else {
      // The switch goes back; what was typed stays to try again.
      setHours((h) => (h && saved ? { ...h, on: saved.on } : h));
      addToast(t('settings.quiet.error', 'Your quiet hours were not saved. Please try again.'), 'error');
    }
  };

  if (failed) return null;

  const days = [
    t('settings.quiet.day0', 'Sun'),
    t('settings.quiet.day1', 'Mon'),
    t('settings.quiet.day2', 'Tue'),
    t('settings.quiet.day3', 'Wed'),
    t('settings.quiet.day4', 'Thu'),
    t('settings.quiet.day5', 'Fri'),
    t('settings.quiet.day6', 'Sat'),
  ];
  const set = (change: Partial<Hours>) => setHours((h) => (h ? { ...h, ...change } : h));
  const turn = (on: boolean) => {
    if (!hours) return;
    const next = { ...hours, on, time_zone: hours.time_zone ?? deviceTimeZone() ?? 'UTC' };
    setHours(next);
    void save(next);
  };

  return (
    <Card data-testid="quiet-hours">
      <CardHeader>
        <CardTitle>{t('settings.quiet.title', 'Quiet hours')}</CardTitle>
        <CardDescription>
          {t('settings.quiet.description', 'Nothing comes to your devices then, in any of your workspaces. Chat and your Inbox fill as usual, and security notifications always come.')}
        </CardDescription>
      </CardHeader>
      <CardContent className="grid gap-5">
        {hours === null ? (
          <Skeleton className="h-10 w-full" />
        ) : (
          <>
            <label className="flex items-center justify-between gap-4">
              <span className="text-sm font-medium">{t('settings.quiet.on', 'Use quiet hours')}</span>
              <Switch checked={hours.on} disabled={busy} onCheckedChange={turn} />
            </label>
            {hours.on && (
              <form
                className="grid gap-5"
                onSubmit={(e) => {
                  e.preventDefault();
                  void save(hours);
                }}
              >
                <div className="flex flex-wrap gap-3">
                  <div className="w-36">
                    <Input label={t('settings.quiet.from', 'From')} type="time" value={hours.from} onChange={(e) => set({ from: e.target.value })} />
                  </div>
                  <div className="w-36">
                    <Input label={t('settings.quiet.to', 'To')} type="time" value={hours.to} onChange={(e) => set({ to: e.target.value })} />
                  </div>
                </div>
                <fieldset className="grid gap-2">
                  <legend className="mb-2 text-sm">{t('settings.quiet.daysOff', 'Days off, quiet all day')}</legend>
                  <div className="flex flex-wrap gap-1.5">
                    {days.map((name, d) => {
                      const off = hours.days_off.includes(d);
                      return (
                        <button
                          key={d}
                          type="button"
                          aria-pressed={off}
                          onClick={() => set({ days_off: off ? hours.days_off.filter((x) => x !== d) : [...hours.days_off, d].sort((a, b) => a - b) })}
                          className={cn(
                            'h-8 rounded-full border px-3 text-sm max-sm:h-12 max-sm:px-4 max-sm:text-base',
                            off ? 'border-primary-tint bg-primary-tint text-primary-tint-foreground' : 'border-border hover:bg-muted'
                          )}
                        >
                          {name}
                        </button>
                      );
                    })}
                  </div>
                </fieldset>
                <div className="grid max-w-sm gap-1.5 text-sm">
                  <label htmlFor="quiet-zone">{t('settings.quiet.zone', 'Time zone')}</label>
                  <div dir="ltr">
                    <FieldSelect
                      id="quiet-zone"
                      value={hours.time_zone ?? ''}
                      options={[...new Set([...(hours.time_zone ? [hours.time_zone] : []), ...zoneNames()])].map((zone) => ({ value: zone, label: zone }))}
                      onChange={(zone) => set({ time_zone: zone })}
                    />
                  </div>
                </div>
                <div>
                  <Button type="submit" variant="outline" disabled={busy || hours.from === '' || hours.to === '' || JSON.stringify(hours) === JSON.stringify(saved)}>
                    {t('settings.quiet.save', 'Save')}
                  </Button>
                </div>
              </form>
            )}
          </>
        )}
      </CardContent>
    </Card>
  );
}
