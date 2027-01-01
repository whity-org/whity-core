'use client';

import { useCallback } from 'react';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { CrmRequestError } from '@/lib/crm/api';
import { refusedText } from '@/lib/refused-text';

/** Why a deal, a lead or a pipeline could not be changed, in the reader’s language (#3480). */
export function useCrmErrorText(): (error: unknown) => string {
  const t = useTranslation('admin');
  const language = useLanguageCode();

  return useCallback(
    (error) => {
      const failed = t('crm.refused.failed', 'This did not work. Try again.');
      if (!(error instanceof CrmRequestError)) return language === 'en' && error instanceof Error ? error.message : failed;
      const fallback = language === 'en' ? error.message : failed;
      if (![403, 409, 422].includes(error.status)) return fallback;
      const value = (key: string): string => String(error.details[key] ?? '');
      const words = {
        forbidden: t('crm.refused.forbidden', 'You can’t do this here. Ask a manager.'),
        own_deals_only: t('crm.refused.ownDealsOnly', 'You can only add deals of your own here.'),
        not_the_owner: t('crm.refused.notTheOwner', 'Only the owner or a manager can hand it to somebody else.'),
        closed: value('kind') === 'lead' ? t('crm.refused.leadClosed', 'This lead is closed, so it no longer changes. Work on its contact or its deal instead.') : t('crm.refused.closed', 'This deal is closed. Reopen it to change it.'),
        waiting: t('crm.refused.waiting', 'This win is waiting for approval.'),
        route_gone: t('crm.refused.routeGone', 'The approval route chosen in the settings no longer exists. Choose another one, or none, and try again.'),
        nobody_at_step: t('crm.refused.nobodyAtStep', 'Nobody can approve this win now. Ask an administrator to choose somebody for the approval, then try again.'),
        needs_person: t('crm.refused.needsPerson', 'Choose who will do this.'),
        done_time: t('crm.refused.doneTime', 'This one is done, so its time can’t change.'),
        choose_contact: t('crm.refused.chooseContact', 'Choose a contact from this workspace.'),
        choose_company: t('crm.refused.chooseCompany', 'Choose a company from this workspace.'),
        choose_person: t('crm.refused.choosePerson', 'Choose a person in this workspace.'),
        choose_quote: t('crm.refused.chooseQuote', 'Choose a quote from this workspace.'),
        choose_invoice: t('crm.refused.chooseInvoice', 'Choose an invoice from this workspace.'),
        other_customer: t('crm.refused.otherCustomer', 'This is for another customer, not the one on the deal.'),
        text_long: t('crm.refused.textLong', 'This is too long. Use at most {max} characters.', { max: value('max') }),
        note_empty: t('crm.refused.noteEmpty', 'Write the note first.'),
        subject_empty: t('crm.refused.subjectEmpty', 'Say what it is about.'),
        duration_range: t('crm.refused.durationRange', 'The length is from 0 to 1,440 minutes.'),
        choose_time: t('crm.refused.chooseTime', 'Choose a date and time.'),
        choose_day: t('crm.refused.chooseDay', 'Choose a date.'),
        title_empty: t('crm.refused.titleEmpty', 'Give the deal a title.'),
        lead_name: t('crm.refused.leadName', 'Give the lead a name.'),
        email_wrong: t('crm.refused.emailWrong', 'That email address doesn’t look right.'),
        phone_wrong: t('crm.refused.phoneWrong', 'That phone number doesn’t look right.'),
        value_wrong: t('crm.refused.valueWrong', 'Type an amount of zero or more.'),
        currency_wrong: t('crm.refused.currencyWrong', 'Choose a currency.'),
        percentage: t('crm.refused.percentage', 'Type a whole number from 0 to 100.'),
        people_many: t('crm.refused.peopleMany', 'A deal can have up to {max} people.', { max: value('max') }),
        why_lost: t('crm.refused.whyLost', 'Choose why the deal was lost.'),
        why_not_fit: t('crm.refused.whyNotFit', 'Say in a few words why it is not a fit.'),
        board_changed: t('crm.refused.boardChanged', 'The board changed while you had it open. Load the page again.'),
        choose_stage: t('crm.refused.chooseStage', 'Choose another open stage of the same pipeline.'),
        pipeline_archived: t('crm.refused.pipelineArchived', 'This pipeline is archived. Choose another one.'),
        no_pipeline: t('crm.refused.noPipeline', 'There is no pipeline to add deals to. Add one in the sales settings.'),
        no_stages: t('crm.refused.noStages', 'This pipeline has no stages. Add one in the sales settings.'),
        most_pipelines: t('crm.refused.mostPipelines', 'A workspace can have up to {max} pipelines.', { max: value('max') }),
        most_stages: t('crm.refused.mostStages', 'A pipeline can have up to {max} stages.', { max: value('max') }),
        choose_default: t('crm.refused.chooseDefault', 'To change the default, choose another pipeline as the default.'),
        default_archived: t('crm.refused.defaultArchived', 'An archived pipeline can’t be the default.'),
        default: t('crm.refused.default', 'Make another pipeline the default before you archive this one.'),
        pipeline_has_deals: t('crm.refused.pipelineHasDeals', 'This pipeline still has open deals ({open_deals}). Move or close them first.', { open_deals: value('open_deals') }),
        last_stage: t('crm.refused.lastStage', 'A pipeline needs at least one stage.'),
        stage_has_deals: t('crm.refused.stageHasDeals', 'This stage still has open deals ({open_deals}). Choose a stage to move them to.', { open_deals: value('open_deals') }),
        stages_changed: t('crm.refused.stagesChanged', 'The stages changed while you had them open. Load the page again.'),
        stale_days: t('crm.refused.staleDays', 'Type a number of days from 1 to 365.'),
        date_wrong: t('crm.refused.dateWrong', 'Choose the first and the last day.'),
        period_wrong: t('crm.refused.periodWrong', 'Choose up to two years. The first day can’t be after the last.'),
        name_empty: t('crm.refused.nameEmpty', 'Give it a name.'),
      };
      // The server names its fields here; our words read better in English too.
      if (error.code === 'date_wrong' || error.code === 'period_wrong') return words[error.code];
      return refusedText({ error: error.serverMessage, details: error.details }, language, words, fallback);
    },
    [language, t]
  );
}
