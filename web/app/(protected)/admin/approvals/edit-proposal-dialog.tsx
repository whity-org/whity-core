'use client';

/**
 * Edit, then approve (register 7.5a's Edit): change what the agent will send
 * before it runs. Plain values get a field each, a text in two languages one
 * for each language; anything else nested stays as
 * JSON, which is honest about its shape rather than guessing a form for it.
 * Approving here sends the edited arguments; the server checks them all
 * again, as it does for an unedited approval.
 */

import { useState } from 'react';
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@whity/ui/dialog';
import { Button } from '@whity/ui/button';
import { Input } from '@whity/ui/input';
import { Textarea } from '@whity/ui/textarea';
import { Icon } from '@whity/ui/icon';
import { BILINGUAL, isLocalizedText, type LocalizedText } from '@whity/ui/localized-text';
import { useFormattingLocale, useTranslation } from '@whity/features/i18n';
import { fieldLabel } from '@/components/agents/proposal-changes';
import type { AgentProposal } from '@/components/agents/proposals';

type Draft = Record<string, string>;

function isPlain(value: unknown): value is string | number | boolean | null {
  return value === null || ['string', 'number', 'boolean'].includes(typeof value);
}

function toDraft(args: Record<string, unknown>): Draft {
  return Object.fromEntries(
    Object.entries(args).map(([key, value]) => [
      key,
      isPlain(value) ? (value === null ? '' : String(value)) : JSON.stringify(value, null, 2),
    ]),
  );
}

/** Back to the types the agent sent: a number stays a number, nested stays parsed. */
function fromDraft(original: Record<string, unknown>, draft: Draft): Record<string, unknown> | string {
  const out: Record<string, unknown> = {};
  for (const [key, text] of Object.entries(draft)) {
    const was = original[key];
    if (typeof was === 'number') {
      const n = Number(text);
      if (text.trim() === '' || Number.isNaN(n)) return key;
      out[key] = n;
    } else if (typeof was === 'boolean') {
      out[key] = text === 'true';
    } else if (isPlain(was)) {
      out[key] = was === null && text === '' ? null : text;
    } else {
      try {
        out[key] = JSON.parse(text);
      } catch {
        return key;
      }
    }
  }
  return out;
}

export function EditProposalDialog({
  proposal,
  agent,
  busy,
  onCancel,
  onApprove,
}: {
  proposal: AgentProposal;
  /** The agent's name, as the page shows it. */
  agent: string;
  busy: boolean;
  onCancel: () => void;
  onApprove: (args: Record<string, unknown>) => void;
}) {
  const t = useTranslation('admin');
  const language = useFormattingLocale();
  const original = (proposal.arguments ?? {}) as Record<string, unknown>;
  const [draft, setDraft] = useState<Draft>(() => toDraft(original));
  // Checked as the person types: the field says what to do, and Approve with
  // changes waits until everything is valid (TplApprovalsDecided note 4).
  const parsed = fromDraft(original, draft);
  const invalid = typeof parsed === 'string' ? parsed : null;

  const languageName: Record<string, string> = {
    ar: t('approvals.editDialog.arabic', 'Arabic'),
    en: t('approvals.editDialog.english', 'English'),
  };

  const submit = () => {
    if (typeof parsed !== 'string') onApprove(parsed);
  };

  return (
    <Dialog open onOpenChange={(open) => !open && onCancel()}>
      <DialogContent closeLabel={t('approvals.editDialog.close', 'Close')}>
        <DialogHeader>
          <DialogTitle>{t('approvals.editDialog.title', 'Edit before approving')}</DialogTitle>
          <DialogDescription>
            {t(
              'approvals.editDialog.describe',
              'Change what {agent} will send, then approve it. The agent sees what you changed.',
            ).replace('{agent}', agent)}
          </DialogDescription>
        </DialogHeader>
        <form
          className="grid gap-4"
          onSubmit={(event) => {
            event.preventDefault();
            submit();
          }}
        >
          {Object.keys(draft).length === 0 && (
            <p className="text-sm text-muted-foreground">
              {t('approvals.editDialog.nothing', 'This request has nothing to change.')}
            </p>
          )}
          {Object.entries(draft).map(([key, value]) => {
            const id = `proposal-arg-${key}`;
            const label = fieldLabel(key, language);
            if (isLocalizedText(original[key])) {
              const text = JSON.parse(value) as LocalizedText;
              const languages = [...new Set([...BILINGUAL, ...Object.keys(text)])];
              return (
                <fieldset key={key} className="m-0 grid min-w-0 gap-1.5 border-0 p-0">
                  <legend className="mb-1.5 p-0 text-sm font-medium" id={id}>
                    {label}
                  </legend>
                  {languages.map((code) => (
                    <div key={code} className="grid gap-1">
                      <label id={`${id}-${code}-label`} htmlFor={`${id}-${code}`} className="text-sm text-muted-foreground">
                        {languageName[code] ?? code}
                      </label>
                      <Input
                        id={`${id}-${code}`}
                        value={text[code] ?? ''}
                        lang={code}
                        dir="auto"
                        aria-labelledby={`${id} ${id}-${code}-label`}
                        onChange={(event) => {
                          const next = { ...text, [code]: event.target.value };
                          // A language that was not there and is blank again stays out.
                          if (event.target.value === '' && !(code in (original[key] as LocalizedText))) delete next[code];
                          setDraft({ ...draft, [key]: JSON.stringify(next) });
                        }}
                      />
                    </div>
                  ))}
                </fieldset>
              );
            }
            const nested = !isPlain(original[key]);
            return (
              <div key={key} className="grid gap-1.5">
                <label htmlFor={id} className="text-sm font-medium">
                  {label}
                </label>
                {nested ? (
                  <Textarea
                    id={id}
                    value={value}
                    rows={4}
                    dir="ltr"
                    className="font-mono text-xs"
                    aria-invalid={invalid === key || undefined}
                    aria-describedby={invalid === key ? `${id}-error` : undefined}
                    onChange={(event) => {
                      setDraft({ ...draft, [key]: event.target.value });
                    }}
                  />
                ) : (
                  <Input
                    id={id}
                    value={value}
                    inputMode={typeof original[key] === 'number' ? 'decimal' : undefined}
                    aria-invalid={invalid === key || undefined}
                    aria-describedby={invalid === key ? `${id}-error` : undefined}
                    onChange={(event) => {
                      setDraft({ ...draft, [key]: event.target.value });
                    }}
                  />
                )}
                {invalid === key && (
                  <p id={`${id}-error`} className="text-sm text-error-text">
                    {nested
                      ? t('approvals.editDialog.invalidJson', 'This needs to stay valid JSON.')
                      : t('approvals.editDialog.invalidNumber', 'This needs to be a number.')}
                  </p>
                )}
              </div>
            );
          })}
          <DialogFooter>
            <Button type="button" variant="ghost" onClick={onCancel} disabled={busy}>
              {t('approvals.editDialog.cancel', 'Cancel')}
            </Button>
            <Button type="submit" disabled={busy || invalid !== null}>
              <Icon name="check" size={16} />
              {t('approvals.editDialog.approve', 'Approve with changes')}
            </Button>
          </DialogFooter>
        </form>
      </DialogContent>
    </Dialog>
  );
}
