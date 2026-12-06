'use client';

/**
 * What an owner does about a vendor (design section 45 §4.2, MK.4, MK.5):
 *
 * - Invite a workspace by its @handle, on terms it reads before accepting.
 * - Approve what it sent. The application the person read is named, so one that
 *   was taken back and sent again is never approved unread.
 * - Change its plan, categories and commission.
 * - Refuse, suspend or remove it, with a reason the vendor reads.
 */

import { useState } from 'react';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { platformApi, type PlatformVendorDetail, type VendorTerms } from '@/lib/platform/api';
import { useTranslation } from '@whity/features/i18n';
import { Button } from '@whity/ui/button';
import { Textarea } from '@whity/ui/textarea';
import { Labelled, Problem, usePlatformErrorText } from './bits';
import { TermsFields, termsBody, termsDraft } from './fields';

/** Sends, with the busy state and the refusal in the dialog. */
function useSending(onDone: () => void) {
  const errorText = usePlatformErrorText();
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);
  const send = async (work: () => Promise<unknown>) => {
    setBusy(true);
    setProblem(null);
    try {
      await work();
      onDone();
    } catch (e) {
      setProblem(errorText(e));
      setBusy(false);
    }
  };
  return { busy, problem, setProblem, send };
}

export function InviteVendorDialog({ onClose, onDone }: { onClose: () => void; onDone: () => void }) {
  const t = useTranslation('admin');
  const before = termsDraft();
  const [handle, setHandle] = useState('');
  const [terms, setTerms] = useState(before);
  const { busy, problem, setProblem, send } = useSending(onDone);

  const invite = () => {
    const body = termsBody(terms, before);
    if (handle.trim() === '') setProblem(t('marketplace.invite.needHandle', 'Write the workspace’s @handle.'));
    else if (body === null) setProblem(t('marketplace.badPercent', 'A commission is a percentage from 0 to 100, such as 12.5.'));
    else void send(() => platformApi.invite(handle.trim(), body));
  };

  return (
    <Dialog open onOpenChange={(o) => !o && onClose()}>
      <DialogContent data-testid="vendor-invite-dialog" className="max-h-[90vh] overflow-y-auto">
        <DialogHeader>
          <DialogTitle>{t('marketplace.invite.title', 'Invite a vendor')}</DialogTitle>
          <DialogDescription>{t('marketplace.invite.hint', 'Its owners see the invitation and what you offer, and decide.')}</DialogDescription>
        </DialogHeader>
        <div className="grid gap-4">
          <Input
            id="vendor-handle"
            dir="ltr"
            label={t('marketplace.invite.handle', 'The workspace’s @handle')}
            placeholder="@example-bakery"
            value={handle}
            onChange={(e) => setHandle(e.target.value)}
            maxLength={255}
            data-testid="vendor-handle"
          />
          <TermsFields value={terms} onChange={setTerms} />
        </div>
        <Problem>{problem}</Problem>
        <DialogFooter>
          <Button variant="outline" onClick={onClose} disabled={busy}>
            {t('action.cancel', 'Cancel')}
          </Button>
          <Button onClick={invite} loading={busy} data-testid="vendor-invite-send">
            {t('marketplace.invite.send', 'Send the invitation')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

/** Approve an application, or change what a vendor already agreed to. */
export function VendorTermsDialog({
  vendor,
  applicationId,
  onClose,
  onDone,
}: {
  vendor: PlatformVendorDetail;
  /** The application being approved; null to change a vendor's terms. */
  applicationId: number | null;
  onClose: () => void;
  onDone: () => void;
}) {
  const t = useTranslation('admin');
  const before = termsDraft(vendor);
  const [terms, setTerms] = useState(before);
  const { busy, problem, setProblem, send } = useSending(onDone);

  const save = () => {
    const body: VendorTerms | null = termsBody(terms, before);
    if (body === null) setProblem(t('marketplace.badPercent', 'A commission is a percentage from 0 to 100, such as 12.5.'));
    else void send(() => (applicationId === null ? platformApi.changeVendor(vendor.id, body) : platformApi.approve(vendor.id, applicationId, body)));
  };

  return (
    <Dialog open onOpenChange={(o) => !o && onClose()}>
      <DialogContent data-testid="vendor-terms-dialog" className="max-h-[90vh] overflow-y-auto">
        <DialogHeader>
          <DialogTitle>
            {applicationId === null ? t('marketplace.terms.title', 'Change {name}’s terms', { name: vendor.name }) : t('marketplace.approve.title', 'Approve {name}', { name: vendor.name })}
          </DialogTitle>
          <DialogDescription>
            {applicationId === null
              ? t('marketplace.terms.hint', 'A new commission counts from now on. A paid plan is paid by the vendor, who sees it in its settings.')
              : t('marketplace.approve.hint', 'It can sell on your platform at once. You can change these later.')}
          </DialogDescription>
        </DialogHeader>
        <div className="grid gap-4">
          <TermsFields value={terms} onChange={setTerms} />
        </div>
        <Problem>{problem}</Problem>
        <DialogFooter>
          <Button variant="outline" onClick={onClose} disabled={busy}>
            {t('action.cancel', 'Cancel')}
          </Button>
          <Button onClick={save} loading={busy} data-testid="vendor-terms-save">
            {applicationId === null ? t('marketplace.save', 'Save changes') : t('marketplace.approve.action', 'Approve')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

export type ReasonAction = 'refuse' | 'suspend' | 'remove';

/** Refuse, suspend or remove a vendor. Each needs a reason, which the vendor reads. */
export function VendorReasonDialog({
  vendor,
  action,
  applicationId,
  onClose,
  onDone,
}: {
  vendor: PlatformVendorDetail;
  action: ReasonAction;
  applicationId: number | null;
  onClose: () => void;
  onDone: () => void;
}) {
  const t = useTranslation('admin');
  const [reason, setReason] = useState('');
  const { busy, problem, setProblem, send } = useSending(onDone);
  const words = {
    refuse: {
      title: t('marketplace.refuse.title', 'Refuse {name}?', { name: vendor.name }),
      hint: t('marketplace.refuse.hint', 'It can apply again later.'),
      verb: t('marketplace.refuse.action', 'Refuse'),
    },
    suspend: {
      title: t('marketplace.suspend.title', 'Suspend {name}?', { name: vendor.name }),
      hint: t('marketplace.suspend.hint', 'It stops selling on your platform until you let it back. It keeps its plan, and what it pays goes on.'),
      verb: t('marketplace.suspend.action', 'Suspend'),
    },
    remove: {
      title: t('marketplace.remove.title', 'Remove {name}?', { name: vendor.name }),
      hint: t('marketplace.remove.hint', 'It leaves your platform now and its plan stops renewing. To come back it has to apply, and a person decides.'),
      verb: t('marketplace.remove.action', 'Remove'),
    },
  }[action];

  const go = () => {
    if (reason.trim() === '') {
      setProblem(t('marketplace.reason.needed', 'Say why in a few words.'));
      return;
    }
    void send(() =>
      action === 'refuse' && applicationId !== null
        ? platformApi.refuse(vendor.id, applicationId, reason.trim())
        : action === 'suspend'
          ? platformApi.suspend(vendor.id, reason.trim())
          : platformApi.remove(vendor.id, reason.trim())
    );
  };

  return (
    <Dialog open onOpenChange={(o) => !o && onClose()}>
      <DialogContent data-testid={`vendor-${action}-dialog`}>
        <DialogHeader>
          <DialogTitle>{words.title}</DialogTitle>
          <DialogDescription>{words.hint}</DialogDescription>
        </DialogHeader>
        <Labelled id="vendor-reason" label={t('marketplace.reason.label', 'Why? The vendor reads this.')}>
          <Textarea id="vendor-reason" value={reason} onChange={(e) => setReason(e.target.value)} maxLength={1000} rows={3} data-testid="vendor-reason" />
        </Labelled>
        <Problem>{problem}</Problem>
        <DialogFooter>
          <Button variant="outline" onClick={onClose} disabled={busy}>
            {t('action.cancel', 'Cancel')}
          </Button>
          <Button variant="destructive" onClick={go} loading={busy} data-testid="vendor-reason-send">
            {words.verb}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
