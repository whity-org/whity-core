'use client';

/**
 * The calendar's shared words (WHIT-944): weekday names, booking states,
 * where a booking came from, and what a refused request means in plain words.
 *
 * One file, so a word the calendar, the hours editor and the settings screen
 * all show has one key and one English source. Every call here is a literal
 * `t()` so `i18n:extract` can read it; the lookups switch on a closed set
 * rather than building a key.
 */

import { useMemo } from 'react';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { CalendarRequestError, timeChanged, type CalendarBooking, type CalendarService } from '@/lib/calendar/api';
import { refusedText } from '@/lib/refused-text';
import { localizedText } from '@whity/ui/localized-text';

export interface CalendarWords {
  /** "Monday" for ISO weekday 1. */
  weekday: (isoWeekday: number) => string;
  /** "Mon" for ISO weekday 1. */
  weekdayShort: (isoWeekday: number) => string;
  status: (status: CalendarBooking['status']) => string;
  source: (source: CalendarBooking['source']) => string;
  /** "45 min" */
  minutes: (n: number) => string;
  /** A service's name in the reader's language, else the other one. */
  serviceName: (service: CalendarService | null | undefined) => string;
  /** A `{ar, en}` label, such as a room's name, in the reader's language. */
  label: (names: Record<string, string> | null | undefined) => string;
  /** A refused request in plain words; `fallback` names what failed. */
  errorText: (error: unknown, fallback: string) => string;
}

