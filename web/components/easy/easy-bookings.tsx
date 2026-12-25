'use client';

/**
 * Today's bookings (docs/design/53-easy-mode.md, job 3), at the Calendar's own
 * address: a list by time, then one booking with what a front desk does all day:
 * they came, they didn't come, call them, cancel. Came and didn't come can be
 * undone; cancelling can't, so it has a page of its own whose filled button
 * keeps the booking.
 */
import { useState } from 'react';
import { usePathname, useRouter, useSearchParams } from 'next/navigation';
import { localizedText } from '@whity/ui/localized-text';
import { useDateDisplay } from '@whity/features/datetime';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { useCalendarAccess } from '@/components/calendar/use-calendar-basics';
import { useCalendarWords } from '@/components/calendar/use-calendar-words';
import {
  EasyBack,
  EasyButton,
  EasyButtons,
  EasyCard,
  EasyChoices,
  EasyDone,
  EasyFacts,
  EasyFailed,
  EasyLoading,
  EasyNote,
  EasyPage,
  EasyProblem,
  EasyText,
  WHOLE_PAGE,
} from '@/components/easy/easy-parts';
import { useHomePath } from '@/lib/branding-context';
import { calendarApi, timeChanged, type CalendarBooking } from '@/lib/calendar/api';
import { useDayLeft, useEasyDay } from '@/lib/easy-today';
import { useCounted } from '@/lib/easy-words';

const REASON_MAX = 500;

export function EasyBookings() {
  const t = useTranslation('common');
  const counted = useCounted();
  const params = useSearchParams();
  const pathname = usePathname() ?? '/calendar';
  const home = useHomePath();
  const access = useCalendarAccess();
  const tomorrow = params.get('day') === 'tomorrow';
  const day = useEasyDay(access.canRead, tomorrow ? 1 : 0);
  const facts = useBookingFacts(day.data?.timeZone);
  const { left, line } = useDayLeft(day.data);

  if (access.loading || (day.loading && day.data === null)) return <EasyLoading />;
  if (!access.canRead) {
    return (
      <EasyPage key="none" title={t('easy.bookings.noAccess', 'You can’t see the bookings.')}>
        <p>{t('easy.bookings.noAccessHint', 'Ask someone who manages this workspace.')}</p>
        <EasyButtons>
          <EasyButton main label={t('easy.toHome', 'Go to Home')} href={home} />
        </EasyButtons>
      </EasyPage>
    );
  }
  if (day.data === null) return <EasyFailed onRetry={() => void day.refetch()} />;

  const list = tomorrow ? `${pathname}?day=tomorrow` : pathname;
  const chosen = Number(params.get('booking') ?? '') || null;
  if (chosen !== null) {
    const booking = day.data.bookings.find((one) => one.id === chosen);
    return (
      <OneBooking
        key={chosen}
        booking={booking ?? null}
        list={list}
        timeZone={day.data.timeZone}
        canChange={booking !== undefined && access.canChange(booking.profile_id)}
        onChanged={() => void day.refetchSilent()}
      />
    );
  }

  const { bookings } = day.data;
  const n = bookings.length;
  const title = tomorrow
    ? n === 0
      ? t('easy.bookings.tomorrow.none', 'No bookings tomorrow')
      : counted(n, {
          one: t('easy.bookings.tomorrow.one', '1 booking tomorrow'),
          two: t('easy.bookings.tomorrow.two', '2 bookings tomorrow'),
          few: t('easy.bookings.tomorrow.few', '{n} bookings tomorrow', { n }),
          other: t('easy.bookings.tomorrow.other', '{n} bookings tomorrow', { n }),
        })
    : n === 0
      ? t('easy.bookings.today.none', 'No bookings today')
      : counted(n, {
          one: t('easy.bookings.today.one', '1 booking today'),
          two: t('easy.bookings.today.two', '2 bookings today'),
          few: t('easy.bookings.today.few', '{n} bookings today', { n }),
          other: t('easy.bookings.today.other', '{n} bookings today', { n }),
        });
  const nextOne = tomorrow ? undefined : left[0];
  const link = (id: number) => `${pathname}?${tomorrow ? 'day=tomorrow&' : ''}booking=${id}`;

  return (
    <EasyPage key={tomorrow ? 'tomorrow' : 'today'} title={title} wide>
      {n > 0 && !tomorrow && <p>{line}</p>}
      {n > 0 && (
        <EasyChoices
          label={title}
          choices={bookings.map((booking) => ({
            key: String(booking.id),
            start: <bdi>{facts.time(booking)}</bdi>,
            title: facts.name(booking),
            line: [booking === nextOne ? t('easy.bookings.next', 'Next.') : '', facts.state(booking), facts.what(booking)].filter(Boolean).join(' '),
            href: link(booking.id),
          }))}
        />
      )}
      <EasyButtons>
        {tomorrow ? (
          <EasyButton label={t('easy.bookings.toToday', 'See today')} href={pathname} />
        ) : (
          <EasyButton label={t('easy.bookings.toTomorrow', 'See tomorrow')} href={`${pathname}?day=tomorrow`} />
        )}
        <EasyButton label={t('easy.bookings.whole', 'See the whole calendar')} href={`${pathname}?${WHOLE_PAGE}`} />
        <EasyBack href={home} />
      </EasyButtons>
    </EasyPage>
  );
}

