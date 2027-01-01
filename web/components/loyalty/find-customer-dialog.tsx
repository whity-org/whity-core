'use client';

/**
 * Finding the customer at the counter (WHIT-1522): by the code they say or
 * show, their name or their mobile. Someone new needs only a name and a mobile.
 */

import { useEffect, useState } from 'react';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { UserText } from '@/components/ui/user-text';
import { useCapabilities } from '@/hooks/useCapabilities';
import { CONTACTS_READ, CONTACTS_WRITE, contactsApi } from '@/lib/contacts/api';
import { loyaltyApi } from '@/lib/loyalty/api';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { useTranslation } from '@whity/features/i18n';
import { useContactRefusal } from '@/components/contacts/use-contact-refusal';

interface Found {
  id: number;
  name: string;
  mobile: string;
}

const MOST = 8;

/** People who collect first, since a code finds only them, then other contacts. */
async function find(q: string, contacts: boolean): Promise<Found[]> {
  const [members, others] = await Promise.all([
    loyaltyApi.members({ q, limit: MOST }),
    contacts ? contactsApi.list({ q, perPage: MOST }) : Promise.resolve(null),
  ]);
  const found = new Map<number, Found>();
  for (const { contact } of members.data) if (!contact.archived) found.set(contact.id, contact);
  for (const contact of others?.data ?? []) {
    if (!contact.archived && !found.has(contact.id)) found.set(contact.id, { id: contact.id, name: contact.name, mobile: contact.mobile ?? '' });
  }
  return [...found.values()].slice(0, MOST);
}

export function FindCustomerDialog({ onOpenChange, onFound }: { onOpenChange: (open: boolean) => void; onFound: (contactId: number) => void }) {
  const t = useTranslation('admin');
  const refused = useContactRefusal();
  const { has } = useCapabilities();
  const canList = has(CONTACTS_READ);
  const [q, setQ] = useState('');
  const [result, setResult] = useState<{ q: string; found: Found[] | null } | null>(null);
  const [adding, setAdding] = useState(false);
  const [name, setName] = useState('');
  const [mobile, setMobile] = useState('');
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  const wanted = q.trim();

  useEffect(() => {
    if (wanted.length < 2) return;
    let live = true;
    const timer = setTimeout(() => {
      find(wanted, canList)
        .then((found) => live && setResult({ q: wanted, found }))
        .catch(() => live && setResult({ q: wanted, found: null }));
    }, 250);
    return () => {
      live = false;
      clearTimeout(timer);
    };
  }, [wanted, canList]);

  const add = async () => {
    if (name.trim() === '') {
      setProblem(t('loyalty.find.needName', 'Type their name.'));
      return;
    }
    setBusy(true);
    setProblem(null);
    try {
      const contact = await contactsApi.create({ kind: 'person', name: name.trim(), mobile: mobile.trim(), is_customer: true, is_supplier: false });
      onFound(contact.id);
    } catch (e) {
      setProblem(refused(e));
      setBusy(false);
    }
  };

  const startAdding = () => {
    // What they typed is a mobile when it has no letters, else a name.
    if (/^[+\d\s()-]+$/.test(wanted)) setMobile(wanted);
    else setName(wanted);
    setAdding(true);
  };
  const shown = wanted.length >= 2 && result?.q === wanted ? result : null;

  return (
    <Dialog open onOpenChange={onOpenChange}>
      <DialogContent data-testid="loyalty-find" className="max-h-[90vh] overflow-y-auto">
        <DialogHeader>
          <DialogTitle>{adding ? t('loyalty.find.newTitle', 'New customer') : t('loyalty.find.title', 'Who is it?')}</DialogTitle>
          <DialogDescription>
            {adding
              ? t('loyalty.find.newHint', 'They are added to Contacts. Their first stamp or point joins them.')
              : t('loyalty.find.hint', 'Type the code on their phone, their name or their mobile.')}
          </DialogDescription>
        </DialogHeader>

        {adding ? (
          <form
            className="grid gap-4"
            onSubmit={(e) => {
              e.preventDefault();
              void add();
            }}
          >
            <Input id="loyalty-new-name" label={t('loyalty.find.name', 'Name')} value={name} onChange={(e) => setName(e.target.value)} maxLength={200} required autoFocus />
            <Input id="loyalty-new-mobile" type="tel" dir="ltr" label={t('loyalty.find.mobile', 'Mobile')} value={mobile} onChange={(e) => setMobile(e.target.value)} maxLength={40} />
            {problem && (
              <Alert variant="destructive">
                <AlertDescription>{problem}</AlertDescription>
              </Alert>
            )}
            <DialogFooter>
              <Button type="button" variant="outline" onClick={() => setAdding(false)} disabled={busy}>
                {t('loyalty.find.back', 'Back to search')}
              </Button>
              <Button type="submit" loading={busy} data-testid="loyalty-add-customer">
                {t('loyalty.find.add', 'Add the customer')}
              </Button>
            </DialogFooter>
          </form>
        ) : (
          <div className="grid gap-4">
            <Input id="loyalty-find-q" type="search" label={t('loyalty.find.label', 'Code, name or mobile')} value={q} onChange={(e) => setQ(e.target.value)} autoComplete="off" autoFocus />
            {shown?.found === null && (
              <Alert variant="destructive">
                <AlertDescription>{t('loyalty.find.failed', 'The search didn’t work. Check your connection and try again.')}</AlertDescription>
              </Alert>
            )}
            {shown?.found && shown.found.length > 0 && (
              <ul className="divide-y divide-border rounded-lg border border-border">
                {shown.found.map((person) => (
                  <li key={person.id}>
                    <button
                      type="button"
                      onClick={() => onFound(person.id)}
                      className="flex min-h-12 w-full items-center gap-3 px-4 py-2 text-start outline-none hover:bg-muted focus-visible:ring-2 focus-visible:ring-ring"
                    >
                      <span className="min-w-0 flex-1">
                        <UserText className="block font-medium">{person.name}</UserText>
                        {person.mobile !== '' && (
                          <bdi dir="ltr" className="text-sm text-muted-foreground">
                            {person.mobile}
                          </bdi>
                        )}
                      </span>
                      <Icon name="chevron-right" size={18} className="shrink-0 text-muted-foreground" />
                    </button>
                  </li>
                ))}
              </ul>
            )}
            {shown?.found?.length === 0 && <p className="text-sm text-muted-foreground">{t('loyalty.find.none', 'Nobody like that yet.')}</p>}
            <p aria-live="polite" className="sr-only">
              {shown?.found ? t('loyalty.find.count', 'Found: {count}', { count: shown.found.length }) : ''}
            </p>
            {has(CONTACTS_WRITE) && (
              <Button variant="outline" onClick={startAdding} className="justify-self-start" data-testid="loyalty-new-customer">
                <Icon name="plus" />
                {t('loyalty.find.new', 'New customer')}
              </Button>
            )}
          </div>
        )}
      </DialogContent>
    </Dialog>
  );
}