export function useCalendarWords(): CalendarWords {
  const t = useTranslation('calendar');
  const language = useLanguageCode();

  return useMemo<CalendarWords>(() => {
    const weekday = (iso: number) => {
      switch (iso) {
        case 1:
          return t('weekday.monday', 'Monday');
        case 2:
          return t('weekday.tuesday', 'Tuesday');
        case 3:
          return t('weekday.wednesday', 'Wednesday');
        case 4:
          return t('weekday.thursday', 'Thursday');
        case 5:
          return t('weekday.friday', 'Friday');
        case 6:
          return t('weekday.saturday', 'Saturday');
        default:
          return t('weekday.sunday', 'Sunday');
      }
    };
    const weekdayShort = (iso: number) => {
      switch (iso) {
        case 1:
          return t('weekday.short.monday', 'Mon');
        case 2:
          return t('weekday.short.tuesday', 'Tue');
        case 3:
          return t('weekday.short.wednesday', 'Wed');
        case 4:
          return t('weekday.short.thursday', 'Thu');
        case 5:
          return t('weekday.short.friday', 'Fri');
        case 6:
          return t('weekday.short.saturday', 'Sat');
        default:
          return t('weekday.short.sunday', 'Sun');
      }
    };
    const status = (value: CalendarBooking['status']) => {
      switch (value) {
        case 'confirmed':
          return t('booking.status.confirmed', 'Booked');
        case 'pending_payment':
          return t('booking.status.pendingPayment', 'Waiting for payment');
        case 'requested':
          return t('booking.status.requested', 'Request: needs your OK');
        case 'cancelled':
          return t('booking.status.cancelled', 'Cancelled');
        default:
          return t('booking.status.expired', 'Not paid in time');
      }
    };
    const source = (value: CalendarBooking['source']) => {
      switch (value) {
        case 'public':
          return t('booking.source.public', 'Booked online by the customer');
        case 'agent':
          return t('booking.source.agent', 'Booked by an agent, approved by a person');
        default:
          return t('booking.source.staff', 'Booked by the team');
      }
    };
    const minutes = (n: number) => t('unit.minutes', '{n} min', { n });
    /** A `{ar, en}` label, such as a room's name, in the reader's language. */
    const label = (names: Record<string, string> | null | undefined) =>
      localizedText(names ?? {}, language, 'en', t('room.unnamed', 'Unnamed room'));
    const serviceName = (service: CalendarService | null | undefined) =>
      service ? localizedText(service.name, language, 'en', t('service.unnamed', 'Unnamed service')) : t('service.unknown', 'A removed service');
    /** Why a booking, a plan or an event was refused, by the server's code (#3480). */
    const refusals = (error: CalendarRequestError): Readonly<Record<string, string>> => {
      const max = String(error.details.max ?? '');
      return {
        meeting: t('refused.meeting', 'This is a meeting. Change its date, place or guests on the meeting itself.'),
        private_event: t('refused.privateEvent', 'This comes from the person’s own calendar. Only they can change it.'),
        nobody_offers: t('refused.nobodyOffers', 'Nobody offers this service.'),
        no_start: t('refused.noStart', 'Choose a time.'),
        no_service: t('refused.noService', 'Choose a service.'),
        form_not_asked: t('refused.formNotAsked', 'This booking doesn’t ask for that form.'),
        form_not_public: t('refused.formNotPublic', 'This form has no public link. Turn on its link under Forms first.'),
        no_email: t('refused.noEmail', 'This customer has no email. Fill it in at the desk instead.'),
        not_a_request: t('refused.notARequest', 'This booking isn’t waiting for an answer any more.'),
        no_suggestion: t('refused.noSuggestion', 'There is no suggested time to take.'),
        not_confirmed: t('refused.notConfirmed', 'This works only for a confirmed booking.'),
        not_started: t('refused.notStarted', 'This booking hasn’t started yet. Check them in when they arrive.'),
        not_on: t('refused.notOn', 'This booking is cancelled or over, so it can’t be changed.'),
        visit_finished: t('refused.visitFinished', 'This visit is finished, so it can’t be moved.'),
        visit_record: t('refused.visitRecord', 'This visit already has notes or files, so it stays with the same person. Make a new booking for somebody else.'),
        person_no_service: t('refused.personNoService', 'This person doesn’t offer this service.'),
        person_not_all: t('refused.personNotAll', 'This person doesn’t offer all of these services.'),
        nobody_all: t('refused.nobodyAll', 'Nobody does all of these services. Choose somebody for each, or anyone.'),
        booking_ended: t('refused.bookingEnded', 'This booking has ended, so it can’t be cancelled.'),
        booking_over: t('refused.bookingOver', 'This booking is already cancelled or has ended.'),
        one_place_each: t('refused.onePlaceEach', 'A booking of several services keeps the room and equipment chosen for each.'),
        place_for_each_need: t('refused.placeForEachNeed', 'Choose one room or piece of equipment for each thing the service needs.'),
        place_not_suited: t('refused.placeNotSuited', 'This room or equipment can’t be used for this service.'),
        too_soon: t('refused.tooSoon', 'This time is too soon to book. Pick a later one.'),
        too_far: t('refused.tooFar', 'This time is too far ahead to book. Pick an earlier one.'),
        services_many: t('refused.servicesMany', 'One booking holds up to {max} services.', { max }),
        multi_service_off: t('refused.multiServiceOff', 'Booking several services at once is turned off here. Book them one at a time.'),
        currencies_mixed: t('refused.currenciesMixed', 'These services are priced in different currencies, so they can’t be booked together.'),
        call_to_move: t('refused.callToMove', 'This booking can’t be moved online. To move it, please call us.'),
        deposit_refunded: t('refused.depositRefunded', 'This deposit was already refunded.'),
        deposit_used: t('refused.depositUsed', 'They came, so the deposit counts toward the bill.'),
        deposit_to_come: t('refused.depositToCome', 'The visit is still to come. Cancel it first.'),
        no_deposit: t('refused.noDeposit', 'There is no paid deposit to refund.'),
        plan_no_title: t('refused.planNoTitle', 'Give the plan a title.'),
        plan_not_active: t('refused.planNotActive', 'This plan isn’t active any more.'),
        plan_all_booked: t('refused.planAllBooked', 'Every step of this plan is booked.'),
        no_time: t('refused.noTime', 'There is no free time in this step’s gap. Choose a time yourself.'),
        step_booked: t('refused.stepBooked', 'This step is already booked.'),
        plan_templates_many: t('refused.planTemplatesMany', 'A service can have up to 10 plan templates.'),
        template_no_title: t('refused.templateNoTitle', 'Give each template a title.'),
        plan_steps_count: t('refused.planStepsCount', 'A plan has from 1 to {max} steps.', { max }),
        plan_gap: t('refused.planGap', 'The time between steps is from 0 to {max} days, the shortest first.', { max }),
        period_long: t('refused.periodLong', 'Choose a period of up to 13 months.'),
        length_by_service: t('refused.lengthByService', 'A booking lasts as long as its service. Choose another service to change its length.'),
        time_long: t('refused.timeLong', 'This is longer than a year.'),
        event_title: t('refused.eventTitle', 'Give it a title of up to 200 characters.'),
        customer_name: t('refused.customerName', 'Give the customer’s name, up to 200 characters.'),
        customer_email: t('refused.customerEmail', 'The customer’s email address doesn’t look right.'),
        customer_phone: t('refused.customerPhone', 'The customer’s phone number doesn’t look right.'),
        people_many: t('refused.peopleMany', 'An event holds up to {max} people.', { max }),
        order_wrong: t('refused.orderWrong', 'Give a start and an end, with the end after the start.'),
        may_not_post: t('refused.mayNotPost', 'You can’t post to this calendar. Ask someone who manages it.'),
        may_not_sort: t('refused.mayNotSort', 'You can’t change the categories. Ask someone who manages the shared calendars.'),
        too_many_categories: t('refused.tooManyCategories', 'A workspace can have up to {max} categories. Archive one first.', { max }),
        unit_gone: t('refused.unitGone', 'This unit is no longer here. Choose another calendar.'),
        choose_category: t('refused.chooseCategory', 'Choose a category.'),
        category_gone: t('refused.categoryGone', 'This category is no longer here. Choose another one.'),
        category_archived: t('refused.categoryArchived', 'This category is archived. Choose another one.'),
        text_empty: t('refused.textEmpty', 'Write a name or a title first.'),
        text_long: t('refused.textLong', 'This is too long. Use at most {max} characters.', { max }),
        last_day_early: t('refused.lastDayEarly', 'The last day can’t be before the first day.'),
        event_long: t('refused.eventLong', 'An event lasts at most {max} days.', { max }),
        end_early: t('refused.endEarly', 'The end must be after the start.'),
        closure_whole_days: t('refused.closureWholeDays', 'A closure lasts whole days. Make it all day, or choose another category.'),
        choose_day: t('refused.chooseDay', 'Choose a date.'),
        choose_time: t('refused.chooseTime', 'Choose a time.'),
        place_long: t('refused.placeLong', 'The place is up to {max} characters.', { max }),
      };
    };
    const errorText = (error: unknown, fallback: string) => {
      if (error instanceof CalendarRequestError) {
        switch (error.status) {
          case 409:
            if (timeChanged(error)) return t('error.timeChanged', 'The time changed. Look at it again.');
            // Not every clash is about the time: a plan's step may be booked already.
            return refusals(error)[error.code ?? ''] ?? t('error.taken', 'That time was just taken. Pick another time.');
          case 403:
            return refusals(error)[error.code ?? ''] ?? t('error.forbidden', 'You can’t change this. Ask someone who manages the calendar.');
          case 404:
            return t('error.gone', 'This was removed, or isn’t in this workspace any more.');
          case 422:
            return refusedText({ error: error.serverMessage, details: error.details }, language, refusals(error), fallback);
          default:
            return fallback;
        }
      }
      return fallback;
    };
    return { weekday, weekdayShort, status, source, minutes, serviceName, label, errorText };
  }, [t, language]);
}
