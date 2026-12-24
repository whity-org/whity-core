'use client';

/**
 * Easy review for one route (WHIT-1859): the large pages its people get first.
 * Off until somebody turns it on here. The server says whether the route's
 * shape works with them and why not; this only words its reasons.
 */
import { useId, useState } from 'react';
import { Switch } from '@whity/ui/switch';
import { useTranslation } from '@whity/features/i18n';
import { api } from '@/lib/api/client';
import { useToast } from '@/lib/toast-context';
import type { GuidedProblem } from '../types';

export function EasyReviewSwitch({
  templateId,
  on,
  problems,
  unsaved,
  finalises,
  byHand,
  onTurned,
  onByHand,
}: {
  templateId: number;
  on: boolean;
  problems: GuidedProblem[];
  /** The canvas has changes the server hasn't seen, so its reasons may be old. */
  unsaved: boolean;
  /** Its last stage makes the final document. */
  finalises: boolean;
  /** Somebody prints that document and signs it by hand. */
  byHand: boolean;
  onTurned: (on: boolean) => void;
  onByHand: (on: boolean) => void;
}) {
  const t = useTranslation('admin');
  const { addToast } = useToast();
  const [busy, setBusy] = useState(false);
  const id = useId();

  const reasons: Record<string, string> = {
    no_stages: t('routeTemplates.easy.no_stages', 'This route has no stages yet.'),
    no_review: t('routeTemplates.easy.no_review', 'Add a stage where somebody reads the application and passes it on, before the decision.'),
    no_decision: t('routeTemplates.easy.no_decision', 'Add one stage at the end where somebody approves or rejects.'),
    after_decision: t('routeTemplates.easy.after_decision', 'Only the final document may come after the decision, and there can be only one decision.'),
    several_deciders: t('routeTemplates.easy.several_deciders', 'Several people decide together here. Easy review works with one person deciding.'),
    all_must_act: t('routeTemplates.easy.all_must_act', 'At a review stage everybody has to act. Let the first person who acts settle it.'),
    branches: t('routeTemplates.easy.branches', 'This route has branches or goes back to an earlier stage. Easy review needs one straight line.'),
    tells_only: t('routeTemplates.easy.tells_only', 'A stage of this route only tells people. Easy review can’t show that yet.'),
    signs: t('routeTemplates.easy.signs', 'A stage of this route asks for a signature or a stamp. Easy review can’t show that yet.'),
    asks_values: t('routeTemplates.easy.asks_values', 'A stage of this route asks people to fill in something. Easy review can’t show that yet.'),
    plugin_rule: t('routeTemplates.easy.plugin_rule', 'An add-on chooses the people at one stage. Easy review can’t show that yet.'),
  };
  const why = [...new Set(problems.map((one) => reasons[one.code] ?? t('routeTemplates.easy.other', 'This route can’t use easy review.')))];

  async function turn(next: boolean, what: 'guided_review' | 'certificate_by_hand' = 'guided_review') {
    setBusy(true);
    const failed = t('routeTemplates.easy.failed', 'Easy review could not be changed. Try again.');
    try {
      const { error, response } = await api.PATCH('/api/v1/document-route-templates/{id}', {
        params: { path: { id: templateId } },
        body: { [what]: next },
      });
      if (!response.ok) {
        addToast((error as { error?: string } | null | undefined)?.error ?? failed, 'error');
        return;
      }
      if (what === 'certificate_by_hand') {
        onByHand(next);
        addToast(t('routeTemplates.easy.byHand.saved', 'Saved. Applications sent from now on follow it.'), 'success');
        return;
      }
      onTurned(next);
      addToast(next ? t('routeTemplates.easy.turnedOn', 'Easy review is on for this route') : t('routeTemplates.easy.turnedOff', 'Easy review is off for this route'), 'success');
    } catch {
      addToast(failed, 'error');
    } finally {
      setBusy(false);
    }
  }

  return (
    <section data-slot="easy-review-switch" className="flex flex-wrap items-start justify-between gap-x-6 gap-y-3 rounded-lg border border-border bg-card p-4">
      <div className="min-w-0 flex-1 basis-72 space-y-1.5 text-sm">
        <label htmlFor={id} className="font-medium">
          {t('routeTemplates.easy.title', 'Easy review')}
        </label>
        <p id={`${id}-line`} className="text-muted-foreground">
          {t('routeTemplates.easy.line', 'The people of this route read each application in large text, one section at a time, and are led to the next step. “Show everything” always opens today’s page.')}
        </p>
        {unsaved ? (
          <p>{t('routeTemplates.easy.unsaved', 'Save the route first, then you can change this.')}</p>
        ) : (
          why.length > 0 && (
            <div className="space-y-1">
              <p>{on ? t('routeTemplates.easy.notShown', 'It is on, but people see today’s page because:') : t('routeTemplates.easy.cannot', 'It can’t be turned on yet:')}</p>
              <ul className="list-disc space-y-1 ps-5">
                {why.map((reason) => (
                  <li key={reason}>{reason}</li>
                ))}
              </ul>
            </div>
          )
        )}
      </div>
      <Switch id={id} aria-describedby={`${id}-line`} checked={on} disabled={busy || unsaved || (!on && why.length > 0)} onCheckedChange={(next) => void turn(next)} />
      {on && finalises && (
        <div className="flex basis-full flex-wrap items-start justify-between gap-x-6 gap-y-3 border-t border-border pt-4">
          <div className="min-w-0 flex-1 basis-72 space-y-1.5 text-sm">
            <label htmlFor={`${id}-hand`} className="font-medium">
              {t('routeTemplates.easy.byHand', 'The final document is signed by hand')}
            </label>
            <p id={`${id}-hand-line`} className="text-muted-foreground">
              {t('routeTemplates.easy.byHand.line', 'Whoever approves prints it and signs it. The applicant hears about the approval only when they say it is ready, and where to collect it.')}
            </p>
          </div>
          <Switch id={`${id}-hand`} aria-describedby={`${id}-hand-line`} checked={byHand} disabled={busy || unsaved} onCheckedChange={(next) => void turn(next, 'certificate_by_hand')} />
        </div>
      )}
    </section>
  );
}
