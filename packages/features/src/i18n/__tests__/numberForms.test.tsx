/** #3481: one Arabic text that changes with its number. */
import { render, screen } from '@testing-library/react'

import { LanguageContext } from '../LanguageProvider'
import type { LanguageContextValue } from '../types'
import { useRichTranslation } from '../useRichTranslation'
import { interpolate, useTranslation } from '../useTranslation'

const DAYS = 'بعد {days: one يوم واحد | two يومين | few # أيام | many # يومًا | other # يوم}'

describe('number forms', () => {
  it.each([
    [0, 'بعد 0 يوم'],
    [1, 'بعد يوم واحد'],
    [2, 'بعد يومين'],
    [3, 'بعد 3 أيام'],
    [10, 'بعد 10 أيام'],
    [11, 'بعد 11 يومًا'],
    [99, 'بعد 99 يومًا'],
    [100, 'بعد 100 يوم'],
    [103, 'بعد 103 أيام'],
    ['1,011', 'بعد 1,011 يومًا'],
    [1.5, 'بعد 1.5 يوم'],
    ['many', 'بعد many يوم'],
  ])('reads %s days in Arabic', (days, words) => {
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
