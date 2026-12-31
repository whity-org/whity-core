'use client';

/**
 * The home's Sales pipeline card (WHIT-1460, design section 42 §9): open
 * value and weighted value per currency, won this month against last month,
 * and how many deals are going quiet or have no next step. Your own figures
 * when the workspace shows people only their own deals. Links to the board
 * and to Sales › Reports. Shown to people with `deals:read`.
 */

import Link from 'next/link';
import { Button } from '@whity/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@whity/ui/card';
import { useTranslation } from '@whity/features/i18n';
import { useFetch } from '@/hooks/useFetch';
import { reportsApi } from '@/lib/crm/reports';
import { MoneyLines } from './report-bits';

export function SalesPipelineCard() {
  const t = useTranslation('admin');
  const { data } = useFetch(() => reportsApi.card(), []);
  if (!data) return null;
  const wonCount = data.won.reduce((n, l) => n + l.count, 0);
  const wonBefore = data.won_previous.reduce((n, l) => n + l.count, 0);

  return (
    <Card data-testid="home-sales">
      <CardHeader>
        <CardTitle>{t('reports.card.title', 'Sales pipeline')}</CardTitle>
        <CardDescription>
          {data.own ? t('reports.card.descriptionOwn', 'Your open deals and this month’s wins') : t('reports.card.description', 'Open deals and this month’s wins')}
        </CardDescription>
      </CardHeader>
      <CardContent className="space-y-4 text-sm">
        <dl className="grid grid-cols-2 gap-3">
          <div>
            <dt className="text-muted-foreground">{t('reports.card.open', 'Open')}</dt>
            <dd className="text-xl font-semibold">
              <MoneyLines lines={data.open} />
            </dd>
          </div>
          <div>
            <dt className="text-muted-foreground">{t('deals.weighted', 'Weighted value')}</dt>
            <dd className="text-xl font-semibold">
              <MoneyLines lines={data.open} field="weighted_minor" />
            </dd>
          </div>
          <div>
            <dt className="text-muted-foreground">{t('reports.card.wonThisMonth', 'Won this month')}</dt>
            <dd className="text-xl font-semibold">
              <MoneyLines lines={data.won} />
            </dd>
            <dd className="text-muted-foreground" data-testid="home-sales-won-trend">
              {t('reports.card.wonDeals', 'Deals won: {n} · last month: {before}', { n: wonCount, before: wonBefore })}
            </dd>
          </div>
          <div>
            <dt className="text-muted-foreground">{t('reports.goingQuiet', 'Deals going quiet')}</dt>
            <dd className="text-xl font-semibold tabular-nums">
              <bdi dir="ltr">{data.going_quiet}</bdi>
            </dd>
            <dd className="text-muted-foreground">{t('reports.card.noNext', '{n} with no next step', { n: data.no_next_step })}</dd>
          </div>
        </dl>
        <div className="flex flex-wrap gap-2">
          <Button asChild variant="outline" size="sm">
            <Link href="/sales/pipeline">{t('reports.card.board', 'Open the pipeline')}</Link>
          </Button>
          <Button asChild variant="outline" size="sm">
            <Link href="/sales/reports">{t('reports.card.reports', 'See the reports')}</Link>
          </Button>
        </div>
      </CardContent>
    </Card>
  );
}
