'use client';

/**
 * Settings › Splash screens (WHIT-1804, docs/design/52-splash-screens.md
 * section 4): the workspace's splash screens with their state, dates, who sees
 * them and the totals. In the system workspace they are the operator's, for
 * every workspace. New splash screen makes a draft and opens it.
 */
import Link from 'next/link';
import { useRouter } from 'next/navigation';
import { useState } from 'react';
import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { Card, CardContent } from '@whity/ui/card';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuSeparator, DropdownMenuTrigger } from '@whity/ui/dropdown-menu';
import { EmptyState } from '@whity/ui/empty-state';
import { Icon } from '@whity/ui/icon';
import { AreaError, LoadingRows } from '@whity/ui/page-states';
import { Switch } from '@whity/ui/switch';
import { useDateDisplay } from '@whity/features/datetime';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { AdminHeader } from '@/components/admin/admin-header';
import { AccessDenied } from '@/components/ui/access-denied';
import { useFetch } from '@/hooks/useFetch';
import { isoDay } from '@/lib/accounting/api';
import { api } from '@/lib/api/client';
import { useAuth } from '@/lib/auth-context';
import { ForbiddenError } from '@/lib/forbidden';
import { useToast } from '@/lib/toast-context';
import { SYSTEM_TENANT_ID } from '../settings-shared';
import { StateBadge } from './state-badge';
import { SPLASHES_HREF, splashState, useSplashWords, type Splash, type SplashSettings } from './splash-shared';

