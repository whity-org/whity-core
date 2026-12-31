'use client';

/**
 * /sales/proposals/new (WHIT-1481, design section 44 §5.2): who it is for,
 * what it is for, and where it starts: a template, an earlier proposal, or
 * blank with a catalog. It is saved as a draft and opens in the builder.
 *
 * A template with questions (WHIT-1488) asks how they are answered: here, one
 * at a time; by the customer, from a link; or not at all.
 *
 * `?deal=42&customer=41` start it on a deal and its customer (from the deal's
 * page); `?from=7` starts it from an earlier proposal.
 */

import { useState } from 'react';
import Link from 'next/link';
import { useRouter, useSearchParams } from 'next/navigation';
import { AdminHeader } from '@/components/admin/admin-header';
import { AddFirstContact } from '@/components/contacts/add-first-contact';
import { useLocalName } from '@/components/crm/deal-bits';
import { LoadProblem } from '@/components/load-problem';
import { NoAccess } from '@/components/no-access';
import { GuidedQuestions, type GuidedAnswers } from '@/components/proposals/guided-questions';
import { QuoteLinkDialog } from '@/components/sales/quote-dialogs';
import { Breadcrumb } from '@/components/ui/breadcrumb';
import { Input } from '@/components/ui/input';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { contactsApi } from '@/lib/contacts/api';
import { PROPOSALS_CATALOG, proposalsApi } from '@/lib/proposals/api';
import { PROPOSALS_WRITE, proposalDocumentsApi, type ProposalLanguage } from '@/lib/proposals/documents';
import { useToast } from '@/lib/toast-context';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { RadioGroup, RadioGroupItem } from '@whity/ui/radio-group';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@whity/ui/select';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { useProposalsErrorText } from '@/components/proposals/use-proposals-refusal';

type Start = 'template' | 'earlier' | 'blank';
/** Who answers a template's questions. */
type Asking = 'here' | 'customer' | 'skip';

export default function NewProposalPage() {
  const t = useTranslation('admin');
  const params = useSearchParams();
  const { has, loading: accessLoading } = useCapabilities();
  const loaded = useFetch(async () => {
    const [summaries, customers, earlier] = await Promise.all([proposalsApi.catalogs(), contactsApi.list({ kind: 'customer', perPage: 200 }), proposalDocumentsApi.list({ limit: 100 })]);
    const catalogs = await Promise.all(summaries.map((c) => proposalsApi.catalog(c.id)));
    return { catalogs, customers: customers.data, earlier: earlier.data };
  }, []);

  if (!accessLoading && !has(PROPOSALS_WRITE)) {
    return <NoAccess area={t('proposals.newArea', 'writing proposals')} permission={PROPOSALS_WRITE} />;
  }

  return (
    <div className="space-y-6">
      <AdminHeader
        breadcrumb={<Breadcrumb linkComponent={Link} items={[{ label: t('sales.tab.proposals', 'Proposals'), href: '/sales/proposals' }, { label: t('proposals.new', 'New proposal') }]} />}
        title={t('proposals.new', 'New proposal')}
        description={t('proposals.newHint', 'It is saved as a draft. Nothing goes to the customer until you send it.')}
      />
      {loaded.error ? (
        <LoadProblem forbidden={loaded.forbidden} message={t('proposals.error.new', 'What a proposal starts from could not be loaded.')} onRetry={loaded.refetch} area={t('proposals.pageArea', 'proposals')} />
      ) : loaded.data === null ? (
        <div className="h-48 animate-pulse rounded-lg bg-muted" aria-busy="true" />
      ) : loaded.data.catalogs.length === 0 ? (
        <div className="max-w-2xl rounded-lg border border-border p-8 text-center" data-testid="proposal-no-catalog">
          <p className="font-medium">{t('proposals.noCatalog', 'Proposals are built from a catalog of what you sell')}</p>
          <p className="mt-1 text-sm text-muted-foreground">
            {has(PROPOSALS_CATALOG)
              ? t('proposals.noCatalogHint', 'Add your options once, each with its scope and its hours. Then every proposal picks from them.')
              : t('proposals.noCatalogAsk', 'Ask someone who looks after the proposal catalog to add one.')}
          </p>
          {has(PROPOSALS_CATALOG) && (
            <Button asChild className="mt-4">
              <Link href="/sales/settings/catalog">{t('proposals.noCatalogOpen', 'Open the proposal catalog')}</Link>
            </Button>
          )}
        </div>
      ) : (
        <StartForm
          {...loaded.data}
          dealId={Number(params.get('deal') ?? '') || undefined}
          customerId={Number(params.get('customer') ?? '') || undefined}
          fromId={Number(params.get('from') ?? '') || undefined}
        />
      )}
    </div>
  );
}

