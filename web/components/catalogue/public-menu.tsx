'use client';

/**
 * A workspace's menu as its customers see it (WHIT-1520, design section 45
 * §6.1; SU.1, SU.10): what is on sale, its prices and choices, and whether the
 * shop is open, in the workspace's own logo and colours. Nobody is signed in,
 * and nothing can be ordered here yet.
 */

import { useEffect, useState } from 'react';
import { PublicShell } from '@/components/auth/public-shell';
import { useCalendarWords } from '@/components/calendar/use-calendar-words';
import type { WorkspaceBrand } from '@/lib/branding-context';
import { isoWeekdayIn, loadPublicMenu, publicPhotoUrl, type MenuLoad, type PublicHours, type PublicListing, type PublicMenu } from '@/lib/catalogue/public-menu';
import { quantityText } from '@/lib/inventory/api';
import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@whity/ui/card';
import { Icon } from '@whity/ui/icon';
import { Money } from '@whity/ui/money/money';
import { Skeleton } from '@whity/ui/skeleton';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import { useText } from './bits';

export function PublicMenuScreen({ workspace }: { workspace: string }) {
  const t = useTranslation('customer');
  const [load, setLoad] = useState<MenuLoad | null>(null);
  const [attempt, setAttempt] = useState(0);

  useEffect(() => {
    let left = false;
    void loadPublicMenu(workspace).then((found) => {
      if (!left) setLoad(found);
    });
    return () => {
      left = true;
    };
  }, [workspace, attempt]);

  if (load === null) {
    return (
      <PublicShell wide>
        <Card className="border-t-4 border-t-primary" aria-busy="true" data-testid="menu-loading">
          <CardHeader>
            <Skeleton className="h-7 w-2/3" />
            <Skeleton className="h-5 w-1/2" />
          </CardHeader>
          <CardContent className="space-y-3">
            <span className="sr-only">{t('menu.loading', 'Loading the menu…')}</span>
            {[0, 1, 2].map((i) => (
              <Skeleton key={i} className="h-24 rounded-card" />
            ))}
          </CardContent>
        </Card>
      </PublicShell>
    );
  }

  if (load.menu === null) {
    const closed = load.why === 'closed';
    return (
      <PublicShell wide>
        <Card className="border-t-4 border-t-primary text-sm" data-testid={`menu-${load.why}`}>
          <CardHeader>
            <CardTitle className="text-xl font-semibold">
              {closed ? t('menu.closed.title', 'This menu isn’t available') : load.why === 'busy' ? t('menu.busy.title', 'Too many tries') : t('menu.failed.title', 'The menu didn’t load')}
            </CardTitle>
            <CardDescription className="text-sm">
              {closed
                ? t('menu.closed.hint', 'The address may be wrong, or the shop isn’t showing its menu right now. Check the link they gave you, or contact them.')
                : load.why === 'busy'
                  ? t('menu.busy.hint', 'Too many tries from this connection. Wait a few minutes and try again.')
                  : t('menu.failed.hint', 'Check your connection and try again.')}
            </CardDescription>
          </CardHeader>
          {!closed && (
            <CardContent>
              <Button
                variant="outline"
                onClick={() => {
                  setLoad(null);
                  setAttempt((n) => n + 1);
                }}
              >
                {t('menu.retry', 'Try again')}
              </Button>
            </CardContent>
          )}
        </Card>
      </PublicShell>
    );
  }

  return (
    <PublicShell wide brand={load.menu.brand as unknown as WorkspaceBrand}>
      <Menu workspace={workspace} menu={load.menu} />
    </PublicShell>
  );
}

function Menu({ workspace, menu }: { workspace: string; menu: PublicMenu }) {
  const t = useTranslation('customer');
  const text = useText();
  const sections = menu.sections.filter((s) => s.listings.length > 0);
  const title = (name: PublicMenu['sections'][number]['name']) => (name === null ? (sections.length > 1 ? t('menu.other', 'More') : null) : text(name));

  return (
    <div className="space-y-6 text-sm" data-testid="public-menu">
      <Card className="border-t-4 border-t-primary">
        <CardHeader>
          <CardTitle className="text-xl font-semibold">
            <h1 className="m-0 text-xl font-semibold">{menu.workspace.name}</h1>
          </CardTitle>
          <CardDescription className="text-sm">
            <OpenNow hours={menu.hours} />
          </CardDescription>
        </CardHeader>
        {menu.hours.is_set && (
          <CardContent>
            <Week hours={menu.hours} />
          </CardContent>
        )}
      </Card>

      {sections.length === 0 && (
        <Card>
          <CardContent>
            <p className="m-0 text-muted-foreground">{t('menu.empty', 'Nothing is on the menu right now. Come back later.')}</p>
          </CardContent>
        </Card>
      )}

      {sections.length > 1 && (
        <nav aria-label={t('menu.sections', 'Sections')} className="flex flex-wrap gap-2">
          {sections.map((s) => (
            <a
              key={s.id ?? 'other'}
              href={`#section-${s.id ?? 'other'}`}
              className="inline-flex min-h-10 items-center rounded-control border border-border bg-card px-3 font-medium text-foreground outline-none hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring/30"
            >
              {title(s.name)}
            </a>
          ))}
        </nav>
      )}

      {sections.map((s) => (
        <section key={s.id ?? 'other'} id={`section-${s.id ?? 'other'}`} className="flex scroll-mt-4 flex-col gap-3">
          {title(s.name) !== null && <h2 className="m-0 text-lg font-semibold text-foreground">{title(s.name)}</h2>}
          <Card className="py-0">
            <ul className="divide-y divide-divider px-4">
              {s.listings.map((listing) => (
                <Item key={listing.id} workspace={workspace} listing={listing} />
              ))}
            </ul>
          </Card>
        </section>
      ))}
    </div>
  );
}

