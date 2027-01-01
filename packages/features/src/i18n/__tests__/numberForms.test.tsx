/** #3481: one Arabic text that changes with its number. */
import { render, screen } from '@testing-library/react'

import { LanguageContext } from '../LanguageProvider'
import type { LanguageContextValue } from '../types'
import { useRichTranslation } from '../useRichTranslation'
import { interpolate, useTranslation } from '../useTranslation'
import table from './number-forms.json'

// The server picks by a rule of its own, `NumberFormsTest` reads the same table.
const DAYS = table.text

describe('number forms', () => {
  it.each(table.ar as [string | number, string][])('reads %s days in Arabic', (days, words) => {
    expect(interpolate(DAYS, { days }, 'ar')).toBe(words)
  })

  it('leaves a plain hole when nobody hands in the number, for a caller that fills it itself', () => {
    expect(interpolate(DAYS, {}, 'ar').replace('{days}', '7')).toBe('بعد 7 يوم')
    expect(interpolate(DAYS)).toBe('بعد {days} يوم')
  })

  it('leaves patterns that are not number forms alone', () => {
    for (const text of ['{SEQ:4}', '{ANSWER:question|yes=A|no=B}', '{n: some words}', '{n: one a day}']) {
      expect(interpolate(text, { n: 1, SEQ: 9 }, 'ar')).toBe(text)
    }
  })

  it("picks by the reader's language in plain and rich text", () => {
    function Words() {
      const t = useTranslation('common')
      const rt = useRichTranslation('common')
      return (
        <>
          <p data-testid="plain">{t('x', '{days} days', { days: 11 })}</p>
          <p data-testid="rich">{rt('x', '<0>{days}</0> days', { days: 2 }, [<b key="0" />])}</p>
        </>
      )
    }
    const value = { currentLanguage: 'ar', getTranslation: () => `<0>${DAYS}</0>` } as unknown as LanguageContextValue
    render(
      <LanguageContext.Provider value={value}>
        <Words />
      </LanguageContext.Provider>
    )
    expect(screen.getByTestId('plain')).toHaveTextContent('بعد 11 يومًا')
    expect(screen.getByTestId('rich')).toHaveTextContent('بعد يومين')
  })
})
