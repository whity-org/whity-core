'use client';

/**
 * Home in easy mode (docs/design/53-easy-mode.md section 4): the greeting, the
 * one thing that is next, and up to four large actions. What is next is the
 * first of: somebody waits for an answer, something within the hour, an unread
 * message. The filled button names what it does; with nothing waiting there is
 * none.
 */
import { useEffect, useState } from 'react';
import { Icon } from '@whity/ui/icon';
import { localizedText } from '@whity/ui/localized-text';
import { useDateDisplay } from '@whity/features/datetime';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { EasyButton, EasyCard, EasyChoices, EasyLink, EasyPage, type EasyChoice } from '@/components/easy/easy-parts';
import { useShellNav } from '@/components/shell/use-shell-nav';
import { useAuth } from '@/lib/auth-context';
import { CALENDAR_READ } from '@/lib/calendar/api';
import { useCapabilitiesContext } from '@/lib/capabilities-context';
import { useEasyMessages } from '@/lib/easy-messages';
import { isAhead, useEasyDay } from '@/lib/easy-today';
import { EASY_ANSWER_PATH, useEasyWaiting } from '@/lib/easy-waiting';
import { firstWords, useCounted } from '@/lib/easy-words';

const HOUR = 60 * 60 * 1000;
const MOST_ACTIONS = 4;

interface Next {
  title: string;
  line?: string | null;
  button: string;
  href: string;
  /** An agent's suggestion: it hasn't happened yet, so its edge is dashed. */
  suggestion?: boolean;
}

