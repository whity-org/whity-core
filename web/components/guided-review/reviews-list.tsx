'use client';

/** What waits for somebody on the easy review pages: the next one, then the others (WHIT-1858). */
import { useState } from 'react';
import { useDateDisplay } from '@whity/features/datetime';
import { useFormattingLocale, useTranslation } from '@whity/features/i18n';
import { Button } from '@whity/ui/button';
import { EASY_ANSWER_PATH } from '@/lib/easy-waiting';
import { EasyButton, EasyButtons, EasyCard, EasyChoices, EasyFailed, EasyLink, EasyLoading, EasyPage, WHOLE_PAGE } from '@/components/easy/easy-parts';
import { useHomePath } from '@/lib/branding-context';
import { reviewHref, useGuidedReviews, useReviewsTitle, useReviewWords, type GuidedReviewItem } from '@/lib/guided-reviews';

/** Beside the one that is next, before "Show the others". */
const SHOWN = 4;

export function ReviewsList() {
  return (
    <div data-easy-sizes="">
      <List />
    </div>
  );
}

function List() {
  const t = useTranslation('documents');
  const comma = useFormattingLocale() === 'ar' ? '، ' : ', ';
  const { date } = useDateDisplay();
  const home = useHomePath();
  const list = useGuidedReviews();
  const words = useReviewWords();
  const titleOf = useReviewsTitle();
  const [all, setAll] = useState(false);

  if (list.data === null) return list.error !== null ? <EasyFailed onRetry={() => void list.refetch()} /> : <EasyLoading />;
  const inbox = `${EASY_ANSWER_PATH}?${WHOLE_PAGE}`;
  const [next, ...rest] = list.data;
  if (next === undefined) {
    return (
      <EasyPage title={t('easyReview.list.none', 'No application is waiting for you')}>
        <EasyButtons>
          <EasyButton main label={t('easyReview.list.home', 'Go to Home')} href={home} />
          <EasyButton label={t('easyReview.list.inbox', 'See everything in the Inbox')} href={inbox} />
        </EasyButtons>
      </EasyPage>
    );
  }

  const by = (item: GuidedReviewItem) => {
    const sent = date(item.sent_at);
    return [item.applicant, sent === null ? null : t('easyReview.list.sent', 'sent {date}', { date: sent }), item.on_behalf_of && t('easyReview.list.standIn', 'instead of {name}', { name: item.on_behalf_of.name })]
      .filter(Boolean)
      .join(comma);
  };
  const first = words(next);
  const shown = all ? rest : rest.slice(0, SHOWN);
  return (
    <EasyPage title={titleOf(list.data.length)} wide>
      <EasyCard>
        <p className="text-sm font-medium text-link">{t('easyReview.list.next', 'Next for you')}</p>
        <div className="grid gap-2">
          <h2 className="text-xl leading-snug font-semibold break-words">
            <bdi>{first.title}</bdi>
          </h2>
          <p>{by(next)}</p>
          <p className="font-semibold">{first.line}</p>
        </div>
        <div className="mt-1 sm:justify-self-start">
          <EasyButton main label={first.button} href={reviewHref(next)} />
        </div>
      </EasyCard>
      {rest.length > 0 && (
        <section className="grid gap-4">
          <h2 className="text-lg font-semibold">{t('easyReview.list.others', 'Or choose another')}</h2>
          <EasyChoices
            label={t('easyReview.list.others', 'Or choose another')}
            choices={shown.map((item) => {
              const { title, line, icon } = words(item);
              return {
                key: String(item.route_id),
                icon,
                title,
                line: (
                  <>
                    <span className="block">{by(item)}</span>
                    <span className="block font-semibold">{line}</span>
                  </>
                ),
                href: reviewHref(item),
              };
            })}
          />
          {shown.length < rest.length && (
            <Button variant="outline" className="h-auto min-h-14 px-6 py-3.5 text-base whitespace-normal" onClick={() => setAll(true)}>
              {t('easyReview.list.more', 'Show the other {n}', { n: rest.length - shown.length })}
            </Button>
          )}
        </section>
      )}
      <EasyLink label={t('easyReview.list.inbox', 'See everything in the Inbox')} href={inbox} />
    </EasyPage>
  );
}