function Item({ workspace, listing }: { workspace: string; listing: PublicListing }) {
  const t = useTranslation('customer');
  const text = useText();
  const dates = useDateDisplay({ timeZone: listing.hours?.time_zone });
  const photo = listing.media[0];
  const description = text(listing.description);
  const prices = listing.variants.map((v) => v.price_minor);
  const lowest = prices.length > 0 ? Math.min(...prices) : listing.price_minor;
  const starts = listing.priced_by_rule || (prices.length > 0 && Math.max(...prices) !== lowest);
  const unit = text(listing.unit.name, listing.unit.code);
  const notNow = listing.hours !== null && !listing.hours.open_now;
  const nextTime = listing.hours?.opens_at ? dates.dateTime(listing.hours.opens_at) : null;
  // "At most 10" for things sold one by one, "At least 0.25 kg" by weight.
  const limitUnit = listing.sell_by === 'weight' ? unit : '';
  const limits = [
    ...(listing.min_quantity !== null && Number(listing.min_quantity) > 0 ? [t('menu.min', 'At least {quantity} {unit}', { quantity: quantityText(listing.min_quantity), unit: limitUnit }).trim()] : []),
    ...(listing.max_quantity !== null ? [t('menu.max', 'At most {quantity} {unit}', { quantity: quantityText(listing.max_quantity), unit: limitUnit }).trim()] : []),
  ];

  return (
    <li className="py-4" data-testid={`menu-item-${listing.id}`}>
      <div className="flex items-start gap-4">
        <div className="min-w-0 flex-1 space-y-1">
          <h3 className="m-0 text-base font-semibold break-words text-foreground">{text(listing.name)}</h3>
          {description !== '' && <p className="m-0 break-words whitespace-pre-line text-muted-foreground">{description}</p>}
          <p className="m-0 flex flex-wrap items-center gap-2 text-foreground">
            <span>
              {starts && <span className="text-muted-foreground">{t('menu.from', 'From')} </span>}
              <Money minor={lowest} currency={listing.currency} />
              {listing.sell_by === 'weight' && <span className="text-muted-foreground"> / {unit}</span>}
            </span>
            {listing.sold_out && <Badge variant="warning">{t('menu.soldOut', 'Sold out')}</Badge>}
            {!listing.sold_out && notNow && (
              <Badge variant="outline">
                {nextTime ? t('menu.notNowUntil', 'Not now, from {when}', { when: nextTime }) : t('menu.notNow', 'Not now')}
              </Badge>
            )}
          </p>
          {limits.length > 0 && <p className="m-0 text-muted-foreground">{limits.join(' · ')}</p>}
        </div>
        {photo && (
          // A photo the workspace uploaded, served by the API at its own size.
          // eslint-disable-next-line @next/next/no-img-element
          <img src={publicPhotoUrl(workspace, photo.id)} alt={text(photo.alt)} loading="lazy" className="size-24 shrink-0 rounded-card border border-border object-cover" />
        )}
      </div>
      {(listing.variants.length > 1 || listing.addon_groups.length > 0) && (
        <details className="group mt-2">
          <summary className="inline-flex min-h-10 cursor-pointer list-none items-center gap-1 font-medium text-primary outline-none focus-visible:ring-2 focus-visible:ring-ring/30 [&::-webkit-details-marker]:hidden">
            {t('menu.choices', 'Choices')}
            <Icon name="chevron-down" size={16} className="transition-transform group-open:rotate-180 motion-reduce:transition-none" />
          </summary>
          <div className="mt-2 grid gap-4 sm:grid-cols-2">
            {listing.variants.length > 1 && (
              <Choices
                title={t('menu.variants', 'Choose one')}
                rows={listing.variants.map((v) => ({ id: v.id, name: Object.values(v.options).join(' · '), price: v.price_minor, plus: false, out: false }))}
                currency={listing.currency}
              />
            )}
            {listing.addon_groups.map((group) => (
              <Choices
                key={group.id}
                title={text(group.name)}
                rows={group.choices.map((c) => ({ id: c.id, name: text(c.name), price: c.price_minor, plus: true, out: !c.available }))}
                currency={listing.currency}
              />
            ))}
          </div>
        </details>
      )}
    </li>
  );
}

