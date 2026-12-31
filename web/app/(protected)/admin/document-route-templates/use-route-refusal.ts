'use client';

import { useCallback } from 'react';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { refusedText } from '@/lib/refused-text';

/** Why a route could not be made, changed or deleted, in the reader’s language (#3480). */
export function useRouteRefusal(): (answer: unknown, fallback: string, status?: number) => string {
  const t = useTranslation('admin');
  const language = useLanguageCode();

  return useCallback(
    (answer, fallback, status) => {
      const details = (answer as { details?: Record<string, unknown> } | null | undefined)?.details ?? {};
      const value = (key: string): string => String(details[key] ?? '');
      // Mistakes in the drawing. The server words these for whoever calls the API, so English readers get ours too.
      const drawing: Record<string, string> = {
        choose_who: t('routeTemplates.refused.chooseWho', 'Choose again who stage {step} goes to. Nobody is chosen, or the choice can’t be used.', { step: value('step') }),
        rule_missing: t('routeTemplates.refused.ruleMissing', 'Stage {step} uses an add-on that is no longer here. Choose somebody else for it.', { step: value('step') }),
        too_many_steps: t('routeTemplates.refused.tooManyStages', 'This route has {count} stages. The most allowed here is {limit}.', { count: value('count'), limit: value('limit') }),
        step_name_too_long: t('routeTemplates.refused.stageNameTooLong', 'The name of stage {step} is too long. Use at most {limit} characters.', { step: value('step'), limit: value('limit') }),
        decides_and_tells: t('routeTemplates.refused.decidesAndTells', 'Stage {step} can’t both ask for a decision and only tell people. Choose one.', { step: value('step') }),
        too_many_values: t('routeTemplates.refused.tooManyValues', 'Stage {step} asks for too many values. The most is {limit}.', { step: value('step'), limit: value('limit') }),
        value_name_missing: t('routeTemplates.refused.valueNameMissing', 'Stage {step}: write a name for value {value}.', { step: value('step'), value: value('value') }),
        value_name_too_long: t('routeTemplates.refused.valueNameTooLong', 'Stage {step}: a name is too long. Use one line of at most {limit} characters.', { step: value('step'), limit: value('limit') }),
        value_options_count: t('routeTemplates.refused.valueOptionsCount', 'Stage {step}: value {value} needs 2 to {limit} choices.', { step: value('step'), value: value('value'), limit: value('limit') }),
        value_option_incomplete: t('routeTemplates.refused.valueOptionIncomplete', 'Stage {step}: write a name for every choice of value {value}.', { step: value('step'), value: value('value') }),
        values_not_here: t('routeTemplates.refused.valuesNotHere', 'Stage {step} can’t ask for values, because nobody can fill them in there. Ask for them at the stage before.', { step: value('step') }),
        too_many_left_out: t('routeTemplates.refused.tooManyLeftOut', 'Stage {step} leaves out people by too many questions. The most is {limit}.', { step: value('step'), limit: value('limit') }),
        opinions_not_here: t('routeTemplates.refused.opinionsNotHere', 'Stage {step} can’t ask for opinions. That is for a stage where people review and pass it on.', { step: value('step') }),
        days_out_of_range: t('routeTemplates.refused.daysOutOfRange', 'Stage {step}: the number of days must be from 1 to {limit}.', { step: value('step'), limit: value('limit') }),
        one_final_only: t('routeTemplates.refused.oneFinalOnly', 'A route makes one final document, so keep only one final document stage.'),
        final_not_last: t('routeTemplates.refused.finalNotLast', 'The final document must be the last stage.'),
        final_unavailable: t('routeTemplates.refused.finalUnavailable', 'PDFs can’t be made here, so a route can’t end with a final document. Ask your administrator to set up PDFs.'),
        final_template_closed: t('routeTemplates.refused.finalTemplateClosed', 'Stage {step}: you can’t open the template chosen for the final document. Choose another one.', { step: value('step') }),
        step_to_itself: t('routeTemplates.refused.stageToItself', 'Stage {step} leads to itself. Lead it to another stage.', { step: value('step') }),
        not_a_decision: t('routeTemplates.refused.notADecision', 'Stage {step} has a path for an answer, but it asks for no decision. Make it a decision, or remove the path.', { step: value('step') }),
        rejection_to_final: t('routeTemplates.refused.rejectionToFinal', 'A rejection at stage {step} can’t lead to the final document. Lead it to another stage.', { step: value('step') }),
        two_ways: t('routeTemplates.refused.twoWays', 'Stage {step} has two paths for the same answer. Keep one.', { step: value('step') }),
        description_too_long: t('routeTemplates.refused.descriptionTooLong', 'That description is too long. Use at most {limit} characters.', { limit: value('limit') }),
      };
      const code = String(details.code ?? '');
      if (Object.hasOwn(drawing, code)) return drawing[code];

      const words = {
        not_allowed: t('routeTemplates.refused.notAllowed', 'You don’t have the permission for this. Ask an administrator.'),
        group_gone: t('routeTemplates.refused.groupGone', 'This group no longer exists. Choose another one.'),
        rule_refused: t('routeTemplates.refused.ruleRefused', 'This rule can’t be used. Check what you chose, or choose another rule.'),
        route_name_taken: t('routeTemplates.refused.nameTaken', 'There is already a route with that name.'),
        route_in_use: t('routeTemplates.refused.inUse', 'This route is chosen for approvals in the settings. Choose another one there first, then delete it.'),
        route_gone: t('routeTemplates.refused.gone', 'This route no longer exists.'),
        name_missing: t('routeTemplates.refused.nameMissing', 'Write a name first.'),
        name_too_long: t('routeTemplates.refused.nameTooLong', 'That name is too long. Use a shorter one.'),
      };
      return refusedText(answer, language, words, fallback, status);
    },
    [language, t]
  );
}
