'use client';

/**
 * /contacts/[id] (WHIT-955, `TplContacts` record): a customer or supplier.
 * WhatsApp, Call and Email open the person's own apps; the details; Your
 * fields, with a link to add one for people who manage fields; and the
 * person in Whity the contact is linked to. Change is the main button;
 * archiving can be undone, so it asks nothing and offers Restore.
 *
 * A supplier shows what they supply and their purchase orders (WHIT-1234).
 * A customer shows their money from the books: what they owe, their
 * invoices, payments and statement, with New invoice (WHIT-1318).
 */

import { use, useState } from 'react';
import Link from 'next/link';
import { AdminHeader } from '@/components/admin/admin-header';
import { LoadProblem } from '@/components/load-problem';
import { NoAccess } from '@/components/no-access';
import { ContactFormDialog } from '@/components/contacts/contact-form-dialog';
import { CustomerActivity } from '@/components/contacts/customer-activity';
import { TreatmentPlansCard } from '@/components/calendar/treatment-plans';
import { CALENDAR_WRITE } from '@/lib/calendar/api';
import { SupplierActivity } from '@/components/contacts/supplier-activity';
import { ContactMoney } from '@/components/money/contact-money';
import { ContactLoyalty } from '@/components/loyalty/contact-loyalty';
import { CompanyPeople, ContactActivityTimeline, ContactDeals } from '@/components/crm/contact-deals';
import { fieldLabel, isEditableHere } from '@/components/contacts/field-input';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { useToast } from '@/lib/toast-context';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Avatar } from '@whity/ui/avatar';
import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { ConfirmAction } from '@whity/ui/confirm-action';
import { Icon } from '@whity/ui/icon';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import {
  CONTACTS_READ,
  CONTACTS_WRITE,
  FIELDS_MANAGE,
  ContactRequestError,
  contactsApi,
  customFieldsApi,
  fieldText,
  type Contact,
} from '@/lib/contacts/api';
import { useContactRefusal } from '@/components/contacts/use-contact-refusal';

function digits(phone: string): string {
  return phone.replace(/[^\d]/g, '');
}

