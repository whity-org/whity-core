'use client';

/**
 * Is this them? (WHIT-2361): a customer who gave only a name, and someone in
 * Contacts has that name or phone. A person says which one they are, or that
 * they are someone new, before a second contact is made. Only the end of a
 * phone shows: who is at the desk may not read Contacts.
 */

import { Avatar } from '@whity/ui/avatar';
import { Button } from '@whity/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@whity/ui/dialog';
import { useTranslation } from '@whity/features/i18n';
import { CalendarRequestError, type CalendarBookingInvoiceRequest } from '@/lib/calendar/api';

export interface LikelyContact {
  id: number;
  name: string;
  phone_end: string;
  same_phone: boolean;
}

/** The contacts a refusal offers, or null when it is another refusal. */
export function offeredContacts(error: unknown): LikelyContact[] | null {
  if (!(error instanceof CalendarRequestError) || error.code !== 'contact_exists' || !Array.isArray(error.details.contacts)) return null;
  return error.details.contacts as LikelyContact[];
}

export function SamePersonDialog({
  name,
  contacts,
  busy,
  onAnswer,
  onClose,
}: {
  name: string;
  contacts: LikelyContact[] | null;
  busy: boolean;
  onAnswer: (who: CalendarBookingInvoiceRequest) => void;
  onClose: () => void;
}) {
  const t = useTranslation('calendar');
  return (
    <Dialog open={contacts !== null} onOpenChange={(open) => !open && onClose()}>
      {contacts && (
        <DialogContent data-testid="same-person-dialog">
          <DialogHeader>
            <DialogTitle>{t('samePerson.title', 'Is this {name}?', { name })}</DialogTitle>
            <DialogDescription>{t('samePerson.body', 'Someone in your contacts has the same name or phone.')}</DialogDescription>
          </DialogHeader>
          <ul className="m-0 grid list-none gap-2 p-0">
            {contacts.map((c) => (
              <li key={c.id}>
                <Button
                  variant="outline"
                  size="lg"
                  className="h-auto min-h-12 w-full justify-start gap-3 py-2 text-start"
                  disabled={busy}
                  onClick={() => onAnswer({ contact_id: c.id })}
                  data-testid={`same-person-${c.id}`}
                >
                  <Avatar name={c.name} contactId={c.id} size={32} />
                  <span className="min-w-0 flex-1">
                    <span className="block truncate">{c.name}</span>
                    {c.phone_end !== '' && (
                      <span className="block text-sm font-normal text-muted-foreground">
                        {c.same_phone ? t('samePerson.samePhone', 'Same phone, ends in') : t('samePerson.phone', 'Phone ends in')} <bdi dir="ltr">{c.phone_end}</bdi>
                      </span>
                    )}
                  </span>
                </Button>
              </li>
            ))}
          </ul>
          <DialogFooter>
            <Button variant="outline" disabled={busy} onClick={() => onAnswer({ new_contact: true })} data-testid="same-person-new">
              {t('samePerson.new', 'No, someone new')}
            </Button>
          </DialogFooter>
        </DialogContent>
      )}
    </Dialog>
  );
}
