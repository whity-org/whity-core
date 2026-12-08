'use client';

/**
 * /sales/loyalty/programs/new (WHIT-1522): stamps or points, then the name and
 * the rules. It is saved as a draft, which customers don't see; its rewards are
 * added on its own page.
 */

import Link from 'next/link';
import { useState } from 'react';
import { useRouter } from 'next/navigation';
import { AdminHeader } from '@/components/admin/admin-header';
import { ProgramForm, emptyDraft, useProgramRequest } from '@/components/loyalty/program-form';
import { useLoyaltyError } from '@/components/loyalty/staff-bits';
import { NoAccess } from '@/components/no-access';
import { Breadcrumb } from '@/components/ui/breadcrumb';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useWorkspaceCurrency } from '@/lib/branding-context';
import { LOYALTY_MANAGE, loyaltyApi, type LoyaltyKind } from '@/lib/loyalty/api';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { RadioGroup, RadioGroupItem } from '@whity/ui/radio-group';
import { useTranslation } from '@whity/features/i18n';

export default function NewLoyaltyProgramPage() {
  const t = useTranslation('admin');
  const router = useRouter();
  const currency = useWorkspaceCurrency();
  const request = useProgramRequest();
  const errorText = useLoyaltyError();
  const { has, loading } = useCapabilities();
  const [draft, setDraft] = useState(() => emptyDraft('stamps'));
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  if (!loading && !has(LOYALTY_MANAGE)) {
    return <NoAccess area={t('loyalty.area', 'loyalty')} permission={LOYALTY_MANAGE} />;
  }

  const save = async () => {
    const wanted = request(draft);
    if ('problem' in wanted) {
      setProblem(wanted.problem);
      return;
    }
    setBusy(true);
    setProblem(null);
    try {
      const program = await loyaltyApi.createProgram(wanted.body);
      router.replace(`/sales/loyalty/programs/${program.id}`);
    } catch (e) {
      setProblem(errorText(e));
      setBusy(false);
    }
  };

  const kinds: { id: LoyaltyKind; title: string; hint: string }[] = [
    { id: 'stamps', title: t('loyalty.add.stamps', 'Stamps'), hint: t('loyalty.kind.stampsHint', 'One for each visit or item, such as the tenth coffee free.') },
    { id: 'points', title: t('loyalty.add.points', 'Points'), hint: t('loyalty.kind.pointsHint', 'For what they spend, with rewards of different sizes.') },
  ];

  return (
    <div className="space-y-6">
      <AdminHeader
        breadcrumb={
          <Breadcrumb
            linkComponent={Link}
            items={[
              { label: t('sales.title', 'Sales'), href: '/sales' },
              { label: t('loyalty.part.programs', 'Programmes'), href: '/sales/loyalty/programs' },
              { label: t('loyalty.program.new', 'New programme') },
            ]}
          />
        }
        title={t('loyalty.program.new', 'New programme')}
        description={t('loyalty.program.newHint', 'Customers don’t see it until you make it live.')}
      />
      <form
        className="space-y-6 rounded-lg border border-border bg-card p-5"
        onSubmit={(e) => {
          e.preventDefault();
          void save();
        }}
      >
        <div className="space-y-3">
          <h2 id="loyalty-kind" className="font-semibold">
            {t('loyalty.kind.title', 'What do customers collect?')}
          </h2>
          <RadioGroup aria-labelledby="loyalty-kind" value={draft.kind} onValueChange={(kind) => setDraft({ ...emptyDraft(kind as LoyaltyKind), name: draft.name, description: draft.description })} className="grid gap-3 sm:grid-cols-2">
            {kinds.map((kind) => (
              <label key={kind.id} className={`flex min-h-12 cursor-pointer items-start gap-3 rounded-lg border p-4 ${draft.kind === kind.id ? 'border-primary' : 'border-border'}`}>
                <RadioGroupItem value={kind.id} className="mt-1" />
                <span>
                  <span className="block font-medium">{kind.title}</span>
                  <span className="block text-sm text-muted-foreground">{kind.hint}</span>
                </span>
              </label>
            ))}
          </RadioGroup>
          <p className="text-sm text-muted-foreground">{t('loyalty.kind.fixed', 'This can’t change later.')}</p>
        </div>
        <ProgramForm draft={draft} currency={currency} onChange={setDraft} />
        {problem && (
          <Alert variant="destructive" role="alert">
            <AlertDescription>{problem}</AlertDescription>
          </Alert>
        )}
        <div className="flex flex-wrap justify-end gap-2">
          <Button asChild variant="outline">
            <Link href="/sales/loyalty/programs">{t('action.cancel', 'Cancel')}</Link>
          </Button>
          <Button type="submit" loading={busy} data-testid="loyalty-program-create">
            {t('loyalty.program.create', 'Save the draft')}
          </Button>
        </div>
      </form>
    </div>
  );
}
