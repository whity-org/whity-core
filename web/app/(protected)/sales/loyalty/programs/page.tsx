'use client';

/** /sales/loyalty/programs (WHIT-1522): what customers collect, with who collects and which rewards each has. */

import Link from 'next/link';
import { useRouter } from 'next/navigation';
import { AdminHeader } from '@/components/admin/admin-header';
import { useLocalName } from '@/components/crm/deal-bits';
import { LoadProblem } from '@/components/load-problem';
import { NameCheckSetting } from '@/components/loyalty/name-check-setting';
import { LoyaltyNav, ProgramStatus } from '@/components/loyalty/staff-bits';
import { countText } from '@/components/loyalty/words';
import { NoAccess } from '@/components/no-access';
import { SalesTabs } from '@/components/sales/sales-tabs';
import { DataTable, type DataTableColumn } from '@/components/ui/data-table';
import { UserText } from '@/components/ui/user-text';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { LOYALTY_MANAGE, LOYALTY_READ, loyaltyApi, type LoyaltyProgram } from '@/lib/loyalty/api';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { useTranslation } from '@whity/features/i18n';

export default function LoyaltyProgramsPage() {
  const t = useTranslation('admin');
  const router = useRouter();
  const name = useLocalName();
  const { has, loading } = useCapabilities();
  const programs = useFetch(() => loyaltyApi.programs(), []);

  if (!loading && !has(LOYALTY_READ)) {
    return <NoAccess area={t('loyalty.area', 'loyalty')} permission={LOYALTY_READ} />;
  }

  const number = (n: number) => <bdi dir="ltr">{countText(n)}</bdi>;
  const columns: DataTableColumn<LoyaltyProgram>[] = [
    { id: 'name', header: t('loyalty.column.program', 'Programme'), cell: (row) => <UserText className="font-medium">{name(row.names, row.name)}</UserText> },
    { id: 'kind', phone: 'second', header: t('loyalty.column.kind', 'Collect'), cell: (row) => (row.kind === 'stamps' ? t('loyalty.add.stamps', 'Stamps') : t('loyalty.add.points', 'Points')) },
    { id: 'rewards', header: t('loyalty.rewards', 'Rewards'), cell: (row) => number(row.rewards.length) },
    { id: 'members', header: t('loyalty.part.customers', 'Customers'), cell: (row) => number(row.members) },
    { id: 'status', phone: 'top-end', header: t('loyalty.column.status', 'Status'), cell: (row) => <ProgramStatus status={row.status} /> },
  ];

  return (
    <div className="space-y-6">
      <AdminHeader
        title={t('sales.title', 'Sales')}
        description={t('loyalty.description', 'Stamps and points your customers collect, and the rewards you give them.')}
        action={
          has(LOYALTY_MANAGE) ? (
            <Button asChild data-testid="loyalty-program-new">
              <Link href="/sales/loyalty/programs/new">
                <Icon name="plus" />
                {t('loyalty.program.new', 'New programme')}
              </Link>
            </Button>
          ) : undefined
        }
      />
      <SalesTabs current="loyalty" />
      <LoyaltyNav current="programs" />

      {programs.error ? (
        <LoadProblem forbidden={programs.forbidden} message={t('loyalty.error.programs', 'The programmes could not be loaded.')} onRetry={programs.refetch} area={t('loyalty.area', 'loyalty')} />
      ) : (
        <DataTable
          columns={columns}
          data={programs.data ?? []}
          isLoading={programs.loading && programs.data === null}
          getRowId={(row) => String(row.id)}
          onRowClick={(row) => router.push(`/sales/loyalty/programs/${row.id}`)}
          emptyState={{
            title: t('loyalty.none', 'No loyalty programme yet'),
            description: t('loyalty.noneHint', 'A programme is what your customers collect, such as a stamp for each coffee, with the tenth one free.'),
          }}
        />
      )}

      <NameCheckSetting />
    </div>
  );
}