export default function SplashScreensPage() {
  const t = useTranslation('admin');
  const dates = useDateDisplay();
  const router = useRouter();
  const { addToast } = useToast();
  const { user } = useAuth();
  const operator = user?.tenant_id === SYSTEM_TENANT_ID;
  const words = useSplashWords(operator);
  const arabic = useLanguageCode() === 'ar';
  const [busy, setBusy] = useState(false);

  const { data, loading, error, forbidden, refetch, refetchSilent } = useFetch<{ list: Splash[]; settings: SplashSettings }>(async () => {
    const [list, settings] = await Promise.all([api.GET('/api/v1/splashes'), api.GET('/api/v1/splashes/settings')]);
    if (list.response.status === 403) throw new ForbiddenError();
    if (!list.data || !settings.data) throw new Error('failed');
    return { list: list.data.data, settings: settings.data.data };
  }, []);

  if (forbidden) {
    return <AccessDenied description={t('splashes.accessDenied', 'Ask a workspace admin for the permission to make splash screens.')} />;
  }

  const make = async (from?: string) => {
    setBusy(true);
    const made = await api.POST('/api/v1/splashes', { body: from === undefined ? {} : { start_from: from } });
    if (made.data) {
      router.push(`${SPLASHES_HREF}/${made.data.data.id}`);
      return;
    }
    setBusy(false);
    addToast(words.refusal(made.error).message, 'error');
  };

  const showNews = async (shown: boolean) => {
    const { error: refused } = await api.PUT('/api/v1/splashes/settings', { body: { news_hidden: !shown } });
    if (refused) addToast(words.refusal(refused).message, 'error');
    else addToast(shown ? t('splashes.news.on', 'News is on') : t('splashes.news.off', 'News is off'), 'success');
    await refetchSilent();
  };

  const today = isoDay(new Date());
  const days = (splash: Splash) => {
    const from = splash.starts_on && dates.date(splash.starts_on);
    const until = splash.ends_on && dates.date(splash.ends_on);
    if (from && until) return t('splashes.days.both', '{from} to {until}', { from, until });
    if (from) return t('splashes.days.from', 'From {from}', { from });
    if (until) return t('splashes.days.until', 'Until {until}', { until });
    return t('splashes.days.none', 'No dates');
  };
  const columns = [
    t('splashes.col.name', 'Splash screen'),
    t('splashes.col.days', 'Dates'),
    t('splashes.col.who', 'Who sees it'),
    t('splashes.col.shown', 'Shown to'),
    t('splashes.col.opened', 'Opened'),
  ];
  const ready = data?.settings.ready ?? [];
  const button = (
    <Button onClick={ready.length === 0 ? () => void make() : undefined} loading={busy} data-testid="splash-new">
      <Icon name="plus" size={16} />
      {t('splashes.new', 'New splash screen')}
    </Button>
  );
  const newButton =
    ready.length === 0 ? (
      button
    ) : (
      <DropdownMenu>
        <DropdownMenuTrigger asChild>{button}</DropdownMenuTrigger>
        <DropdownMenuContent align="end">
          <DropdownMenuItem onSelect={() => void make()}>{t('splashes.new.empty', 'Empty')}</DropdownMenuItem>
          <DropdownMenuSeparator />
          <DropdownMenuLabel>{t('splashes.new.ready', 'Start from a ready-made one')}</DropdownMenuLabel>
          {ready.map((one) => (
            <DropdownMenuItem key={one.id} onSelect={() => void make(one.id)}>
              <span className="grid">
                <bdi>{arabic ? one.heading.ar : one.heading.en}</bdi>
                <span className="text-xs text-muted-foreground">
                  <bdi>{one.plugin}</bdi>
                </span>
              </span>
            </DropdownMenuItem>
          ))}
        </DropdownMenuContent>
      </DropdownMenu>
    );
  const list = data?.list ?? [];

  return (
    <div className="space-y-6 pb-16">
      <AdminHeader
        title={t('splashes.title', 'Splash screens')}
        description={
          operator
            ? t('splashes.descriptionOperator', 'A card the staff of every workspace see once after signing in, for news or something they need to know.')
            : t('splashes.description', 'A card your staff see once after signing in, for news or something they need to know.')
        }
        action={list.length > 0 ? newButton : undefined}
      />

      {error ? (
        <AreaError
          message={t('splashes.loadFailed', 'The splash screens could not be loaded')}
          retryLabel={t('splashes.retry', 'Try again')}
          onRetry={() => void refetch()}
        />
      ) : loading || !data ? (
        <LoadingRows headers={columns} rows={3} label={t('splashes.loading', 'Loading the splash screens')} />
      ) : list.length === 0 ? (
        <EmptyState
          icon={<Icon name="image" size={24} />}
          title={t('splashes.empty.title', 'No splash screens yet')}
          description={t('splashes.empty.description', 'A picture, a few words and one button. People can dismiss it or see it later, and nobody sees it until you publish it.')}
          action={newButton}
        />
      ) : (
        <>
          <div className="hidden overflow-x-auto rounded-card border border-border bg-card sm:block">
            <table className="w-full text-sm">
              <thead className="bg-table-header text-xs text-muted-foreground">
                <tr>
                  {columns.map((column, i) => (
                    <th key={column} scope="col" className={`px-4 py-2.5 font-medium ${i > 2 ? 'text-end' : 'text-start'}`}>
                      {column}
                    </th>
                  ))}
                </tr>
              </thead>
              <tbody className="divide-y divide-divider">
                {list.map((splash) => (
                  <tr key={splash.id} className="h-(--row-h)">
                    <td className="px-4 py-2">
                      <span className="flex flex-wrap items-center gap-2">
                        <Link href={`${SPLASHES_HREF}/${splash.id}`} className="font-medium text-link hover:underline">
                          <bdi>{words.name(splash)}</bdi>
                        </Link>
                        <StateBadge state={splashState(splash, today)} startsOn={splash.starts_on} />
                        {splash.kind === 'service' && <Badge variant="outline">{t('splashes.kind.service', 'Need to know')}</Badge>}
                      </span>
                    </td>
                    <td className="px-4 py-2">{days(splash)}</td>
                    <td className="px-4 py-2">{words.who(splash, data.settings.roles)}</td>
                    <td className="px-4 py-2 text-end tabular-nums">{splash.numbers.shown}</td>
                    <td className="px-4 py-2 text-end tabular-nums">{splash.numbers.opened}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          <ul className="divide-y divide-divider rounded-card border border-border bg-card sm:hidden">
            {list.map((splash) => (
              <li key={splash.id}>
                <Link href={`${SPLASHES_HREF}/${splash.id}`} className="flex min-h-14 items-center gap-3 px-4 py-3">
                  <span className="grid min-w-0 flex-1 gap-1">
                    <bdi className="truncate font-medium">{words.name(splash)}</bdi>
                    <span className="flex flex-wrap items-center gap-2 text-sm text-muted-foreground">
                      <StateBadge state={splashState(splash, today)} startsOn={splash.starts_on} />
                      {t('splashes.shownTo', 'Shown to {count}', { count: String(splash.numbers.shown) })}
                    </span>
                  </span>
                  <Icon name="chevron-right" size={18} className="text-muted-foreground" />
                </Link>
              </li>
            ))}
          </ul>
        </>
      )}

      {data && !operator && (
        <Card>
          <CardContent>
            <label className="flex items-center justify-between gap-4">
              <span className="grid gap-0.5">
                <span className="text-sm font-medium">{t('splashes.news.title', 'News from {product}')}</span>
                <span className="text-xs text-muted-foreground">
                  {data.settings.may_hide_news
                    ? t('splashes.news.hint', 'Splash screens the operator makes for every workspace. What people need to know is always shown.')
                    : t('splashes.news.noPlan', 'Splash screens the operator makes for every workspace. Turning them off comes with a paid plan.')}
                </span>
              </span>
              <Switch checked={!data.settings.news_hidden} disabled={!data.settings.may_hide_news} onCheckedChange={showNews} data-testid="splash-news" />
            </label>
          </CardContent>
        </Card>
      )}
    </div>
  );
}
