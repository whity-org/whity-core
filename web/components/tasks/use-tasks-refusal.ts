'use client';

import { useCallback } from 'react';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { refusedText } from '@/lib/refused-text';
import { tasksResult } from './task-types';

/**
 * Why Taskaat, or Whity on the way to it, refused, in the reader's language (#3480).
 * A reason Taskaat wrote itself has no code and shows as it came.
 */
export function useTasksRefusal(): (answer: unknown, fallback: string) => string {
  const t = useTranslation('tasks');
  const language = useLanguageCode();

  return useCallback(
    (answer, fallback) => {
      const existing = (answer as { details?: { existing_task?: unknown } } | null | undefined)?.details?.existing_task;
      const words = {
        task_duplicate:
          typeof existing === 'string'
            ? t('refused.duplicateOf', 'This board already has an open task with that title: {task}. Work on it, or choose another title.', { task: existing })
            : t('refused.duplicate', 'This board already has an open task with that title. Work on it, or choose another title.'),
        taskaat_not_connected: t('refused.notConnected', 'This workspace isn’t connected to Taskaat yet. Somebody who manages tasks can connect it on the Tasks page.'),
        taskaat_lapsed: t('refused.lapsed', 'The connection to Taskaat has ended. Somebody who manages tasks needs to connect it again.'),
        taskaat_not_answering: t('refused.notAnswering', 'Taskaat isn’t answering. Try again in a minute.'),
        taskaat_timeout: t('refused.timeout', 'Taskaat took too long to answer. If you were changing something, it may have been saved, so look before you try again.'),
        taskaat_unreadable: t('refused.unreadable', 'We can’t read what Taskaat answered. Open the task in Taskaat for now.'),
        taskaat_refused: t('refused.refused', 'Taskaat didn’t accept this.'),
        taskaat_update_needed: t('refused.updateNeeded', 'Taskaat needs an update before this can be done here. Do it in Taskaat for now.'),
        taskaat_connect_failed: t('refused.connectFailed', 'Taskaat didn’t connect this workspace. Try again.'),
        taskaat_sign_in_ended: t('refused.signInEnded', 'This sign-in has ended, or wasn’t started here. Connect again.'),
        taskaat_other_person: t('refused.otherPerson', 'Somebody else started connecting. They need to finish it.'),
        taskaat_no_address: t('refused.noAddress', 'Taskaat can’t be connected here yet, because this installation’s web address isn’t set. Ask whoever runs it.'),
        taskaat_unknown_label: t('refused.unknownLabel', 'A label you chose isn’t on this board any more. Nothing was saved. Choose the labels again.'),
        taskaat_link_not_found: t('refused.linkNotFound', 'A task to wait for isn’t among the tasks you can open here. Nothing was saved.'),
        taskaat_link_self: t('refused.linkSelf', 'A task can’t wait for itself. Nothing was saved.'),
        taskaat_link_circle: t('refused.linkCircle', 'These tasks would wait for each other, so none could start. Nothing was saved.'),
        taskaat_rules_changed: t('refused.rulesChanged', 'Somebody changed these rules since you opened them. Nothing was saved. Look at the new ones and change them again.'),
        task_created_incomplete: t('refused.createdIncomplete', 'The task was created, but its labels or who has it weren’t saved. Open the task to set them.'),
        task_gone: t('refused.taskGone', 'This task isn’t here any more, or you can’t open it.'),
        assignee_gone: t('refused.assigneeGone', 'Whoever you chose isn’t in this workspace any more. Choose somebody else.'),
      };
      return refusedText(answer, language, words, fallback);
    },
    [language, t]
  );
}

/** {@link tasksResult}, with the refusal in the reader's language. */
export function useTasksResult() {
  const refused = useTasksRefusal();

  return useCallback(
    <T,>(result: Parameters<typeof tasksResult<T>>[0], fallback: string): T =>
      tasksResult(result.error ? { ...result, error: { ...result.error, error: refused(result.error, fallback) } } : result, fallback),
    [refused]
  );
}
