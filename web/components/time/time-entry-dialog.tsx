'use client';

/**
 * Log time, or change or delete one entry (WHIT-1466, design section 44 §6).
 * The day, what it was for (a time code), how long ("1:30", "1.5" or "90m"),
 * billable (the code's default until the person changes it) and a note.
 */

import { useState } from 'react';
import { DatePicker } from '@/components/ui/date-picker';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { useLocalName } from '@/components/crm/deal-bits';
import { dayKey, hoursMinutes, parseDuration, timeApi, type TimeCode, type TimeEntry } from '@/lib/time/api';
import { Alert, AlertDescription } from '@whity/ui/alert';
import { Button } from '@whity/ui/button';
import { Checkbox } from '@whity/ui/checkbox';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@whity/ui/select';
import { Textarea } from '@whity/ui/textarea';
import { useTranslation } from '@whity/features/i18n';
import { useTimeErrorText } from './use-time-refusal';

export function TimeEntryDialog({
  entry,
  day,
  codes,
  startCode,
  startNote = '',
  onOpenChange,
  onSaved,
}: {
  /** The entry to change; none to log new time. */
  entry?: TimeEntry;
  /** The day a new entry starts on. */
  day: string;
  codes: TimeCode[];
  /** What new time starts on and says, when it is opened from a task. */
  startCode?: number;
  startNote?: string;
  onOpenChange: (open: boolean) => void;
  onSaved: () => void;
}) {
  const t = useTranslation('admin');
  const timeErrorText = useTimeErrorText();
  const localName = useLocalName();
  const [date, setDate] = useState(entry?.work_date ?? day);
  const [codeId, setCodeId] = useState<number | null>(entry?.time_code_id ?? startCode ?? codes[0]?.id ?? null);
  const [duration, setDuration] = useState(entry ? hoursMinutes(entry.minutes) : '');
  const [billable, setBillable] = useState<boolean | null>(entry ? entry.billable : null);
  const [note, setNote] = useState(entry?.note ?? startNote);
  const [busy, setBusy] = useState(false);
  const [confirmDelete, setConfirmDelete] = useState(false);
  const [problem, setProblem] = useState<string | null>(null);

  const code = codes.find((c) => c.id === codeId) ?? null;
  const isBillable = billable ?? code?.billable ?? false;
  const minutes = parseDuration(duration);

  const save = async () => {
    if (codeId === null) {
      setProblem(t('time.form.needCode', 'Choose what the time was for.'));
      return;
    }
    if (minutes === null || minutes < 1 || minutes > 1440) {
      setProblem(t('time.form.needDuration', 'Write how long, such as 1:30 for an hour and a half.'));
      return;
    }
    setBusy(true);
    setProblem(null);
    try {
      const body = { work_date: date, minutes, time_code_id: codeId, billable: isBillable, note };
      if (entry) {
        await timeApi.update(entry.id, body);
      } else {
        await timeApi.log(body);
      }
      onSaved();
    } catch (e) {
      setProblem(timeErrorText(e));
    } finally {
      setBusy(false);
    }
  };

  const remove = async () => {
    if (!entry) return;
    setBusy(true);
    setProblem(null);
    try {
      await timeApi.remove(entry.id);
      onSaved();
    } catch (e) {
      setProblem(timeErrorText(e));
    } finally {
      setBusy(false);
    }
  };

  return (
    <Dialog open onOpenChange={onOpenChange}>
      <DialogContent data-testid="time-entry-dialog" className="max-h-[90vh] overflow-y-auto">
        <DialogHeader>
          <DialogTitle>{entry ? t('time.form.editTitle', 'Change logged time') : t('time.form.newTitle', 'Log time')}</DialogTitle>
          <DialogDescription>{t('time.form.description', 'Your own time on one day. A day holds at most 24 hours.')}</DialogDescription>
        </DialogHeader>
        {entry?.locked ? (
          <Alert>
            <AlertDescription>{t('time.form.locked', 'This time fed an approved hourly rate, so it can’t change.')}</AlertDescription>
          </Alert>
        ) : null}
        <div className="space-y-4">
          <DatePicker
            label={t('time.form.day', 'Day')}
            value={date}
            onChange={(d) => {
              if (d) setDate(dayKey(d));
            }}
          />
          <div className="space-y-1.5">
            <label htmlFor="time-code" className="text-sm font-medium">
              {t('time.form.code', 'What it was for')}
            </label>
            <Select
              value={codeId === null ? undefined : String(codeId)}
              onValueChange={(v) => {
                setCodeId(Number(v));
                setBillable(null);
              }}
            >
              <SelectTrigger id="time-code" data-testid="time-code">
                <SelectValue placeholder={t('time.form.chooseCode', 'Choose')} />
              </SelectTrigger>
              <SelectContent>
                {codes.map((c) => (
                  <SelectItem key={c.id} value={String(c.id)}>
                    {localName(c.names, c.name)}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          </div>
          <Input
            id="time-duration"
            label={t('time.form.duration', 'How long')}
            placeholder="1:30"
            inputMode="decimal"
            dir="ltr"
            value={duration}
            onChange={(e) => setDuration(e.target.value)}
            data-testid="time-duration"
          />
          <p className="text-sm text-muted-foreground">
            {minutes !== null && minutes > 0
              ? t('time.form.durationIs', '{h} hours {m} minutes', { h: Math.floor(minutes / 60), m: minutes % 60 })
              : t('time.form.durationHint', 'Hours and minutes (1:30), hours (1.5) or minutes (90m).')}
          </p>
          <label className="flex items-center gap-2 text-sm">
            <Checkbox checked={isBillable} onCheckedChange={(v) => setBillable(v === true)} data-testid="time-billable" />
            <span>{t('time.form.billable', 'Billable: counts towards the hourly rate')}</span>
          </label>
          <div className="space-y-1.5">
            <label htmlFor="time-note" className="text-sm font-medium">
              {t('time.form.note', 'What you did')}
            </label>
            <Textarea id="time-note" rows={2} maxLength={1000} value={note} onChange={(e) => setNote(e.target.value)} />
          </div>
        </div>
        {problem && (
          <Alert variant="destructive">
            <AlertDescription>{problem}</AlertDescription>
          </Alert>
        )}
        <DialogFooter>
          {entry && !entry.locked ? (
            confirmDelete ? (
              <Button variant="outline" className="me-auto border-destructive text-destructive" onClick={() => void remove()} disabled={busy} data-testid="time-delete-confirm">
                {t('time.form.deleteConfirm', 'Yes, delete it')}
              </Button>
            ) : (
              <Button variant="outline" className="me-auto" onClick={() => setConfirmDelete(true)} disabled={busy} data-testid="time-delete">
                {t('time.form.delete', 'Delete')}
              </Button>
            )
          ) : null}
          <Button variant="outline" onClick={() => onOpenChange(false)} disabled={busy}>
            {t('action.cancel', 'Cancel')}
          </Button>
          {!entry?.locked && (
            <Button onClick={() => void save()} loading={busy} data-testid="time-save">
              {entry ? t('time.form.save', 'Save changes') : t('time.form.add', 'Log it')}
            </Button>
          )}
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
