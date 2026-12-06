'use client';

import { LoadProblem } from '@/components/load-problem';
import { useFetch } from '@/hooks/useFetch';
import { catalogueApi } from '@/lib/catalogue/api';
import { Card, CardContent } from '@whity/ui/card';
import { Skeleton } from '@whity/ui/skeleton';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import { useText } from './bits';

/** Every time an item was put on sale, sold out or hidden, newest first, and by whom. */
export function ListingHistory({ id, label }: { id: number; label: (state: string) => string }) {
  const t = useTranslation('admin');
  const text = useText();
  const dates = useDateDisplay();
  const history = useFetch(() => catalogueApi.history(id), [id]);
  if (history.error) {
    return <LoadProblem forbidden={history.forbidden} message={t('catalogue.history.loadError', 'The history could not be loaded.')} onRetry={history.refetch} area={t('catalogue.area', 'the menu')} />;
  }
  if (history.data === null) return <Skeleton className="h-40 w-full" />;
  return (
    <Card data-testid="listing-history">
      <CardContent>
        {history.data.length === 0 ? (
          <p className="m-0 text-sm text-muted-foreground">{t('catalogue.history.none', 'It is still a draft: nothing happened yet.')}</p>
        ) : (
          <ul className="divide-y divide-divider text-sm">
            {[...history.data]
              .sort((a, b) => b.id - a.id)
              .map((change) => (
                <li key={change.id} className="flex min-h-12 flex-wrap items-center justify-between gap-x-4 gap-y-1 py-2">
                  <span>
                    <span className="font-medium text-foreground">{text(change.to_label, label(change.to))}</span>
                    {change.reason !== '' && <span className="text-muted-foreground"> · {change.reason}</span>}
                  </span>
                  <span className="text-muted-foreground">
                    {change.by === 'system' ? t('catalogue.history.byItself', 'By itself') : (change.person ?? t('catalogue.history.someone', 'Someone who left'))}
                    {!dates.hidden && <> · {dates.dateTime(change.at)}</>}
                  </span>
                </li>
              ))}
          </ul>
        )}
      </CardContent>
    </Card>
  );
}
