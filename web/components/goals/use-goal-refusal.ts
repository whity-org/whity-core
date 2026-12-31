'use client';

import { useCallback } from 'react';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { KpiRequestError } from '@/lib/goals/api';
import { refusedText } from '@/lib/refused-text';

/** Why a goal or a KPI could not be saved, in the reader’s language (#3480). */
export function useGoalErrorText(): (error: unknown) => string {
  const t = useTranslation('admin');
  const language = useLanguageCode();

  return useCallback(
    (error) => {
      const failed = t('goals.error.save', 'It could not be saved. Check your connection and try again.');
      if (!(error instanceof KpiRequestError) || error.status < 400 || error.status >= 500) return failed;
      const value = (key: string): string => String(error.details[key] ?? '');
      const words = {
        forbidden: t('goals.refused.forbidden', 'You can’t do this here. Ask someone who manages these goals or numbers.'),
        percentage: t('goals.refused.percentage', 'Type how far it has come, from 0 to 100.'),
        most_goals: t('goals.refused.mostGoals', 'There are already {max} open goals. Close some that are done first.', { max: value('max') }),
        goal_closed: t('goals.refused.goalClosed', 'This goal is closed, so it stays as it was.'),
        no_tasks_yet: t('goals.refused.noTasksYet', 'Counting progress from tasks isn’t ready yet. Choose a KPI, the goals below it, or typing it by hand.'),
        target_is_start: t('goals.refused.targetIsStart', 'The target is where the number starts. Choose where it should get to.'),
        fixed_goal: t('goals.refused.fixedGoal', 'This can’t change after the goal is made. Close this goal and make a new one instead.'),
        fixed_kpi: t('goals.refused.fixedKpi', 'This can’t change after the KPI is made, because its old numbers depend on it. Make a new KPI instead.'),
        no_target: t('goals.refused.noTarget', 'Only a goal counted from a KPI has a starting value and a target.'),
        whity_counts: t('goals.refused.whityCounts', 'Whity counts this by itself, so it can’t be typed.'),
        not_counted: t('goals.refused.notCounted', 'This KPI’s numbers are typed or sent, not counted by Whity.'),
        kpi_archived: t('goals.refused.kpiArchived', 'This KPI is archived. Bring it back first.'),
        choose_kpi: t('goals.refused.chooseKpi', 'Choose a KPI the company watches.'),
        choose_goal: t('goals.refused.chooseGoal', 'Choose an open goal this one supports.'),
        goal_loop: t('goals.refused.goalLoop', 'A goal can’t support itself or a goal below it.'),
        choose_start: t('goals.refused.chooseStart', 'Choose the day it starts.'),
        choose_end: t('goals.refused.chooseEnd', 'Choose the day to reach it by.'),
        ends_before: t('goals.refused.endsBefore', 'It ends before it starts. Change one of the dates.'),
        goal_too_long: t('goals.refused.goalTooLong', 'A goal lasts at most three years. Split a longer one into steps.'),
        choose_branch: t('goals.refused.chooseBranch', 'Choose a branch or team of this company.'),
        choose_person: t('goals.refused.choosePerson', 'Choose someone who works here.'),
        choose_one: t('goals.refused.chooseOne', 'Choose one of the options.'),
        text_empty: t('goals.refused.textEmpty', 'Write something here first.'),
        text_long: t('goals.refused.textLong', 'This is too long. Use at most {max} characters.', { max: value('max') }),
        number: t('goals.refused.number', 'Type a number, such as 1250 or 12.5.'),
        no_decimals: t('goals.refused.noDecimals', 'Type a whole number.'),
        fewer_decimals: t('goals.refused.fewerDecimals', 'There are too many digits after the point. The most is {max}.', { max: value('max') }),
        number_large: t('goals.refused.numberLarge', 'This number is too large.'),
        most_kpis: t('goals.refused.mostKpis', 'There are already {max} KPIs. Archive one that nobody looks at first.', { max: value('max') }),
        choose_count: t('goals.refused.chooseCount', 'Choose what Whity should count.'),
        choose_calendar: t('goals.refused.chooseCalendar', 'Choose the calendar whose periods it is counted for.'),
        calendar_not_used: t('goals.refused.calendarNotUsed', 'A calendar is only for a KPI counted by period.'),
        whole_company: t('goals.refused.wholeCompany', 'This is counted for the whole company only.'),
        one_place: t('goals.refused.onePlace', 'Choose a branch, or a unit with everything beneath it, not both.'),
        no_units: t('goals.refused.noUnits', 'This can’t be counted for a unit and everything beneath it.'),
        direction_known: t('goals.refused.directionKnown', 'Whity already knows whether more or less of this is better.'),
        period_ahead: t('goals.refused.periodAhead', 'This period hasn’t started yet.'),
        no_period: t('goals.refused.noPeriod', 'That day is in none of the calendar’s periods.'),
        most_targets: t('goals.refused.mostTargets', 'A KPI has at most {max} targets.', { max: value('max') }),
        target_twice: t('goals.refused.targetTwice', 'There is already a target for this date.'),
      };
      return refusedText({ error: error.serverMessage, details: error.details }, language, words, failed);
    },
    [language, t]
  );
}
