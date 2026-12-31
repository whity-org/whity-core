'use client';

import { useCallback } from 'react';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { refusedText } from '@/lib/refused-text';

/** Why a document could not be sent along a route, in the reader’s language (#3480). */
export function useRoutingRefusal(): (answer: unknown, fallback: string) => string {
  const t = useTranslation('documents');
  const language = useLanguageCode();

  return useCallback(
    (answer, fallback) => {
      const details = (answer as { details?: Record<string, unknown> } | null | undefined)?.details ?? {};
      const value = (key: string): string => String(details[key] ?? '');
      const words = {
        no_steps: t('routing.refused.noSteps', 'This route has no steps, so it would reach nobody. Add at least one.'),
        template_empty: t('routing.refused.templateEmpty', 'This route has no stages yet, so it would reach nobody. Draw at least one on it first.'),
        too_many_steps: t('routing.refused.tooManySteps', 'This route has {count} steps. The most allowed here is {limit}.', { count: value('count'), limit: value('limit') }),
        too_many_people: t('routing.refused.tooManyPeople', 'Step {step} would reach {count} people. The most allowed for one step is {limit}. Choose a smaller group.', { step: value('step'), count: value('count'), limit: value('limit') }),
        choose_who: t('routing.refused.chooseWho', 'Choose again who step {step} goes to. Nobody is chosen, or the choice can’t be used.', { step: value('step') }),
        rule_missing: t('routing.refused.ruleMissing', 'Step {step} uses an add-on that is no longer here. Choose somebody else for it.', { step: value('step') }),
        step_unresolved: t('routing.refused.stepUnresolved', 'We couldn’t work out who step {step} is for. Try again, or choose somebody else for it.', { step: value('step') }),
        withdrawn: t('routing.refused.withdrawn', 'This document was withdrawn, so it can’t be sent.'),
        final_unavailable: t('routing.refused.finalUnavailable', 'This route ends with a final document, but PDFs can’t be made here. Remove that step, or ask your administrator to set up PDFs.'),
        final_not_possible: t('routing.refused.finalNotPossible', 'This route ends with a final document, but this can’t have one.'),
        final_no_template: t('routing.refused.finalNoTemplate', 'This route ends with a final document, but no template is chosen for it. Choose one on the route first.'),
        final_template_gone: t('routing.refused.finalTemplateGone', 'The template for the final document no longer exists. Choose another one on the route.'),
        final_template_unpublished: t('routing.refused.finalTemplateUnpublished', 'The template for the final document isn’t published yet. Publish it first.'),
        final_nothing_to_retry: t('routing.refused.finalNothingToRetry', 'There is no final document to try again. Load the page again to see how it stands.'),
        final_not_yours: t('routing.refused.finalNotYours', 'Only somebody who manages this route can try again.'),
        title_too_long: t('routing.refused.titleTooLong', 'That title is too long. Use a shorter one.'),
        route_gone: t('routing.refused.routeGone', 'This route no longer exists. Choose another one.'),
        nobody_at_step:
          value('step') === ''
            ? t('where.stuckNext', 'Nobody can do the next step now. Ask an administrator to give somebody this role, or to choose somebody else for it on the route, then try again. Somebody who was invited has to accept first.')
            : t('where.stuckAt', 'Nobody can do "{step}" now. Ask an administrator to give somebody this role, or to choose somebody else for it on the route, then try again. Somebody who was invited has to accept first.', { step: value('step') }),
      };
      return refusedText(answer, language, words, fallback);
    },
    [language, t]
  );
}
