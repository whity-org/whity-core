/**
 * The gate itself (#1068).
 *
 * `ui.hide_dates` promises a tenant that no date reaches any screen, and this
 * hook is where that promise is kept. The assertions below are deliberately
 * about the CONTRACT rather than about a rendering: a call site reads `hidden`
 * to drop a whole column or row, and reads `null` from the formatters to leave
 * a label out — so if either stopped being true, seventy call sites would each
 * silently start printing again.
 */

import { render, screen } from '@testing-library/react'
import type { ReactNode } from 'react'

import { LanguageContext } from '../../i18n/LanguageProvider'
import type { LanguageContextValue } from '../../i18n/types'
import { ArabicMonthsProvider } from '../arabic-months'
import { DateDisplayProvider } from '../date-display-context'
import { useDateDisplay } from '../useDateDisplay'

const WIRE = '2026-08-25 14:02:11'

function Probe() {
  const { hidden, date, dateTime, time, age, relative, dateColumns } = useDateDisplay()

  const columns = dateColumns<{ created_at: string }>([
    { id: 'created', header: 'Created', value: (row) => row.created_at },
  ])

  return (
    <dl>
      <dt>hidden</dt>
      <dd data-testid="hidden">{String(hidden)}</dd>
      <dt>date</dt>
      <dd data-testid="date">{date(WIRE) ?? 'NULL'}</dd>
      <dt>dateTime</dt>
      <dd data-testid="dateTime">{dateTime(WIRE) ?? 'NULL'}</dd>
      <dt>time</dt>
      <dd data-testid="time">{time(WIRE) ?? 'NULL'}</dd>
      <dt>age</dt>
      <dd data-testid="age">{age(WIRE)?.unit ?? 'NULL'}</dd>
      <dt>relative</dt>
      <dd data-testid="relative">
        {relative(WIRE, {
          seconds: (n) => `${n}s`,
          minutes: (n) => `${n}m`,
          hours: (n) => `${n}h`,
          days: (n) => `${n}d`,
        }) ?? 'NULL'}
      </dd>
      <dt>columns</dt>
      <dd data-testid="columns">{String(columns.length)}</dd>
    </dl>
  )
}

function mount(node: ReactNode) {
  return render(<>{node}</>)
}

describe('useDateDisplay', () => {
  it('formats every shape when the tenant has not hidden dates', () => {
    mount(
      <DateDisplayProvider hidden={false}>
        <Probe />
      </DateDisplayProvider>
    )

    expect(screen.getByTestId('hidden')).toHaveTextContent('false')
    expect(screen.getByTestId('date')).not.toHaveTextContent('NULL')
    expect(screen.getByTestId('dateTime')).not.toHaveTextContent('NULL')
    expect(screen.getByTestId('time')).not.toHaveTextContent('NULL')
    expect(screen.getByTestId('age')).not.toHaveTextContent('NULL')
    expect(screen.getByTestId('relative')).not.toHaveTextContent('NULL')
    expect(screen.getByTestId('columns')).toHaveTextContent('1')
  })

  it('returns null from EVERY formatter when the tenant has hidden dates', () => {
    mount(
      <DateDisplayProvider hidden>
        <Probe />
      </DateDisplayProvider>
    )

    expect(screen.getByTestId('hidden')).toHaveTextContent('true')
    // Every one of them: the one that is forgotten is the one that leaks.
    expect(screen.getByTestId('date')).toHaveTextContent('NULL')
    expect(screen.getByTestId('dateTime')).toHaveTextContent('NULL')
    expect(screen.getByTestId('time')).toHaveTextContent('NULL')
    expect(screen.getByTestId('age')).toHaveTextContent('NULL')
    // Relative phrasing is NOT a middle ground: "3m ago" is still a date.
    expect(screen.getByTestId('relative')).toHaveTextContent('NULL')
    // A table drops the whole column rather than showing em dashes under a
    // header that says "Created".
    expect(screen.getByTestId('columns')).toHaveTextContent('0')
  })

  /**
   * An unwired client — Storybook, an isolated unit test, a Vite harness that
   * has not mounted the provider — behaves EXACTLY as it did before this
   * feature existed. That is what makes the hook safe to adopt one screen at a
   * time, and it is why the context is non-throwing.
   */
  it('shows dates when no provider is mounted at all', () => {
    mount(<Probe />)

    expect(screen.getByTestId('hidden')).toHaveTextContent('false')
    expect(screen.getByTestId('dateTime')).not.toHaveTextContent('NULL')
  })

  /*
   * WHIT-1536: the workspace's zone travels in the provider, so contact, deal
   * and proposal times read 16:00 for a 13:00 UTC booking in Amman whatever
   * the laptop says. A caller naming another zone still wins.
   */
  it('reads times in the workspace zone from the provider, unless the caller names one', () => {
    function Zoned({ zone }: { zone?: string }) {
      const { time } = useDateDisplay(zone !== undefined ? { timeZone: zone } : {})
      return <span data-testid={`zoned-${zone ?? 'default'}`}>{time('2026-12-06T13:00:00Z') ?? 'NULL'}</span>
    }
    mount(
      <DateDisplayProvider hidden={false} timeZone="Asia/Amman">
        <Zoned />
        <Zoned zone="UTC" />
      </DateDisplayProvider>
    )

    expect(screen.getByTestId('zoned-default')).toHaveTextContent('16:00')
    expect(screen.getByTestId('zoned-UTC')).toHaveTextContent('13:00')
  })

  /* WHIT-1837: the month names are the workspace's, and a nested provider keeps them. */
  it('writes Arabic months by the workspace’s country, and yanayir when it isn’t known', () => {
    const arabic = { currentLanguage: 'ar' } as LanguageContextValue
    function Day({ id }: { id: string }) {
      const { date } = useDateDisplay()
      return <span data-testid={id}>{date('2026-12-06')}</span>
    }
    mount(
      <LanguageContext.Provider value={arabic}>
        <Day id="unknown" />
        <ArabicMonthsProvider months="levant">
          <Day id="levant" />
          <DateDisplayProvider hidden={false}>
            <ArabicMonthsProvider>
              <Day id="nested" />
            </ArabicMonthsProvider>
          </DateDisplayProvider>
          <ArabicMonthsProvider months="gregorian">
            <Day id="other" />
          </ArabicMonthsProvider>
        </ArabicMonthsProvider>
      </LanguageContext.Provider>
    )

    expect(screen.getByTestId('unknown')).toHaveTextContent('6 ديسمبر 2026')
    expect(screen.getByTestId('levant')).toHaveTextContent('6 كانون الأول 2026')
    expect(screen.getByTestId('nested')).toHaveTextContent('6 كانون الأول 2026')
    expect(screen.getByTestId('other')).toHaveTextContent('6 ديسمبر 2026')
  })
})
