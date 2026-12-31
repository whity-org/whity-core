'use client';

/** What may be done with an item's state now, as the server lists it (plugins' steps too). */

import { useState } from 'react';
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { catalogueApi, type Listing } from '@/lib/catalogue/api';
import { useToast } from '@/lib/toast-context';
import { Button } from '@whity/ui/button';
import { Textarea } from '@whity/ui/textarea';
import { useTranslation } from '@whity/features/i18n';
import { Field, useText } from './bits';
import { useCatalogueErrorText } from './use-catalogue-refusal';

type Step = NonNullable<Listing['steps']>[number];

export function StepButtons({ listing, onChanged }: { listing: Listing; onChanged: () => Promise<void> }) {
  const t = useTranslation('admin');
  const catalogueErrorText = useCatalogueErrorText();
  const text = useText();
  const { addToast } = useToast();
  const [busy, setBusy] = useState<string | null>(null);
  const [asking, setAsking] = useState<Step | null>(null);
  const [reason, setReason] = useState('');

  const take = async (step: Step, why = '') => {
    setBusy(step.to);
    try {
      await catalogueApi.step(listing.id, step.to, why);
      await onChanged();
      setAsking(null);
      setReason('');
    } catch (e) {
      addToast(catalogueErrorText(e), 'error');
    } finally {
      setBusy(null);
    }
  };

  return (
    <>
      {(listing.steps ?? []).map((step) => (
        <Button
          key={step.to}
          // Putting a draft on sale is what its page is for; every other step is a side one.
          variant={listing.status === 'draft' && step.to === 'live' ? 'default' : 'outline'}
          loading={busy === step.to}
          disabled={busy !== null}
          onClick={() => (step.needs_reason ? setAsking(step) : void take(step))}
          data-testid={`listing-step-${step.to}`}
        >
          {text(step.label)}
        </Button>
      ))}
      <Dialog open={asking !== null} onOpenChange={(open) => !open && setAsking(null)}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>{text(asking?.label)}</DialogTitle>
          </DialogHeader>
          <Field id="step-reason" label={t('catalogue.why', 'Why')}>
            <Textarea id="step-reason" rows={3} value={reason} onChange={(e) => setReason(e.target.value)} className="md:text-sm" />
          </Field>
          <DialogFooter>
            <Button variant="outline" onClick={() => setAsking(null)}>
              {t('action.cancel', 'Cancel')}
            </Button>
            <Button loading={busy !== null} disabled={reason.trim() === ''} onClick={() => asking && void take(asking, reason.trim())}>
              {text(asking?.label)}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </>
  );
}
