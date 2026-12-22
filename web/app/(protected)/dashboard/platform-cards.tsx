'use client';

/**
 * Platform cards for operators: the headline numbers from `/api/admin/stats`.
 * The page shows them only to operators (the system tenant) who hold
 * `stats:read`; the full statistics stay on System (H.3).
 */

import Link from 'next/link';
import { Card } from '@whity/ui/card';
import { AreaError } from '@whity/ui/page-states';
import { useTranslation } from '@whity/features/i18n';
import { api } from '@/lib/api/client';
import { useFetch } from '@/hooks/useFetch';
import { SetupChecks } from '@/components/admin/setup-checks';

interface Totals {
  users: number;
  tenants: number;
  roles: number;
}

export function PlatformCards() {
  const t = useTranslation('common');

  const stats = useFetch<Totals>(async () => {
    const { data: statsBody, response } = await api.GET('/api/v1/admin/stats');
    if (!response.ok) throw new Error(t('dashboard.platform.error', 'The platform numbers could not be loaded.'));
    // The endpoint answers `{ status, timestamp, stats: { totals, ... } }`.
    const body = statsBody as { stats?: { totals?: Totals } } | undefined;
    const totals = body?.stats?.totals;
    if (totals === undefined) throw new Error(t('dashboard.platform.error', 'The platform numbers could not be loaded.'));
    return totals;
  }, []);

  const cards: Array<{ key: string; label: string; value: number | undefined }> = [
    { key: 'tenants', label: t('dashboard.platform.tenants', 'Workspaces'), value: stats.data?.tenants },
    { key: 'users', label: t('dashboard.platform.users', 'People'), value: stats.data?.users },
    { key: 'roles', label: t('dashboard.platform.roles', 'Roles'), value: stats.data?.roles },
  ];

  return (
    <section aria-labelledby="dashboard-platform" className="grid gap-3">
      <div className="flex items-baseline justify-between gap-3">
        <h2 id="dashboard-platform" className="text-lg font-semibold">
          {t('dashboard.platform.title', 'Platform')}
        </h2>
        <Link href="/admin/stats" className="text-sm font-medium text-link underline-offset-2 hover:underline">
          {t('dashboard.platform.open', 'Open System')}
        </Link>
      </div>
      <SetupChecks />
      {stats.error !== null ? (
        <AreaError
          message={stats.error}
          retryLabel={t('dashboard.tryAgain', 'Try again')}
          onRetry={() => stats.refetch()}
        />
      ) : (
        <div className="grid gap-4 sm:grid-cols-3">
          {cards.map((card) => (
            <Card key={card.key} className="gap-1 p-4">
              <p className="text-sm text-muted-foreground">{card.label}</p>
              <p className="text-2xl font-semibold tabular-nums">{card.value ?? '—'}</p>
            </Card>
          ))}
        </div>
      )}
    </section>
  );
}