function StartForm({
  catalogs,
  customers: known,
  earlier,
  dealId,
  customerId,
  fromId,
}: {
  catalogs: Awaited<ReturnType<typeof proposalsApi.catalog>>[];
  customers: Awaited<ReturnType<typeof contactsApi.list>>['data'];
  earlier: Awaited<ReturnType<typeof proposalDocumentsApi.list>>['data'];
  dealId?: number;
  customerId?: number;
  fromId?: number;
}) {
  const t = useTranslation('admin');
  const proposalsErrorText = useProposalsErrorText();
  const name = useLocalName();
  const router = useRouter();
  const toast = useToast();
  const screenLanguage = useLanguageCode();
  const templates = catalogs.flatMap((c) => (c.templates ?? []).filter((x) => x.archived_at === null).map((x) => ({ ...x, catalog: c })));
  const [added, setAdded] = useState<typeof known>([]);
  const customers = [...known, ...added];
  const from = earlier.find((p) => p.id === fromId);
  const [start, setStart] = useState<Start>(from ? 'earlier' : templates.length > 0 ? 'template' : 'blank');
  const [customer, setCustomer] = useState(customerId !== undefined && customers.some((c) => c.id === customerId) ? String(customerId) : from ? String(from.contact_id) : '');
  const [title, setTitle] = useState(from?.title ?? '');
  const [template, setTemplate] = useState(templates.length === 1 ? String(templates[0].id) : '');
  const [past, setPast] = useState(from ? String(from.id) : '');
  const [catalog, setCatalog] = useState(catalogs.length === 1 ? String(catalogs[0].id) : '');
  const [language, setLanguage] = useState<ProposalLanguage>(from?.language ?? (screenLanguage === 'ar' ? 'ar' : 'en'));
  const [asking, setAsking] = useState<Asking>('here');
  /** The questions are open, with the form's answers kept behind them. */
  const [answering, setAnswering] = useState(false);
  const [sent, setSent] = useState<{ link: string; emailed: boolean } | null>(null);
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  const [key] = useState(() => `web-${crypto.randomUUID()}`);

  const starts: { id: Start; label: string; hint: string; possible: boolean }[] = [
    { id: 'template', label: t('proposals.start.template', 'A template'), hint: t('proposals.start.templateHint', 'The options a job like this usually has.'), possible: templates.length > 0 },
    { id: 'earlier', label: t('proposals.start.earlier', 'An earlier proposal'), hint: t('proposals.start.earlierHint', 'Its options and hours, at today’s rate.'), possible: earlier.length > 0 },
    { id: 'blank', label: t('proposals.start.blank', 'Blank'), hint: t('proposals.start.blankHint', 'Only what every proposal has.'), possible: true },
  ];

  const questions = (start === 'template' && templates.find((x) => String(x.id) === template)?.questions) || [];
  const hasQuestions = questions.length > 0;

  const save = async (answers?: GuidedAnswers) => {
    const chosen = { template, earlier: past, blank: catalog }[start];
    const missing =
      customer === '' && dealId === undefined
        ? t('proposals.start.needCustomer', 'Choose the customer.')
        : title.trim() === ''
          ? t('proposals.start.needTitle', 'Write what it is for, such as “Ordering app”.')
          : chosen === ''
            ? t('proposals.start.needStart', 'Choose what it starts from.')
            : null;
    if (missing !== null) {
      setProblem(missing);
      return;
    }
    if (hasQuestions && asking === 'here' && answers === undefined) {
      setProblem(null);
      setAnswering(true);
      return;
    }
    setBusy(true);
    setProblem(null);
    const who = { ...(customer !== '' ? { contact_id: Number(customer) } : {}), ...(dealId !== undefined ? { deal_id: dealId } : {}) };
    try {
      if (hasQuestions && asking === 'customer') {
        setSent(await proposalDocumentsApi.sendSetup({ template_id: Number(chosen), title: title.trim(), language, ...who }));
        setBusy(false);
        return;
      }
      const made = await proposalDocumentsApi.create({
        title: title.trim(),
        language,
        idempotency_key: key,
        ...who,
        ...(answers !== undefined ? { answers } : {}),
        ...(start === 'template' ? { template_id: Number(chosen) } : start === 'earlier' ? { from_proposal_id: Number(chosen) } : { catalog_id: Number(chosen) }),
      });
      if (made.skipped.length > 0) {
        toast.addToast(t('proposals.start.skipped', 'No longer in the catalog, so left out: {options}', { options: made.skipped.join(', ') }), 'warning');
      }
      router.push(`/sales/proposals/${made.proposal.id}`);
    } catch (e) {
      setProblem(proposalsErrorText(e));
      setBusy(false);
    }
  };

  if (answering) {
    return (
      <div className="max-w-2xl rounded-lg border border-border p-5">
        <GuidedQuestions
          questions={questions as React.ComponentProps<typeof GuidedQuestions>['questions']}
          doneLabel={t('proposals.start.save', 'Start the proposal')}
          busy={busy}
          problem={problem}
          onBack={() => {
            setProblem(null);
            setAnswering(false);
          }}
          onDone={(answers) => void save(answers)}
        />
      </div>
    );
  }

  return (
    <form
      className="max-w-2xl space-y-6 rounded-lg border border-border p-5"
      data-testid="proposal-start"
      onSubmit={(e) => {
        e.preventDefault();
        void save();
      }}
    >
      <Field id="proposal-customer" label={t('sales.form.customer', 'Customer')}>
        <Select value={customer} onValueChange={setCustomer}>
          <SelectTrigger id="proposal-customer" className="w-full">
            <SelectValue placeholder={t('sales.form.chooseCustomer', 'Choose a customer')} />
          </SelectTrigger>
          <SelectContent>
            {customers.map((c) => (
              <SelectItem key={c.id} value={String(c.id)}>
                {c.name}
              </SelectItem>
            ))}
          </SelectContent>
        </Select>
        {customers.length === 0 && (
          <AddFirstContact
            as="customer"
            onAdded={(contact) => {
              setAdded([contact]);
              setCustomer(String(contact.id));
            }}
          />
        )}
      </Field>

      <Input id="proposal-title" dir="auto" maxLength={200} label={t('proposals.title', 'What it is for')} placeholder={t('proposals.titleExample', 'Ordering app')} value={title} onChange={(e) => setTitle(e.target.value)} />

      <div className="space-y-3">
        <div role="radiogroup" aria-label={t('proposals.start.label', 'Start from')} className="space-y-1.5">
          <p className="text-sm font-medium">{t('proposals.start.label', 'Start from')}</p>
          <div className="grid gap-2 sm:grid-cols-3">
            {starts.map((s) => (
              <button
                key={s.id}
                type="button"
                role="radio"
                aria-checked={start === s.id}
                disabled={!s.possible}
                data-testid={`start-${s.id}`}
                onClick={() => setStart(s.id)}
                className={`min-h-12 rounded-md border px-4 py-3 text-start focus-visible:outline-2 focus-visible:outline-ring disabled:opacity-50 ${
                  start === s.id ? 'border-primary bg-primary/5' : 'border-border hover:bg-muted'
                }`}
              >
                <span className="block font-medium">{s.label}</span>
                <span className="block text-sm text-muted-foreground">{s.hint}</span>
              </button>
            ))}
          </div>
        </div>
        {start === 'template' && (
          <Field id="proposal-template" label={t('proposals.start.whichTemplate', 'Which template')}>
            <Select value={template} onValueChange={setTemplate}>
              <SelectTrigger id="proposal-template" className="w-full">
                <SelectValue placeholder={t('proposals.start.chooseTemplate', 'Choose a template')} />
              </SelectTrigger>
              <SelectContent>
                {templates.map((x) => (
                  <SelectItem key={x.id} value={String(x.id)}>
                    {name(x.names as Record<string, string>, x.name)}
                    {catalogs.length > 1 ? ` · ${name(x.catalog.names as Record<string, string>, x.catalog.name)}` : ''}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          </Field>
        )}
        {hasQuestions && (
          <div className="space-y-1.5">
            <p id="proposal-asking" className="text-sm font-medium">
              {t('proposals.ask.label', 'Its questions: {count}. Who answers them?', { count: questions.length })}
            </p>
            <RadioGroup aria-labelledby="proposal-asking" value={asking} onValueChange={(v) => setAsking(v as Asking)} className="gap-0">
              {(
                [
                  ['here', t('proposals.ask.here', 'I answer them now')],
                  ['customer', t('proposals.ask.customer', 'The customer, from a link. Their answers make a draft for you to check.')],
                  ['skip', t('proposals.ask.skip', 'Nobody. Start from the template’s usual options.')],
                ] as const
              ).map(([value, label]) => (
                <label key={value} className="flex min-h-10 cursor-pointer items-center gap-3 text-sm">
                  <RadioGroupItem value={value} data-testid={`ask-${value}`} />
                  {label}
                </label>
              ))}
            </RadioGroup>
          </div>
        )}
        {start === 'earlier' && (
          <Field id="proposal-earlier" label={t('proposals.start.whichEarlier', 'Which proposal')}>
            <Select value={past} onValueChange={setPast}>
              <SelectTrigger id="proposal-earlier" className="w-full">
                <SelectValue placeholder={t('proposals.start.chooseEarlier', 'Choose a proposal')} />
              </SelectTrigger>
              <SelectContent>
                {earlier.map((p) => (
                  <SelectItem key={p.id} value={String(p.id)}>
                    {[p.number, p.title, p.company_name ?? p.contact_name].filter(Boolean).join(' · ')}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          </Field>
        )}
        {start === 'blank' && catalogs.length > 1 && (
          <Field id="proposal-catalog" label={t('proposals.start.whichCatalog', 'Which catalog')}>
            <Select value={catalog} onValueChange={setCatalog}>
              <SelectTrigger id="proposal-catalog" className="w-full">
                <SelectValue placeholder={t('proposals.start.chooseCatalog', 'Choose a catalog')} />
              </SelectTrigger>
              <SelectContent>
                {catalogs.map((c) => (
                  <SelectItem key={c.id} value={String(c.id)}>
                    {name(c.names as Record<string, string>, c.name)}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          </Field>
        )}
      </div>

      <LanguageField value={language} onChange={setLanguage} />

      {problem && (
        <Alert variant="destructive">
          <AlertDescription>{problem}</AlertDescription>
        </Alert>
      )}
      <div className="flex flex-wrap justify-end gap-2">
        <Button type="button" variant="outline" disabled={busy} onClick={() => router.push(dealId !== undefined ? `/sales/deals/${dealId}` : '/sales/proposals')}>
          {t('action.cancel', 'Cancel')}
        </Button>
        <Button type="submit" loading={busy} data-testid="proposal-start-save">
          {hasQuestions && asking === 'here'
            ? t('proposals.ask.next', 'Go to the questions')
            : hasQuestions && asking === 'customer'
              ? t('proposals.ask.send', 'Send the questions')
              : t('proposals.start.save', 'Start the proposal')}
        </Button>
      </div>
      {sent && <QuoteLinkDialog link={sent.link} emailed={sent.emailed} onOpenChange={(isOpen) => !isOpen && router.push('/sales/proposals')} />}
    </form>
  );
}

function Field({ id, label, children }: { id: string; label: string; children: React.ReactNode }) {
  return (
    <div className="flex flex-col gap-1">
      <label htmlFor={id} className="text-xs font-semibold text-foreground">
        {label}
      </label>
      {children}
    </div>
  );
}

function LanguageField({ value, onChange }: { value: ProposalLanguage; onChange: (value: ProposalLanguage) => void }) {
  const t = useTranslation('admin');
  return (
    <Field id="proposal-language" label={t('proposals.language', 'The customer’s language')}>
      <Select value={value} onValueChange={(v) => onChange(v as ProposalLanguage)}>
        <SelectTrigger id="proposal-language" className="w-full">
          <SelectValue />
        </SelectTrigger>
        <SelectContent>
          <SelectItem value="en">{t('proposals.field.english', 'English')}</SelectItem>
          <SelectItem value="ar">{t('proposals.field.arabic', 'Arabic')}</SelectItem>
          <SelectItem value="both">{t('proposals.language.both', 'Both, side by side')}</SelectItem>
        </SelectContent>
      </Select>
    </Field>
  );
}