/** A booking's facts in plain words. */
function useBookingFacts(timeZone: string | undefined) {
  const t = useTranslation('common');
  const language = useLanguageCode();
  const dates = useDateDisplay({ timeZone });
  return {
    time: (booking: CalendarBooking) => dates.time(booking.starts_at) ?? '',
    name: (booking: CalendarBooking) => booking.customer.name || t('easy.customer', 'A customer'),
    what: (booking: CalendarBooking) => [localizedText(booking.service_name ?? {}, language, 'en', ''), booking.room_name ? localizedText(booking.room_name, language, 'en', '') : ''].filter(Boolean).join(' · '),
    state: (booking: CalendarBooking): string => {
      if (booking.status === 'requested') return t('easy.bookings.asksOk', 'Needs your OK.');
      if (booking.status === 'pending_payment') return t('easy.bookings.unpaid', 'Not paid yet.');
      if (booking.attendance === 'no_show') return t('easy.bookings.noShow', 'Didn’t come.');
      if (booking.finished_at) return t('easy.bookings.finished', 'Finished.');
      if (booking.checked_in_at || booking.attendance === 'attended') return t('easy.bookings.here', 'Here.');
      return '';
    },
  };
}

type Did = 'came' | 'noShow' | 'accepted' | 'cancelled' | 'undone';

