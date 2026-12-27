'use client';

/**
 * Home in easy mode (docs/design/53-easy-mode.md section 4): the greeting, the
 * one thing that is next, and up to four large actions. What is next is the
 * first of: somebody waits for an answer, something within the hour, an unread
 * message, something unfinished; the person's apps add to each (SDK 1.252). The
 * filled button names what it does; with nothing waiting there is none.
 */
import { Icon } from '@whity/ui/icon';
import { ICONS, type IconName } from '@whity/ui/icon-map';
import { localizedText } from '@whity/ui/localized-text';
import { useDateDisplay } from '@whity/features/datetime';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';
import { EasyButton, EasyCard, EasyChoices, EasyLink, EasyPage, type EasyChoice } from '@/components/easy/easy-parts';
import { useShellNav } from '@/components/shell/use-shell-nav';
import { useAuth } from '@/lib/auth-context';
import { CALENDAR_READ } from '@/lib/calendar/api';
import { useCapabilitiesContext } from '@/lib/capabilities-context';
import { useEasyMessages } from '@/lib/easy-messages';
import { firstOf, sharePlaces, timeOf, useEasyPlugins, type PluginNext } from '@/lib/easy-plugins';
import { useDayLeft, useEasyDay } from '@/lib/easy-today';
import { EASY_ANSWER_PATH, useEasyWaiting } from '@/lib/easy-waiting';
import { firstWords, useCounted } from '@/lib/easy-words';
import { REVIEWS_PATH, reviewHref, useGuidedReviews, useReviewsTitle, useReviewWords } from '@/lib/guided-reviews';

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
  // Asked even when nothing else waits: a certificate to sign is on this list only (WHIT-2103).
  const applications = useGuidedReviews();
  const reviews = applications.data ?? [];
  const reviewWords = useReviewWords();
  const reviewsTitle = useReviewsTitle();
  const messages = useEasyMessages(chatHref !== undefined);
  const today = useEasyDay(calendarHref !== undefined);
  const plugins = useEasyPlugins();
  const time = useDateDisplay({ timeZone: today.data?.timeZone });
  const { left, now, line: bookingsLine } = useDayLeft(today.data);

  const { unread } = messages;
  const soon = left.find((booking) => booking.status === 'confirmed' && booking.profile_id === user?.id && Date.parse(booking.starts_at) - now <= HOUR);
  const wrote = unread.filter((conversation) => conversation.personal).at(-1);

  const theirs = (row: PluginNext): Next => ({ title: row.title, line: row.line, button: row.action, href: row.path });
  /** A plugin's row when it is older than core's, or core has none of the kind. */
  const before = (kind: PluginNext['kind'], core: string | null | undefined): PluginNext | undefined => {
    const row = firstOf(plugins.next, kind, now);
    return row && !(core && timeOf(core) <= row.at) ? row : undefined;
  };
  const first = waiting.rows[0];
  // What waits has the Inbox's order (M.43): core's urgent one first, then whichever is newest, or oldest.
  const appWaits = firstOf(plugins.next, 'waiting', now, waiting.oldestFirst);
  const waitsElsewhere = appWaits && !(first && (first.urgent || (waiting.oldestFirst ? timeOf(first.at) <= appWaits.at : timeOf(first.at) >= appWaits.at))) ? appWaits : undefined;

  const next = ((): Next | null => {
    if (waitsElsewhere) return theirs(waitsElsewhere);
    const row = first;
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
    const certificate = reviews.find((item) => item.state === 'certificate');
    if (certificate) {
      const words = reviewWords(certificate);
      return { title: words.title, line: words.line, button: words.button, href: reviewHref(certificate) };
    }
    const theirSoon = before('soon', calendarHref ? soon?.starts_at : null);
    if (theirSoon) return theirs(theirSoon);
    if (soon && calendarHref) {
      return {
        title: t('easy.next.booking', '{name} at {time}', { name: soon.customer.name ?? t('easy.customer', 'A customer'), time: time.time(soon.starts_at) ?? '' }),
        line: localizedText(soon.service_name ?? {}, language, 'en', ''),
        button: t('easy.next.seeBooking', 'See the booking'),
        href: `${calendarHref}?booking=${soon.id}`,
      };
    }
    const theirUnanswered = before('unanswered', wrote?.at);
    if (theirUnanswered) return theirs(theirUnanswered);
    if (wrote) {
      return {
        title: t('easy.next.wrote', '{name} wrote to you', { name: wrote.name }),
        line: wrote.last,
        button: t('easy.next.readMessage', 'Read the message'),
        href: wrote.href,
      };
    }
    const unfinished = firstOf(plugins.next, 'unfinished', now);
    return unfinished ? theirs(unfinished) : null;
  })();
  // What the list behind the link has, besides the one shown here.
  const more = Math.max(0, waiting.total - (waitsElsewhere ? 0 : 1));
  // Nothing says "nothing is waiting" before every list has been read.
  const reading = waiting.loading || plugins.loading || (waiting.rows.length === 0 && ((applications.loading && applications.data === null) || messages.loading || (today.loading && today.data === null)));

  // Each one only where the person's own menu has its page, or they hold its permission.
  const actions: EasyChoice[] = [];
  // WHIT-1858: only while something waits on the easy review pages, which an administrator turns on.
  if (reviews.length > 0) {
    actions.push({ key: 'reviews', icon: 'form', title: t('easy.action.reviews', 'Read applications'), line: reviewsTitle(reviews), count: reviews.length, href: REVIEWS_PATH });
  }
  if (chatHref) {
    actions.push({ key: 'messages', icon: 'comment', title: t('easy.action.messages', 'Reply to messages'), line: messages.line ?? undefined, count: unread.length, href: chatHref });
  }
  if (calendarHref) {
    actions.push({ key: 'bookings', icon: 'calendar', title: t('easy.action.bookings', 'See today’s bookings'), line: bookingsLine ?? undefined, href: calendarHref });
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

  const pluginActions = plugins.actions.map(
    (action): EasyChoice => ({
      key: action.key,
      icon: action.icon !== null && action.icon in ICONS ? (action.icon as IconName) : 'plugin',
      title: action.label,
      line: action.line ?? undefined,
      href: action.href,
    }),
  );
  const places = sharePlaces(actions, pluginActions, MOST_ACTIONS);

  return (
    <EasyPage title={greeting} wide>
      {reading ? (
        <EasyCard>
          <p role="status">{t('easy.loading', 'One moment…')}</p>
        </EasyCard>
      ) : waiting.failed && !waitsElsewhere ? (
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
      {!plugins.actionsLoading && places.length > 0 && (
        <section className="grid gap-4">
          <h2 className="text-lg font-semibold">{next || reading ? t('easy.choose', 'Or choose what to do') : t('easy.chooseOnly', 'Choose what to do')}</h2>
          <EasyChoices label={t('easy.chooseOnly', 'Choose what to do')} choices={places} pairs />
        </section>
      )}
    </EasyPage>
  );
}
