'use client';

import { useCallback } from 'react';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { refusedText } from '@/lib/refused-text';

/** Why a document could not be sent along a route, answered, signed or asked about, in the reader’s language (#3480). */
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
        withdrawn: t('routing.refused.withdrawn', 'This was withdrawn, so nothing more can happen to it.'),
        final_unavailable: t('routing.refused.finalUnavailable', 'This route ends with a final document, but PDFs can’t be made here. Remove that step, or ask your administrator to set up PDFs.'),
        final_not_possible: t('routing.refused.finalNotPossible', 'This route ends with a final document, but this can’t have one.'),
        final_no_template: t('routing.refused.finalNoTemplate', 'This route ends with a final document, but no template is chosen for it. Choose one on the route first.'),
        final_template_gone: t('routing.refused.finalTemplateGone', 'The template for the final document no longer exists. Choose another one on the route.'),
        final_template_unpublished: t('routing.refused.finalTemplateUnpublished', 'The template for the final document isn’t published yet. Publish it first.'),
        final_nothing_to_retry: t('routing.refused.finalNothingToRetry', 'There is no final document to try again. Load the page again to see how it stands.'),
        final_not_yours: t('routing.refused.finalNotYours', 'Only somebody who manages this route can try again.'),
        title_too_long: t('routing.refused.titleTooLong', 'That title is too long. Use a shorter one.'),
        route_gone: t('routing.refused.routeGone', 'This route no longer exists. Choose another one.'),
        why_decline: t('routing.refused.whyDecline', 'Say why you are declining to sign. Everybody on this route can read the reason.'),
        moved_away: t('routing.refused.movedAway', 'This was moved to somebody else. Nothing is needed from you.'),
        taken_back: t('routing.refused.takenBack', 'The person who sent this to you took it back. Nothing is needed from you.'),
        own_sent: t('routing.refused.ownSent', 'You sent this yourself, so you can’t answer it for somebody who is away. It waits for them until they are back.'),
        nothing_open: t('routing.refused.nothingOpen', 'This isn’t waiting for you now. Load the page again to see where it is.'),
        only_signer: t('routing.refused.onlySigner', 'Only the person it is for can sign this. It waits for them until they are back.'),
        answered_yourself: t('routing.refused.answeredYourself', 'You already answered this step yourself, so you can’t answer it again for somebody else.'),
        sent_back_to_you: t('routing.refused.sentBackToYou', 'This was sent back to you for changes. Send it again when it is ready.'),
        why_not_approved: t('routing.refused.whyNotApproved', 'Say why it is not approved. The person who sent it reads the reason.'),
        cannot_sign_yet: t('routing.refused.cannotSignYet', 'This can’t be signed yet, because no version of it was saved. Ask the person who sent it to send it again.'),
        last_step: t('routing.refused.lastStep', 'This is the last step, so there is nobody to pass it on to. Confirm it instead.'),
        pass_it_on: t('routing.refused.passItOn', 'Pass it on to the next step, or send it back for changes. Somebody after this step decides.'),
        first_step: t('routing.refused.firstStep', 'This is the first step, so there is nobody before you to return it to. Confirm it, or add a note that says what is wrong.'),
        what_to_change: t('routing.refused.whatToChange', 'Say what needs to change. The person who sent it reads this.'),
        no_send_back: t('routing.refused.noSendBack', 'This step can’t send it back to the person who wrote it. Return it to the person before you, or reject it.'),
        nobody_to_send_back: t('routing.refused.nobodyToSendBack', 'There is nobody to send this back to: whoever sent it didn’t sign in, or has no access here any more. Return it to the person before you, or reject it.'),
        moved_on: t('routing.refused.movedOn', 'This changed while you had it open, so nothing was saved. Load the page again and look at it.'),
        nothing_to_resubmit: t('routing.refused.nothingToResubmit', 'This wasn’t sent back to you, so there is nothing to send again.'),
        not_the_sender: t('routing.refused.notTheSender', 'Only the person who sent it on can do that.'),
        worked_on: value('name') === '' ? t('routing.refused.workedOnSince', 'Somebody has already worked on this, so it can’t be taken back or changed. Ask them to return it to you.') : t('routing.refused.workedOn', '{name} has already worked on this, so it can’t be taken back or changed. Ask them to return it to you.', { name: value('name') }),
        all_the_way_through: t('routing.refused.allTheWayThrough', 'This has gone all the way through, so it can’t be taken back or changed.'),
        why_end: t('routing.refused.whyEnd', 'Say why you are ending it. The reason stays on record.'),
        can_be_answered: t('routing.refused.canBeAnswered', 'Somebody can answer this now, so it stays with them. Close this and look again.'),
        already_withdrawn: t('routing.refused.alreadyWithdrawn', 'This was already withdrawn. Open it again to see where it is.'),
        why_move: t('routing.refused.whyMove', 'Say why you are moving it. The reason stays on record.'),
        choose_somebody: t('routing.refused.chooseSomebody', 'Choose somebody who works in this workspace.'),
        not_them: t('routing.refused.notThem', 'This can’t go to them. Choose somebody else, who didn’t send it and has no other part in it.'),
        value_empty: t('routing.refused.valueEmpty', 'Fill in “{label}” first.', { label: value('label') }),
        value_choice: t('routing.refused.valueChoice', 'Choose one of the options for “{label}”.', { label: value('label') }),
        value_person: t('routing.refused.valuePerson', 'Choose somebody in this workspace for “{label}”.', { label: value('label') }),
        value_long: t('routing.refused.valueLong', '“{label}” is too long. Use at most {limit} characters.', { label: value('label'), limit: value('limit') }),
        goes_by_value: t('routing.refused.goesByValue', 'Who gets it depends on “{label}”. Take it back, change it, and send it again.', { label: value('label') }),
        nothing_changed: t('routing.refused.nothingChanged', 'This is what you already sent. Change something first.'),
        take_it_back: t('routing.refused.takeItBack', 'Nobody has worked on it yet, so you can take it back yourself.'),
        with_you: t('routing.refused.withYou', 'It is already with you.'),
        nobody_has_it: t('routing.refused.nobodyHasIt', 'Nobody has it now, so there is nobody to ask.'),
        asked_for_it_back: t('routing.refused.askedForItBack', 'You already asked for it back. They were told.'),
        note_empty: t('routing.refused.noteEmpty', 'Write the note first.'),
        not_with_you: t('routing.refused.notWithYou', 'This isn’t with you now. It may have moved on: load the page again.'),
        person_only: t('routing.refused.personOnly', 'Only a person signed in to Whity can do this.'),
        administrator_only: t('routing.refused.administratorOnly', 'Only an administrator can move this to somebody.'),
        reason_long: t('routing.refused.reasonLong', 'The reason is too long. Make it shorter.'),
        can_not_fill_in: t('routing.refused.canNotFillIn', 'They may not fill in this form, so they can’t change it. Choose somebody else.'),
        unreadable: t('routing.refused.unreadable', 'This can’t be signed or stamped, because its content couldn’t be read. Try again, or tell an administrator.'),
        stamp_gone: t('routing.refused.stampGone', 'The company stamp for this step is no longer here. Tell an administrator.'),
        not_signer: t('routing.refused.notSigner', 'This isn’t waiting for your signature or stamp.'),
        not_holder: t('routing.refused.notHolder', 'You don’t hold this company stamp. Ask whoever looks after the stamps.'),
        content_changed: t('routing.refused.contentChanged', 'This changed since you opened it. Read it again before you sign or stamp.'),
        throttled: t('routing.refused.throttled', 'Too many tries. Wait a few minutes and try again.'),
        second_factor_required: t('routing.refused.secondFactorRequired', 'Confirm it is you first, with the check this account uses.'),
        second_factor_invalid: t('routing.refused.secondFactorInvalid', 'That code isn’t right, or it has expired. Ask for a new one.'),
        fresh_sign_in: t('routing.refused.freshSignIn', 'Sign in again to confirm it is you, then sign or stamp within five minutes.'),
        no_email: t('routing.refused.noEmail', 'This account has no email address to send a code to. Tell an administrator.'),
        consent_required: t('routing.refused.consentRequired', 'Tick the box to agree first.'),
        consent_changed: t('routing.refused.consentChanged', 'The words you agree to have changed. Read them again, then tick the box.'),
        appearance_required: t('routing.refused.appearanceRequired', 'Draw your signature first.'),
        choose_who_to_ask: t('routing.refused.chooseWhoToAsk', 'Choose at least one person to ask.'),
        ask_fewer: t('routing.refused.askFewer', 'Ask at most {limit} people at once.', { limit: value('limit') }),
        answer_days: t('routing.refused.answerDays', 'The number of days to answer is from 1 to {limit}.', { limit: value('limit') }),
        can_not_be_asked: t('routing.refused.canNotBeAsked', 'One of these people can’t be asked here. Load the page again and choose somebody else.'),
        asked_already: t('routing.refused.askedAlready', '{name} was already asked and hasn’t answered yet.', { name: value('name') }),
        choose_applications: t('routing.refused.chooseApplications', 'Choose at least one application.'),
        fewer_applications: t('routing.refused.fewerApplications', 'Choose at most {limit} applications at once.', { limit: value('limit') }),
        not_easy_review: t('routing.refused.notEasyReview', 'This application can’t be reviewed on these pages.'),
        opinion_ended: t('routing.refused.opinionEnded', 'This request for an opinion has already ended.'),
        note_part_gone: t('routing.refused.notePartGone', 'One of your notes is about something this application doesn’t have. Open the application again.'),
        say_why: t('routing.refused.sayWhy', 'Say what or why in a few words.'),
        opinion_not_needed: t('routing.refused.opinionNotNeeded', 'Your opinion is no longer needed. Nothing more is needed from you.'),
        no_opinion_yet: t('routing.refused.noOpinionYet', 'There is no opinion here yet.'),
        opinion_used: t('routing.refused.opinionUsed', 'This opinion was already used, so its note stays as it is.'),
        opinions_on_forms: t('routing.refused.opinionsOnForms', 'You can ask for opinions only on a form somebody sent.'),
        text_empty: t('routing.refused.textEmpty', 'Write something first.'),
        text_long: t('routing.refused.textLong', 'This is too long, or nothing was written. Use at most {limit} characters.', { limit: value('limit') }),
        sender_unknown: t('routing.refused.senderUnknown', 'We don’t know who sent this application, so there is nobody to ask.'),
        question_gone: t('routing.refused.questionGone', 'This question is no longer in the application. Open the application again.'),
        question_closed: t('routing.refused.questionClosed', 'This question is closed. Nothing more is needed.'),
        conversation_full: t('routing.refused.conversationFull', 'This conversation is full. Send the application back with a note instead.'),
        email_off: t('routing.refused.emailOff', 'This workspace can’t send emails now, so nothing was sent. Tell an administrator.'),
        reminded_today: t('routing.refused.remindedToday', 'They already got an email today. Try again tomorrow.'),
        already_told: t('routing.refused.alreadyTold', 'The applicant was already told.'),
        say_where: t('routing.refused.sayWhere', 'Say where it can be collected, in at most {limit} characters.', { limit: value('limit') }),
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