export default function ContactPage({ params }: { params: Promise<{ id: string }> }) {
  const { id } = use(params);
  const contactId = Number(id);
  const t = useTranslation('admin');
  const refused = useContactRefusal();
  const language = useLanguageCode();
  const toast = useToast();
  const { has, loading: accessLoading } = useCapabilities();
  const canWrite = has(CONTACTS_WRITE);
  const canManageFields = has(FIELDS_MANAGE);
  // The same list as the server's ContactLinks::OPENS.
  const mayConfirm =
    canWrite &&
    ['quotes:read', 'sales_orders:read', 'proposals:read', 'invoices:read', 'payments:read', 'deals:manage'].every((p) => has(p));
  const [editing, setEditing] = useState(false);
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  const [inviting, setInviting] = useState(false);
  /** WHIT-1534: where an invitation that was refused is fixed, shown under the reason. */
  const [problemLink, setProblemLink] = useState<{ href: string; label: string } | null>(null);

  const [changed, setChanged] = useState<Contact | null>(null);
  const { data, loading, error, forbidden, refetch } = useFetch(async () => {
    const [contact, fields] = await Promise.all([contactsApi.get(contactId), customFieldsApi.list('contact')]);
    return { contact, fields };
  }, [contactId]);

  if (!accessLoading && !has(CONTACTS_READ)) {
    return <NoAccess area={t('contacts.area', 'contacts')} permission={CONTACTS_READ} />;
  }
  if (error) {
    return (
      <LoadProblem
        forbidden={forbidden}
        message={t('contacts.error.loadOne', 'The contact could not be loaded. It may have been removed.')}
        onRetry={refetch}
        area={t('contacts.area', 'contacts')}
      />
    );
  }
  if (loading || !data) {
    return <div className="h-40 animate-pulse rounded-lg bg-muted" aria-busy="true" />;
  }

  const contact = changed !== null && changed.id === data.contact.id ? changed : data.contact;
  const values = (contact.fields as Record<string, unknown> | undefined) ?? {};
  const fields = data.fields.filter(isEditableHere);
  const kind =
    contact.is_customer && contact.is_supplier
      ? t('contacts.kind.both', 'Customer and supplier')
      : contact.is_supplier
        ? t('contacts.kind.supplier', 'Supplier')
        : t('contacts.kind.customer', 'Customer');

  const setContact = (next: Contact) => setChanged(next);

  const archive = async (archived: boolean) => {
    setBusy(true);
    setProblem(null);
    setProblemLink(null);
    try {
      const next = archived ? await contactsApi.archive(contact.id) : await contactsApi.restore(contact.id);
      setContact(next);
      toast.addToast(
        archived ? t('contacts.archived', '{name} is archived.', { name: contact.name }) : t('contacts.restored', '{name} is back.', { name: contact.name }),
        'success'
      );
    } catch (e) {
      setProblem(refused(e));
    } finally {
      setBusy(false);
    }
  };

  const confirmAddress = async () => {
    setBusy(true);
    setProblem(null);
    setProblemLink(null);
    try {
      setContact(await contactsApi.update(contact.id, { link_confirmed: true }));
      toast.addToast(t('contacts.linkWaits.done', 'The address is confirmed.'), 'success');
    } catch (e) {
      setProblem(refused(e));
    } finally {
      setBusy(false);
    }
  };

  // WHIT-1428 (design section 41 Q4): email the contact a link to their account.
  const invite = async () => {
    setBusy(true);
    setProblem(null);
    setProblemLink(null);
    try {
      const sent = await contactsApi.invite(contact.id);
      toast.addToast(t('contacts.invite.sent', 'Invitation sent to {email}.', { email: sent.email }), 'success');
    } catch (e) {
      // WHIT-1534: say why, in the reader's language, and where to fix it.
      const reason = e instanceof ContactRequestError && e.status === 409 ? e.reason : null;
      switch (reason) {
        case 'no_customer_role':
          setProblem(t('contacts.invite.noCustomerRole', 'Choose the role customers get before you invite them. You do this in Settings › Sign-up.'));
          setProblemLink({ href: '/admin/settings/customer-signup', label: t('contacts.invite.openSignup', 'Open Sign-up settings') });
          break;
        case 'customer_area_off':
          setProblem(t('contacts.invite.areaOff', 'The customer area is off. Turn it on in Settings › Customer area first.'));
          setProblemLink({ href: '/admin/settings/customer-area', label: t('contacts.invite.openArea', 'Open Customer area settings') });
          break;
        case 'no_email':
          setProblem(t('contacts.invite.noEmail', 'Add an email address to this contact first.'));
          break;
        case 'has_account':
          setProblem(t('contacts.invite.hasAccount', 'This contact already has an account.'));
          break;
        case 'already_member':
          setProblem(t('contacts.invite.alreadyMember', 'This address already has an account here. Link the contact to them instead.'));
          break;
        case 'archived':
          setProblem(t('contacts.invite.archived', 'This contact is archived. Restore it to invite them.'));
          break;
        default:
          setProblem(e instanceof ContactRequestError && e.status === 409 && e.serverMessage !== null ? e.serverMessage : refused(e, t('contacts.invite.failed', 'The invitation wasn’t sent. Try again.')));
      }
    } finally {
      setBusy(false);
      setInviting(false);
    }
  };

  const details: { label: string; value: string; mono?: boolean }[] = [
    { label: t('contacts.field.jobTitle', 'Job title'), value: contact.job_title ?? '' },
    { label: t('contacts.field.website', 'Website'), value: contact.website ?? '', mono: true },
    { label: t('contacts.field.contactPerson', 'Contact person'), value: contact.contact_person },
    { label: t('contacts.field.mobile', 'Mobile'), value: contact.mobile, mono: true },
    { label: t('contacts.field.phone', 'Phone'), value: contact.phone, mono: true },
    { label: t('contacts.field.email', 'Email'), value: contact.email, mono: true },
    { label: t('contacts.field.taxNumber', 'Tax number'), value: contact.tax_number, mono: true },
    { label: t('contacts.field.paymentTerms', 'How they pay'), value: contact.payment_terms },
    { label: t('contacts.field.address', 'Address'), value: contact.address },
  ].filter((d) => d.value !== '');

  return (
    <div className="space-y-6">
      <AdminHeader
        breadcrumb={
          <Link href="/contacts" className="hover:underline">
            {t('contacts.title', 'Contacts')}
          </Link>
        }
        title={contact.name}
        description={contact.kind === 'company' ? `${t('contacts.kind.companyWord', 'Company')} · ${kind}` : kind}
        action={
          canWrite && !contact.archived ? (
            <Button onClick={() => setEditing(true)} data-testid="contact-edit">
              <Icon name="edit" />
              {t('contacts.edit', 'Change')}
            </Button>
          ) : undefined
        }
      />

      {contact.kind !== 'company' && contact.company_id ? (
        <p className="text-sm">
          {t('contacts.worksAt', 'Works at')}{' '}
          <Link href={`/contacts/${contact.company_id}`} className="text-link underline-offset-4 hover:underline" data-testid="contact-company-link">
            {contact.company_name ?? ''}
          </Link>
        </p>
      ) : null}

      {contact.archived && (
        <Alert>
          <AlertDescription className="flex flex-wrap items-center justify-between gap-3">
            {t('contacts.archived.notice', 'This contact is archived. It is kept, but left out of lists.')}
            {canWrite && (
              <Button variant="outline" loading={busy} onClick={() => void archive(false)}>
                <Icon name="undo" />
                {t('contacts.restore', 'Restore')}
              </Button>
            )}
          </AlertDescription>
        </Alert>
      )}
      {contact.link_waits && (
        <Alert data-testid="contact-link-waits">
          <AlertDescription className="flex flex-wrap items-center justify-between gap-3">
            {mayConfirm
              ? t(
                  'contacts.linkWaits.confirm',
                  'The email address was changed. Until you confirm it, whoever has this address can’t see the customer’s quotes, orders and bills in their account.'
                )
              : t(
                  'contacts.linkWaits',
                  'The email address was changed. A colleague who can see this customer’s quotes, orders and bills has to confirm it before the address opens them.'
                )}
            {mayConfirm && (
              <Button variant="outline" loading={busy} onClick={() => void confirmAddress()} data-testid="contact-link-confirm">
                {t('contacts.linkWaits.button', 'Confirm the address')}
              </Button>
            )}
          </AlertDescription>
        </Alert>
      )}
      {problem && (
        <Alert variant="destructive" data-testid="contact-problem">
          <AlertDescription className="space-y-1">
            <span className="block">{problem}</span>
            {problemLink && (
              <Link href={problemLink.href} className="block font-medium underline" data-testid="contact-problem-link">
                {problemLink.label}
              </Link>
            )}
          </AlertDescription>
        </Alert>
      )}

      <div className="flex flex-wrap items-center gap-3">
        <Avatar name={contact.name} contactId={contact.id} size={48} />
        {contact.mobile !== '' && (
          <Button variant="outline" asChild>
            <a href={`https://wa.me/${digits(contact.mobile)}`} target="_blank" rel="noreferrer">
              <Icon name="whatsapp" />
              {t('contacts.whatsapp', 'WhatsApp')}
            </a>
          </Button>
        )}
        {(contact.mobile !== '' || contact.phone !== '') && (
          <Button variant="outline" asChild>
            <a href={`tel:${contact.mobile !== '' ? contact.mobile : contact.phone}`}>
              <Icon name="phone" />
              {t('contacts.call', 'Call')}
            </a>
          </Button>
        )}
        {contact.email !== '' && (
          <Button variant="outline" asChild>
            <a href={`mailto:${contact.email}`}>
              <Icon name="mail" />
              {t('contacts.email', 'Email')}
            </a>
          </Button>
        )}
        {/* WHIT-1428 (design section 41 Q4): their own account in the customer area. */}
        {canWrite && !contact.archived && contact.email !== '' && contact.profile_id === null && (
          <Button variant="outline" loading={busy} onClick={() => setInviting(true)} data-testid="contact-invite">
            <Icon name="mail" />
            {t('contacts.invite', 'Invite to their account')}
          </Button>
        )}
        {contact.profile_id !== null && (
          <span className="text-sm text-muted-foreground" data-testid="contact-has-account">
            {t('contacts.hasAccount', 'Has an account')}
          </span>
        )}
      </div>
      <ConfirmAction
        open={inviting}
        onOpenChange={setInviting}
        title={t('contacts.invite.title', 'Invite {name} to their account?', { name: contact.name })}
        description={t(
          'contacts.invite.body',
          'We email {email} a link to their account, where they see their bookings, bills and messages with you. The link works for 7 days.',
          { email: contact.email }
        )}
        confirmLabel={t('contacts.invite.send', 'Send the invitation')}
        cancelLabel={t('contacts.invite.cancel', 'Not now')}
        variant="default"
        onConfirm={invite}
      />

      <div className="grid gap-6 lg:grid-cols-2">
        <section className="space-y-3 rounded-lg border border-border p-5">
          <h2 className="text-sm font-semibold text-muted-foreground">{t('contacts.details', 'Details')}</h2>
          {details.length === 0 ? (
            <p className="text-sm text-muted-foreground">{t('contacts.details.none', 'No details yet.')}</p>
          ) : (
            <dl className="divide-y divide-border">
              {details.map((d) => (
                <div key={d.label} className="grid grid-cols-[10rem_1fr] gap-3 py-2.5 text-sm">
                  <dt className="text-muted-foreground">{d.label}</dt>
                  <dd className={d.mono ? 'font-mono' : undefined} dir={d.mono ? 'ltr' : undefined}>
                    {d.value}
                  </dd>
                </div>
              ))}
            </dl>
          )}
          {contact.tags.length > 0 && (
            <div className="flex flex-wrap gap-1 pt-2">
              {contact.tags.map((tag) => (
                <Badge key={tag.id} variant="secondary">
                  {tag.name}
                </Badge>
              ))}
            </div>
          )}
          {contact.profile && (
            <p className="flex items-center gap-2 pt-2 text-sm">
              <Avatar name={contact.profile.display_name ?? ''} personId={contact.profile.id} size={24} />
              {t('contacts.linked', 'Linked to {name} in {product}', { name: contact.profile.display_name ?? '' })}
            </p>
          )}
          {contact.notes !== '' && <p className="whitespace-pre-wrap pt-2 text-sm">{contact.notes}</p>}
        </section>

        <section className="space-y-3 rounded-lg border border-border p-5">
          <h2 className="flex items-center gap-2 text-sm font-semibold text-muted-foreground">
            <Icon name="field" size={16} />
            {t('contacts.yourFields', 'Your fields')}
          </h2>
          {fields.length === 0 ? (
            <p className="text-sm text-muted-foreground">
              {t('contacts.yourFields.none', 'Your workspace has no fields of its own on contacts yet.')}
            </p>
          ) : (
            <dl className="divide-y divide-border">
              {fields.map((field) => (
                <div key={field.key} className="grid grid-cols-[10rem_1fr] gap-3 py-2.5 text-sm">
                  <dt className="text-muted-foreground">{fieldLabel(field, language)}</dt>
                  <dd data-private="">{fieldText(field, values[field.key], t('contacts.yes', 'Yes'), t('contacts.no', 'No')) || '–'}</dd>
                </div>
              ))}
            </dl>
          )}
          {canManageFields && (
            <Link href="/admin/settings/fields" className="inline-block text-sm text-link hover:underline">
              {t('contacts.yourFields.add', 'Add a field to all contacts')}
            </Link>
          )}
        </section>
      </div>

      <CompanyPeople contact={contact} />
      {contact.is_customer && <ContactLoyalty contactId={contact.id} />}
      {contact.is_customer && <ContactDeals contactId={contact.id} />}
      {contact.is_customer && <ContactActivityTimeline contactId={contact.id} />}
      {contact.is_customer && <ContactMoney contactId={contact.id} />}
      {contact.is_customer && <CustomerActivity contactId={contact.id} />}
      {/* WHIT-1444 (AP.22): their treatment plans, for people who see the calendar. */}
      {contact.is_customer && <TreatmentPlansCard contactId={contact.id} canChange={has(CALENDAR_WRITE) && !contact.archived} />}
      {contact.is_supplier && <ContactMoney contactId={contact.id} side="purchase" />}
      {contact.is_supplier && <SupplierActivity contactId={contact.id} />}

      {canWrite && !contact.archived && (
        <div className="border-t border-border pt-4">
          <Button variant="outline" loading={busy} onClick={() => void archive(true)} data-testid="contact-archive">
            {t('contacts.archive', 'Archive')}
          </Button>
        </div>
      )}

      {editing && (
        <ContactFormDialog
          open={editing}
          onOpenChange={setEditing}
          contact={contact}
          fields={data.fields}
          onSaved={(next) => {
            setContact(next);
            setEditing(false);
            toast.addToast(t('contacts.saved', 'Saved.'), 'success');
          }}
        />
      )}
    </div>
  );
}
