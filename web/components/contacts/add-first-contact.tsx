'use client';

/**
 * Said under an empty customer or supplier list, with a way to add the first
 * one right there (WHIT-1915): going to Contacts for it loses what was typed.
 */

import { useState } from 'react';
import { useCapabilities } from '@/hooks/useCapabilities';
import { useFetch } from '@/hooks/useFetch';
import { CONTACTS_WRITE, customFieldsApi, type Contact } from '@/lib/contacts/api';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { useTranslation } from '@whity/features/i18n';
import { ContactFormDialog } from './contact-form-dialog';

export function AddFirstContact({ as, onAdded }: { as: 'customer' | 'supplier'; onAdded: (contact: Contact) => void | Promise<void> }) {
  const t = useTranslation('admin');
  const { has } = useCapabilities();
  const [adding, setAdding] = useState(false);

  if (!has(CONTACTS_WRITE)) {
    return (
      <p className="text-sm text-muted-foreground">
        {as === 'supplier'
          ? t('contacts.first.askSupplier', 'No suppliers yet. Ask someone who keeps contacts to add one.')
          : t('contacts.first.askCustomer', 'No customers yet. Ask someone who keeps contacts to add one.')}
      </p>
    );
  }

  return (
    // Its form is inside another one here: saving the contact must not send that one too.
    <div className="space-y-1.5" onSubmit={(e) => e.stopPropagation()}>
      <p className="text-sm text-muted-foreground">
        {as === 'supplier' ? t('contacts.first.noSuppliers', 'No suppliers yet.') : t('contacts.first.noCustomers', 'No customers yet.')}
      </p>
      <Button type="button" variant="outline" onClick={() => setAdding(true)} data-testid="add-first-contact">
        <Icon name="plus" />
        {as === 'supplier' ? t('contacts.first.addSupplier', 'Add a supplier') : t('contacts.first.addCustomer', 'Add a customer')}
      </Button>
      {adding && (
        <FirstContactDialog
          as={as}
          onClose={() => setAdding(false)}
          onSaved={async (contact) => {
            await onAdded(contact);
            setAdding(false);
          }}
        />
      )}
    </div>
  );
}

function FirstContactDialog({ as, onClose, onSaved }: { as: 'customer' | 'supplier'; onClose: () => void; onSaved: (contact: Contact) => void }) {
  // The workspace's own fields, one of which may be required.
  const fields = useFetch(() => customFieldsApi.list('contact'), []);
  if (fields.loading) return null;

  return (
    <ContactFormDialog
      open
      onOpenChange={(open) => {
        if (!open) onClose();
      }}
      contact={null}
      startsAs={as}
      fields={fields.data ?? []}
      onSaved={onSaved}
    />
  );
}