function OneBooking({ booking: found, list, timeZone, canChange, onChanged }: { booking: CalendarBooking | null; list: string; timeZone: string; canChange: boolean; onChanged: () => void }) {
  const t = useTranslation('common');
  const words = useCalendarWords();
  const router = useRouter();
  const params = useSearchParams();
  const facts = useBookingFacts(timeZone);
  // Kept as it was opened: a cancelled one leaves the list while its last page is still shown.
  const [booking, setBooking] = useState(found);
  const [did, setDid] = useState<Did | null>(null);
  const [busy, setBusy] = useState<Did | 'customer' | 'business' | null>(null);
  const [problem, setProblem] = useState<string | null>(null);
  const [reason, setReason] = useState('');
  const [now] = useState(() => Date.now());

  if (booking === null) {
    return (
      <EasyPage key="gone" title={t('easy.bookings.gone', 'This booking is not on this day any more.')}>
        <EasyButtons>
          <EasyButton main label={t('easy.bookings.toList', 'See the bookings')} href={list} />
        </EasyButtons>
      </EasyPage>
    );
  }

  const name = facts.name(booking);
  const at = facts.time(booking);
  const here = `${list}${list.includes('?') ? '&' : '?'}booking=${booking.id}`;

  const act = async (what: NonNullable<typeof busy>, result: Did, call: () => Promise<unknown>) => {
    setBusy(what);
    setProblem(null);
    try {
      await call();
      setDid(result);
      onChanged();
    } catch (error) {
      setProblem(words.errorText(error, t('easy.notSaved', 'That was not saved. Try again.')));
      if (timeChanged(error)) {
        // Show the time it has now, to say yes or no to.
        const fresh = await calendarApi.booking(booking.id).catch(() => null);
        if (fresh !== null) setBooking(fresh);
        onChanged();
      }
    } finally {
      setBusy(null);
    }
  };

  if (did !== null) {
    const title = {
      came: t('easy.bookings.didCame', '{name} is here.', { name }),
      noShow: t('easy.bookings.didNoShow', 'Saved: {name} didn’t come.', { name }),
      accepted: t('easy.bookings.didAccept', '{name} is booked for {time}.', { name, time: at }),
      cancelled: t('easy.bookings.didCancel', 'The booking of {name} is cancelled.', { name }),
      undone: t('easy.answer.undone', 'It is undone.'),
    }[did];
    const undo =
      did === 'came'
        ? () => act('undone', 'undone', () => calendarApi.checkIn(booking.id, false))
        : did === 'noShow'
          ? () => act('undone', 'undone', () => calendarApi.markAttendance(booking.id, null))
          : null;
    return (
      <EasyDone
        key={did}
        title={title}
        line={undo ? t('easy.answer.undoLine', 'Changed your mind? You can undo it.') : did === 'accepted' ? t('easy.bookings.acceptedLine', 'You can still cancel it later.') : undefined}
        undo={undo ? { onClick: () => void undo(), busy: busy === 'undone', problem } : undefined}
        next={{ label: t('easy.bookings.toList', 'See the bookings'), href: list }}
      />
    );
  }

  const request = booking.status === 'requested';
  if (canChange && params.get('step') === 'cancel') {
    const cancel = (whose: 'customer' | 'business') => () => void act(whose, 'cancelled', () => calendarApi.cancelBooking(booking.id, reason.trim(), booking.status === 'confirmed' ? whose : undefined));
    return (
      <EasyPage key="cancel" title={request ? t('easy.bookings.declineAsk', 'Say no to {name} at {time}?', { name, time: at }) : t('easy.bookings.cancelAsk', 'Cancel the booking of {name} at {time}?', { name, time: at })}>
        <EasyNote icon={booking.customer.email ? 'mail' : 'info'}>
          {booking.customer.email
            ? t('easy.bookings.cancelTold', '{name} gets an email about it. This can’t be undone.', { name })
            : t('easy.bookings.cancelNotTold', '{name} has no email here, so tell them yourself. This can’t be undone.', { name })}
        </EasyNote>
        <EasyText label={t('easy.bookings.why', 'Why?')} hint={t('easy.bookings.whyHint', 'The customer can see this. You can leave it empty.')} value={reason} onChange={setReason} maxLength={REASON_MAX} rows={2} />
        {problem && <EasyProblem>{problem}</EasyProblem>}
        <EasyButtons>
          <EasyButton main label={t('easy.bookings.keep', 'Keep the booking')} onClick={() => router.replace(here)} />
          {/* Whose cancel it is decides whether it counts for the customer (AP.5), so it is asked as two plain buttons. */}
          {booking.status === 'confirmed' ? (
            <>
              <EasyButton label={t('easy.bookings.theyCancel', 'Cancel it: the customer asked')} onClick={cancel('customer')} loading={busy === 'customer'} disabled={busy !== null} />
              <EasyButton label={t('easy.bookings.weCancel', 'Cancel it: we can’t do it')} onClick={cancel('business')} loading={busy === 'business'} disabled={busy !== null} />
            </>
          ) : (
            <EasyButton label={request ? t('easy.answer.sayNo', 'Say no') : t('easy.bookings.cancel', 'Cancel the booking')} onClick={cancel('business')} loading={busy === 'business'} />
          )}
        </EasyButtons>
      </EasyPage>
    );
  }

  const phone = booking.customer.phone?.trim();
  const confirmed = booking.status === 'confirmed';
  const arrived = Boolean(booking.checked_in_at) || booking.attendance === 'attended';
  const marked = arrived || booking.attendance === 'no_show' || Boolean(booking.finished_at);
  const started = Date.parse(booking.starts_at) <= now;
  const disabled = busy !== null;
  return (
    <EasyPage key="one" title={t('easy.next.booking', '{name} at {time}', { name, time: at })}>
      <EasyCard>
        <EasyFacts
          facts={[
            { label: t('easy.bookings.for', 'For'), value: facts.what(booking) },
            { label: t('easy.bookings.with', 'With'), value: booking.staff_name },
            { label: t('easy.bookings.phone', 'Phone'), value: phone ? <bdi dir="ltr">{phone}</bdi> : null },
            { label: t('easy.bookings.note', 'Note'), value: booking.customer.note },
            { label: t('easy.bookings.state', 'Now'), value: facts.state(booking) },
          ]}
        />
      </EasyCard>
      {problem && <EasyProblem>{problem}</EasyProblem>}
      <EasyButtons>
        {canChange && request && <EasyButton main icon="check" label={t('easy.bookings.accept', 'Yes, accept it')} onClick={() => void act('accepted', 'accepted', () => calendarApi.acceptBooking(booking.id, booking.starts_at))} loading={busy === 'accepted'} disabled={disabled} />}
        {canChange && confirmed && !marked && <EasyButton main icon="check" label={t('easy.bookings.came', 'They came')} onClick={() => void act('came', 'came', () => calendarApi.checkIn(booking.id, true))} loading={busy === 'came'} disabled={disabled} />}
        {canChange && confirmed && !marked && started && <EasyButton label={t('easy.bookings.didntCome', 'They didn’t come')} onClick={() => void act('noShow', 'noShow', () => calendarApi.markAttendance(booking.id, 'no_show'))} loading={busy === 'noShow'} disabled={disabled} />}
        {phone && <EasyButton icon="phone" label={t('easy.bookings.call', 'Call {name}', { name })} href={`tel:${phone.replace(/[^+\d]/g, '')}`} />}
        {canChange && !marked && <EasyButton label={request ? t('easy.bookings.decline', 'No, say no to it') : t('easy.bookings.cancel', 'Cancel the booking')} onClick={() => router.push(`${here}&step=cancel`)} disabled={disabled} />}
        <EasyBack href={list} />
      </EasyButtons>
    </EasyPage>
  );
}
