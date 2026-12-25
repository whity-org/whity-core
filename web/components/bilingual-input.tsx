'use client';

/** The two-language name field with its own words in the reader's language (WHIT-1915). */

import { useTranslation } from '@whity/features/i18n';
import { BilingualInput as Base, type BilingualInputProps, type BilingualValue } from '@whity/ui/bilingual-input';

export type { BilingualValue };

export function BilingualInput(props: BilingualInputProps) {
  const t = useTranslation('common');
  // A caller that names its languages keeps its own words for them.
  const arabic = props.primaryLang ? props.arLabel : (props.arLabel ?? t('localizedName.arabic', 'Arabic'));
  const english = props.secondaryLang ? props.enLabel : (props.enLabel ?? t('localizedName.english', 'English'));

  return (
    <Base
      {...props}
      arLabel={arabic}
      enLabel={english}
      presentLabel={props.presentLabel ?? t('localizedName.set', 'Set')}
      emptyLabel={props.emptyLabel ?? t('localizedName.empty', 'Empty')}
    />
  );
}