function Choices({ title, rows, currency }: { title: string; rows: { id: number; name: string; price: number; plus: boolean; out: boolean }[]; currency: string }) {
  const t = useTranslation('customer');
  return (
    <div className="min-w-0">
      <h4 className="m-0 mb-1 text-sm font-semibold text-foreground">{title}</h4>
      <ul className="space-y-1">
        {rows.map((row) => (
          <li key={row.id} className="flex items-baseline justify-between gap-3">
            <span className={row.out ? 'text-muted-foreground' : 'text-foreground'}>
              {row.name}
              {row.out && <> · {t('menu.soldOut', 'Sold out')}</>}
            </span>
            {(!row.plus || row.price > 0) && (
              <span className="whitespace-nowrap text-muted-foreground">
                {row.plus && '+ '}
                <Money minor={row.price} currency={currency} />
              </span>
            )}
          </li>
        ))}
      </ul>
    </div>
  );
}

function OpenNow({ hours }: { hours: PublicHours }) {
  const t = useTranslation('customer');
  const dates = useDateDisplay({ timeZone: hours.time_zone });
  if (!hours.is_set) return t('menu.title', 'Menu');
  const time = hours.closes_at && dates.time(hours.closes_at);
  const when = hours.opens_at && dates.dateTime(hours.opens_at);
  return (
    <span className="flex flex-wrap items-center gap-2" data-testid="menu-open-now">
      <Badge variant={hours.open_now ? 'success' : 'outline'}>{hours.open_now ? t('menu.open', 'Open now') : t('menu.shut', 'Closed now')}</Badge>
      {hours.open_now
        ? time && t('menu.until', 'Until {time}', { time })
        : when && t('menu.opens', 'Opens {when}', { when })}
    </span>
  );
}

/** The week from today on, then the days that differ. */
function Week({ hours }: { hours: PublicHours }) {
  const t = useTranslation('customer');
  const text = useText();
  const words = useCalendarWords();
  const dates = useDateDisplay({ timeZone: 'UTC' });
  // Which day it is when the page opens, where the shop is.
  const [today] = useState(() => isoWeekdayIn(hours.time_zone));
  const times = (ranges: { opens: string; closes: string }[]) =>
    ranges.length === 0 ? (
      <span className="text-muted-foreground">{t('menu.closedDay', 'Closed')}</span>
    ) : (
      <bdi dir="ltr" className="tabular-nums">
        {ranges.map((r) => `${r.opens}–${r.closes}`).join(', ')}
      </bdi>
    );
  return (
    <details className="group">
      <summary className="inline-flex min-h-10 cursor-pointer list-none items-center gap-1 font-medium text-primary outline-none focus-visible:ring-2 focus-visible:ring-ring/30 [&::-webkit-details-marker]:hidden">
        {t('menu.hours', 'Opening hours')}
        <Icon name="chevron-down" size={16} className="transition-transform group-open:rotate-180 motion-reduce:transition-none" />
      </summary>
      <dl className="mt-2 grid gap-2">
        {Array.from({ length: 7 }, (_, i) => ((today - 1 + i) % 7) + 1).map((day) => (
          <div key={day} className="flex justify-between gap-4">
            <dt className={day === today ? 'font-semibold text-foreground' : 'text-foreground'}>{words.weekday(day)}</dt>
            <dd className="m-0">{times([...hours.weekly.filter((w) => w.weekday === day)].sort((a, b) => a.opens.localeCompare(b.opens)))}</dd>
          </div>
        ))}
        {(dates.hidden ? [] : hours.dates).map((d) => (
          <div key={d.date} className="flex justify-between gap-4 border-t border-divider pt-2">
            <dt className="min-w-0 text-foreground">
              {/* @date-display-ignore: a calendar day, formatted by date() itself; noon UTC keeps it the same day */}
              {dates.date(`${d.date}T12:00:00Z`)}
              {d.note !== null && <span className="text-muted-foreground"> · {text(d.note)}</span>}
            </dt>
            <dd className="m-0">{times(d.times)}</dd>
          </div>
        ))}
      </dl>
    </details>
  );
}
