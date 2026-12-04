'use client';

/** Correcting what a customer has, up or down, with the reason (WHIT-1522). */

import { useState } from 'react';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { loyaltyApi, newRef, type LoyaltyMember, type LoyaltyWritten } from '@/lib/loyalty/api';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { Textarea } from '@whity/ui/textarea';
import { useTranslation } from '@whity/features/i18n';
import { useLoyaltyError } from './staff-bits';
import { useCount } from './words';

export function CorrectBalanceDialog({
  member,
  onOpenChange,
  onDone,
}: {
  member: LoyaltyMember;
  onOpenChange: (open: boolean) => void;
  onDone: (written: LoyaltyWritten) => void;
}) {
  const t = useTranslation('admin');
  const count = useCount();
  const errorText = useLoyaltyError();
  const [ref] = useState(newRef);
  const [wanted, setWanted] = useState(String(member.balance));
  const [note, setNote] = useState('');
  const [busy, setBusy] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  const save = async () => {
    setProblem(null);
    if (!/^\d{1,7}$/.test(wanted.trim())) {
      setProblem(t('loyalty.correct.needNumber', 'Type how many they should have, such as 7.'));
      return;
    }
    const points = Number(wanted) - member.balance;
    if (points === 0) {
      setProblem(t('loyalty.correct.same', 'That is what they have now.'));
      return;
    }
    if (note.trim() === '') {
      setProblem(t('loyalty.correct.needWhy', 'Say why, so others understand it later.'));
      return;
    }
    setBusy(true);
    try {
      onDone(await loyaltyApi.adjust(member.id, { points, note: note.trim(), external_ref: ref }));
    } catch (e) {
      setProblem(errorText(e));
      setBusy(false);
    }
  };

  return (
    <Dialog open onOpenChange={onOpenChange}>
      <DialogContent data-testid="loyalty-correct-dialog">
        <DialogHeader>
          <DialogTitle>{t('loyalty.correct.title', 'Correct the balance')}</DialogTitle>
          <DialogDescription>
            {t('loyalty.correct.hint', 'They have {count} now. The correction stays in what happened, with your name.', { count: count(member.kind, member.balance) })}
          </DialogDescription>
        </DialogHeader>
        <div className="grid gap-4">
          <Input
            id="loyalty-correct-to"
            inputMode="numeric"
            dir="ltr"
            label={t('loyalty.correct.to', 'How many should they have?')}
            value={wanted}
            onChange={(e) => setWanted(e.target.value)}
          />
          <div className="flex flex-col gap-1">
            <label htmlFor="loyalty-correct-why" className="text-xs font-semibold text-foreground">
              {t('loyalty.correct.why', 'Why? Customers don’t see this')}
            </label>
            <Textarea id="loyalty-correct-why" rows={2} maxLength={300} value={note} onChange={(e) => setNote(e.target.value)} />
          </div>
        </div>
        {problem && (
          <Alert variant="destructive">
            <AlertDescription>{problem}</AlertDescription>
          </Alert>
        )}
        <DialogFooter>
          <Button variant="outline" onClick={() => onOpenChange(false)} disabled={busy}>
            {t('action.cancel', 'Cancel')}
          </Button>
          <Button onClick={() => void save()} loading={busy} data-testid="loyalty-correct-save">
            {t('loyalty.correct.save', 'Correct it')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