export function EasyHome({ greeting }: { greeting: string }) {
  const t = useTranslation('common');
  const language = useLanguageCode();
  const counted = useCounted();
  const { user } = useAuth();
  const { hrefOf } = useShellNav();
  const { has } = useCapabilitiesContext();

  const chatHref = hrefOf('chat');
  const calendarHref = has(CALENDAR_READ) ? hrefOf('calendar') : undefined;
  const contactsHref = hrefOf('contacts');
  const formsHref = hrefOf('member-forms') ?? hrefOf('forms-catalog');

  const waiting = useEasyWaiting(1);
  const messages = useEasyMessages(chatHref !== undefined);
  const today = useEasyDay(calendarHref !== undefined);
  const time = useDateDisplay({ timeZone: today.data?.timeZone });
  const [now, setNow] = useState(() => Date.now());
  useEffect(() => {
    const timer = setInterval(() => setNow(Date.now()), 60_000);
    return () => clearInterval(timer);
  }, []);

  const unread = messages.conversations.filter((conversation) => conversation.unread > 0);
  const bookings = today.data?.bookings.filter((booking) => booking.status === 'confirmed') ?? [];
  const ahead = bookings.filter((booking) => isAhead(booking, now));
  const soon = ahead.find((booking) => booking.profile_id === user?.id && Date.parse(booking.starts_at) - now <= HOUR);
  const wrote = unread.filter((conversation) => conversation.personal).at(-1);

  const next = ((): Next | null => {
    const row = waiting.rows[0];
    if (row?.proposal) {
      return {
        title: row.title,
        line: [t('easy.next.agentAsks', '{name} asks you first.', { name: row.who ?? t('easy.agent', 'An agent') }), row.line].filter(Boolean).join(' '),
        button: t('easy.next.seeRequest', 'See the request'),
        href: row.href,
        suggestion: true,
      };
    }
    if (row) {
      const request = row.decision !== null;
      return {
        title: request && row.who ? t('easy.next.waits', '{name} is waiting for you', { name: row.who }) : row.title,
        line: request && row.who ? row.title : row.line,
        button: request ? t('easy.next.seeRequest', 'See the request') : t('easy.next.open', 'Open it'),
        href: row.href,
      };
    }
    if (soon && calendarHref) {
      return {
        title: t('easy.next.booking', '{name} at {time}', { name: soon.customer.name ?? t('easy.customer', 'A customer'), time: time.time(soon.starts_at) ?? '' }),
        line: localizedText(soon.service_name ?? {}, language, 'en', ''),
        button: t('easy.next.seeBooking', 'See the booking'),
        href: `${calendarHref}?booking=${soon.id}`,
      };
    }
    if (wrote) {
      return {
        title: t('easy.next.wrote', '{name} wrote to you', { name: wrote.name }),
        line: wrote.last,
        button: t('easy.next.readMessage', 'Read the message'),
        href: wrote.href,
      };
    }
    return null;
  })();
  const more = Math.max(0, waiting.total - 1);
  // Nothing says "nothing is waiting" before every list has been read.
  const reading = waiting.loading || (waiting.rows.length === 0 && (messages.loading || (today.loading && today.data === null)));

  const messagesLine = (): string | undefined => {
    if (messages.loading || messages.failed) return undefined;
    if (unread.length === 0) return t('easy.action.messages.none', 'No new messages');
    return counted(unread.length, {
      one: t('easy.action.messages.one', '1 new conversation'),
      two: t('easy.action.messages.two', '2 new conversations'),
      few: t('easy.action.messages.few', '{n} new conversations', { n: unread.length }),
      other: t('easy.action.messages.other', '{n} new conversations', { n: unread.length }),
    });
  };
  const bookingsLine = (): string | undefined => {
    if (!today.data) return undefined;
    if (bookings.length === 0) return t('easy.action.bookings.none', 'None today');
    const many = counted(bookings.length, {
      one: t('easy.action.bookings.one', '1 booking'),
      two: t('easy.action.bookings.two', '2 bookings'),
      few: t('easy.action.bookings.few', '{n} bookings', { n: bookings.length }),
      other: t('easy.action.bookings.other', '{n} bookings', { n: bookings.length }),
    });
    const at = ahead[0] ? time.time(ahead[0].starts_at) : null;
    return at ? t('easy.action.bookings.next', '{bookings}, the next at {time}', { bookings: many, time: at }) : many;
  };

  // Each one only where the person's own menu has its page, or they hold its permission.
  const actions: EasyChoice[] = [];
  if (chatHref) {
    actions.push({ key: 'messages', icon: 'comment', title: t('easy.action.messages', 'Reply to messages'), line: messagesLine(), count: unread.length, href: chatHref });
  }
  if (calendarHref) {
    actions.push({ key: 'bookings', icon: 'calendar', title: t('easy.action.bookings', 'See today’s bookings'), line: bookingsLine(), href: calendarHref });
  }
  if (contactsHref) {
    actions.push({ key: 'person', icon: 'customer', title: t('easy.action.person', 'Find a person'), line: t('easy.action.personLine', 'Call or write to someone'), href: contactsHref });
  }
  if (has('invoices:write')) {
    actions.push({ key: 'invoice', icon: 'invoice', title: t('easy.action.invoice', 'Make an invoice'), line: t('easy.action.invoiceLine', 'Who, what and how much'), href: '/money/invoices/new' });
  }
  if (formsHref) {
    actions.push({ key: 'form', icon: 'form', title: t('easy.action.form', 'Fill in a form'), line: t('easy.action.formLine', 'Choose one and answer it'), href: formsHref });
  }

  return (
    <EasyPage title={greeting} wide>
      {reading ? (
        <EasyCard>
          <p role="status">{t('easy.loading', 'One moment…')}</p>
        </EasyCard>
      ) : waiting.failed ? (
        <EasyCard>
          <h2 className="text-lg font-semibold">{t('easy.next.failed', 'What waits for you did not load.')}</h2>
          <EasyButton main label={t('easy.tryAgain', 'Try again')} onClick={() => void waiting.refetch()} />
        </EasyCard>
      ) : next ? (
        <EasyCard dashed={next.suggestion}>
          <p className="text-sm font-medium text-link">{t('easy.next', 'Next for you')}</p>
          <div className="grid gap-2">
            <h2 className="flex items-start gap-3 text-xl leading-snug font-semibold">
              {next.suggestion && <Icon name="robot" size={28} className="mt-1 text-link" />}
              <span className="min-w-0 break-words">{next.title}</span>
            </h2>
            {next.line && <p className="break-words">{firstWords(next.line, 200)}</p>}
          </div>
          <div className="mt-1 sm:justify-self-start">
            <EasyButton main label={next.button} href={next.href} />
          </div>
          {more > 0 && (
            <EasyLink
              href={EASY_ANSWER_PATH}
              label={counted(more, {
                one: t('easy.more.one', '1 more thing is waiting'),
                two: t('easy.more.two', '2 more things are waiting'),
                few: t('easy.more.few', '{n} more things are waiting', { n: more }),
                other: t('easy.more.other', '{n} more things are waiting', { n: more }),
              })}
            />
          )}
        </EasyCard>
      ) : (
        <EasyCard>
          <p className="flex items-center gap-4 text-lg font-semibold">
            <span aria-hidden="true" className="grid size-12 shrink-0 place-items-center rounded-full bg-success-tint text-success-text">
              <Icon name="check" size={24} />
            </span>
            {t('easy.next.nothing', 'Nothing is waiting for you.')}
          </p>
        </EasyCard>
      )}
      {actions.length > 0 && (
        <section className="grid gap-4">
          <h2 className="text-lg font-semibold">{next || reading ? t('easy.choose', 'Or choose what to do') : t('easy.chooseOnly', 'Choose what to do')}</h2>
          <EasyChoices label={t('easy.chooseOnly', 'Choose what to do')} choices={actions.slice(0, MOST_ACTIONS)} pairs />
        </section>
      )}
    </EasyPage>
  );
}
