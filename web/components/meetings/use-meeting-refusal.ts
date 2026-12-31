'use client';

import { useCallback } from 'react';
import { useTranslation } from '@whity/features/i18n';
import { useRoutingRefusal } from '@/components/documents/use-routing-refusal';
import { MeetingRequestError } from '@/lib/meetings/api';

/**
 * Why a meeting, its body or a decision could not be changed, in the reader’s language (#3480).
 * The server writes for programs here, so English readers get these words too.
 */
export function useMeetingErrorText(): (error: unknown, fallback: string) => string {
  const t = useTranslation('meetings');
  const routing = useRoutingRefusal();

  return useCallback(
    (error, fallback) => {
      if (!(error instanceof MeetingRequestError)) return fallback;
      if (error.status === 403) return t('refused.notAllowed', 'You can’t do that.');
      if (error.status === 404) return t('refused.gone', 'This is not here any more. Load the page again.');
      const value = (key: string): string => String(error.details[key] ?? '');
      const code = String(error.details.code ?? '');
      const words: Record<string, string> = {
        agenda_cancelled: t('refused.agendaCancelled', 'This meeting was cancelled, so nothing can be added to its agenda.'),
        agenda_held: t('refused.agendaHeld', 'This meeting was already held. Add the item to the next meeting instead.'),
        document_gone: t('refused.documentGone', 'That document is not here any more. Choose another one.'),
        item_decided: t('refused.itemDecided', 'A decision was recorded on this item, so it can’t be removed.'),
        order_changed: t('refused.orderChanged', 'The agenda changed while you were ordering it. Load the page again.'),
        people_many: t('refused.peopleMany', 'There are too many people on the list. The most allowed is {max}.', { max: value('max') }),
        person_unnamed: t('refused.personUnnamed', 'Person {position} on the list has no name. Choose somebody or write a name.', { position: value('position') }),
        person_twice: t('refused.personTwice', 'Person {position} is on the list twice. Remove one of them.', { position: value('position') }),
        person_name_long: t('refused.personNameLong', 'The name of person {position} is too long. Use at most {max} characters.', { position: value('position'), max: value('max') }),
        person_name_line: t('refused.personNameLine', 'Write the name of person {position} on one line.', { position: value('position') }),
        person_note_long: t('refused.personNoteLong', 'The note for person {position} is too long. Use at most {max} characters.', { position: value('position'), max: value('max') }),
        person_not_here: t('refused.personNotHere', 'Somebody on the list is not in this workspace. Add them as a guest, by name.'),
        key_needed: t('refused.keyNeeded', 'Write a short code for the body.'),
        key_taken: t('refused.keyTaken', 'Another body already uses the code {key}. Choose a different one.', { key: value('key') }),
        key_wrong: t('refused.keyWrong', 'The code can have small English letters, digits, - and _ only, up to 64. Start with a letter or a digit.'),
        unit_gone: t('refused.unitGone', 'That unit is not here any more. Choose another one.'),
        body_has_meetings: t('refused.bodyHasMeetings', 'This body has meetings on record, so it can’t be deleted. Turn it off instead.'),
        member_not_here: t('refused.memberNotHere', 'Only an active member of this workspace can sit on the body.'),
        number_empty: t('refused.numberEmpty', 'Write the decision number, or leave it out to get the next one.'),
        number_line: t('refused.numberLine', 'Write the decision number on one line.'),
        number_long: t('refused.numberLong', 'The decision number is too long. Use at most {max} characters.', { max: value('max') }),
        number_just_taken: t('refused.numberJustTaken', 'Another decision took the number {number} just now, so nothing was saved. Try again.', { number: value('number') }),
        number_taken: t('refused.numberTaken', 'The number {number} is already used by another decision. Use a different one.', { number: value('number') }),
        number_none_free: t('refused.numberNoneFree', 'We couldn’t find a free number for this decision. Write the number yourself.'),
        choose_decision: t('refused.chooseDecision', 'Choose what was decided.'),
        item_gone: t('refused.itemGone', 'This item is not on the agenda any more. Load the page again.'),
        meeting_gone: t('refused.meetingGone', 'This meeting is not here any more.'),
        body_gone: t('refused.bodyGone', 'This body is not here any more. Choose another one.'),
        decide_not_held: t('refused.decideNotHeld', 'Record that the meeting took place first. Then you can record what it decided.'),
        time_needed: t('refused.timeNeeded', 'Choose a date and a time.'),
        time_wrong: t('refused.timeWrong', 'Check the date and the time.'),
        body_inactive: t('refused.bodyInactive', 'This body is turned off, so it can’t have a new meeting. Turn it on first.'),
        cannot_schedule: t('refused.cannotSchedule', 'This meeting was held or cancelled, so its date can’t change.'),
        cannot_hold: t('refused.cannotHold', 'Only a meeting with a date can be recorded as held, and only once.'),
        cannot_cancel: t('refused.cannotCancel', 'This meeting was already held or cancelled, so it can’t be cancelled.'),
        changed: t('refused.changed', 'This meeting was changed by somebody else just now. Load the page again.'),
        no_date: t('refused.noDate', 'Give the meeting a date first. Then invite the members.'),
        invite_cancelled: t('refused.inviteCancelled', 'This meeting was cancelled, so nobody can be invited to it.'),
        invite_held: t('refused.inviteHeld', 'This meeting was already held, so nobody can be invited to it.'),
        no_members: t('refused.noMembers', 'This body has no members yet. Add them first.'),
        not_invited: t('refused.notInvited', 'You have no invitation to this meeting to answer.'),
        attendance_cancelled: t('refused.attendanceCancelled', 'This meeting was cancelled, so nobody attended it.'),
        attendance_not_held: t('refused.attendanceNotHeld', 'Record that the meeting took place first. Then you can record who was there.'),
        text_empty: t('refused.textEmpty', 'Write something here first.'),
        text_long: t('refused.textLong', 'This is too long. Use at most {max} characters.', { max: value('max') }),
      };
      if (Object.hasOwn(words, code)) return words[code] ?? fallback;

      // A decision on a document moves it along its route, which refuses with codes of its own.
      return error.status === 422 ? routing({ error: error.serverMessage, details: error.details }, fallback) : fallback;
    },
    [routing, t]
  );
}
