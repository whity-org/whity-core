'use client';

import Link from 'next/link';
import { Button } from '@whity/ui/button';
import { useTranslation } from '@whity/features/i18n';
import { REVIEWS_PATH, useGuidedReviews, useReviewsTitle } from '@/lib/guided-reviews';

/** Over the Inbox: the way to the easy review pages, while something waits there. The list itself has no certificates to sign. */
export function ReviewsLine() {
  const t = useTranslation('documents');
  const { data } = useGuidedReviews();
  const titleOf = useReviewsTitle();
  if (!data?.length) return null;
  return (
    <p data-slot="reviews-line" className="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-card border border-border bg-card px-4 py-3 max-sm:mt-2">
      <span className="font-medium">{titleOf(data)}</span>
      <Button asChild variant="outline" className="max-sm:h-12 max-sm:w-full">
        <Link href={REVIEWS_PATH}>{t('easyReview.list.goTo', 'Read them one by one')}</Link>
      </Button>
    </p>
  );
}
