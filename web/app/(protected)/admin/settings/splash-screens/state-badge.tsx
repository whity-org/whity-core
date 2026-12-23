'use client';

import { Badge } from '@whity/ui/badge';
import { useDateDisplay } from '@whity/features/datetime';
import { useTranslation } from '@whity/features/i18n';
import type { SplashState } from './splash-shared';

export function StateBadge({ state, startsOn }: { state: SplashState; startsOn: string | null }) {
  const t = useTranslation('admin');
  const dates = useDateDisplay();
  switch (state) {
    case 'published':
      return <Badge variant="success">{t('splashes.state.published', 'Published')}</Badge>;
    case 'soon':
      return <Badge variant="info">{t('splashes.state.soon', 'Starts {day}', { day: dates.date(startsOn) ?? '' })}</Badge>;
    case 'ended':
      return <Badge variant="outline">{t('splashes.state.ended', 'Ended')}</Badge>;
    case 'draft':
      return <Badge variant="outline">{t('splashes.state.draft', 'Draft')}</Badge>;
  }
}
