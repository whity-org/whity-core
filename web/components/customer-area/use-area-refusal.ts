'use client';

import { useBookingWords } from '@/components/booking/use-booking-words';
import { PublicBookingError } from '@/lib/booking/public-api';
import { refusedText } from '@/lib/refused-text';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';

type Say = (error: unknown, fallback: string) => string;

/** Why the business's pages refused a customer, in the reader's language (#3480). */
export function useAreaRefusal(): Say {
  const t = useTranslation('customer');
  const language = useLanguageCode();
  const closed = t('refused.quoteClosed', 'This quote can no longer be answered here. Load the page again to see where it stands.');
  const words: Record<string, string> = {
    confirm_email: t('refused.confirmEmail', 'Confirm your email address first, then try again.'),
    no_message: t('refused.noMessage', 'Write a message first.'),
    message_empty: t('refused.noMessage', 'Write a message first.'),
    messages_off: t('refused.messagesOff', 'This business doesn’t take messages here now.'),
    rate_limited: t('refused.tooManyTries', 'Too many tries. Wait a few minutes, then try again.'),
    leave_staff: t('refused.leaveStaff', 'You work here, so you leave from My workspaces.'),
    ...Object.fromEntries(['accepted', 'converted', 'declined', 'expired', 'cancelled', 'draft', 'waiting_approval', 'ready', 'decided', 'replaced'].map((code) => [code, closed])),
    proposal: t('refused.proposal', 'This is part of a proposal. Open the proposal to answer it.'),
  };
  return (error, fallback) => refusedText(error, language, words, fallback);
}

/** The same for moving or cancelling a booking, in the words of the public booking page. */
export function useAreaBookingRefusal(): (error: unknown, status: number, fallback: string) => string {
  const words = useBookingWords();
  const language = useLanguageCode();
  return (error, status, fallback) => {
    if (language === 'en') return refusedText(error, language, {}, fallback);
    const details = (error as { details?: { code?: unknown; max?: unknown } | null } | null | undefined)?.details;
    const code = typeof details?.code === 'string' ? details.code : null;
    const max = typeof details?.max === 'number' ? details.max : null;
    return words.errorText(new PublicBookingError(fallback, status, null, code, max), fallback);
  };
}
