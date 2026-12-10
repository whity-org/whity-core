/**
 * The shared calendars' screens, WHIT-1582 (design section 49 §9): the units
 * in tree order, the agenda's days, links that open a month or a week with one
 * calendar ticked, unit names in the reader's language, closed days marked in
 * Month and the week's headings, and what a closure says it closes.
 */

import { render, screen } from '@testing-library/react';
import { MonthView } from '@/components/calendar/month-year';
import { TimeGrid } from '@/components/calendar/time-grid';
import { ClosureLine } from '@/components/calendar/shared-agenda';
import {
  agendaDays,
  calendarsInLanguage,
  closureReach,
  eventsInLanguage,
  linkChoices,
  toSharedItems,
  unitName,
  unitsInTreeOrder,
  type SharedCalendars,
  type SharedEvent,
} from '@/lib/calendar/shared';
import { weekDays } from '@/lib/calendar/layout';

const AMMAN = 'Asia/Amman';

function event(id: number, extra: Partial<SharedEvent> = {}): SharedEvent {
  return {
    id,
    ou: null,
    category: { id: 1, names: { en: 'Exam', ar: 'امتحان' }, colour: 4, closes: false },
    titles: { en: `Event ${id}` },
    notes: {},
    start_date: '2026-12-14',
    end_date: '2026-12-14',
    all_day: true,
    start_time: null,
    end_time: null,
    time_zone: AMMAN,
    starts_at: null,
    ends_at: null,
    is_closure: false,
    may_edit: true,
    created_by_profile_id: 3,
    updated_at: '2026-11-01T10:00:00Z',
    ...extra,
  };
}

const ctx = {
  timeZone: AMMAN,
  hidden: new Set<number>(),
  search: '',
  label: (names: Record<string, string> | null | undefined) => names?.en ?? '',
  words: { workspace: 'Workspace calendar', closed: 'Closed' },
};

const closureCategory = { id: 9, names: { en: 'Holiday or closure' }, colour: 2, closes: true };

describe('units in tree order', () => {
  it('puts each unit after its parent, a level deeper, and starts again where a parent is not shown', () => {
    const units = [
      { id: 3, name: 'Computer Engineering', names: {}, parent_id: 1, may_post: true },
      { id: 4, name: 'Faculty of Medicine', names: {}, parent_id: null, may_post: false },
      { id: 1, name: 'Faculty of Engineering', names: {}, parent_id: null, may_post: true },
      { id: 2, name: 'Civil Engineering', names: {}, parent_id: 1, may_post: true },
      { id: 7, name: 'Lab', names: {}, parent_id: 99, may_post: false },
    ];
    expect(unitsInTreeOrder(units).map(({ unit, depth }) => `${depth}:${unit.name}`)).toEqual([
      '0:Faculty of Medicine',
      '0:Faculty of Engineering',
      '1:Computer Engineering',
      '1:Civil Engineering',
      '0:Lab',
    ]);
  });
});

describe('the agenda', () => {
  it('lists each event once, under its first day or the month’s first day, all-day events first and then by time', () => {
    const days = agendaDays(
      [
        event(1, { start_date: '2026-11-20', end_date: '2027-01-15' }),
        event(2, { start_date: '2026-12-10', all_day: false, start_time: '14:00', end_time: '15:00' }),
        event(3, { start_date: '2026-12-10', all_day: false, start_time: '09:00', end_time: '10:00' }),
        event(4, { start_date: '2026-12-10' }),
      ],
      '2026-12-01'
    );
    expect(days.map((d) => [d.day, d.events.map((e) => e.id)])).toEqual([
      ['2026-12-01', [1]],
      ['2026-12-10', [4, 3, 2]],
    ]);
  });

  it('says a workspace closure closes the whole workspace and a unit’s closes the units below it', () => {
    expect(closureReach({ ou: null })).toBe('workspace');
    expect(closureReach({ ou: { id: 1, name: 'Faculty of Engineering', names: {} } })).toBe('unit');
    const { rerender } = render(<ClosureLine event={{ ou: null }} />);
    expect(screen.getByTestId('shared-closure-reach')).toHaveTextContent('closes the whole workspace, every unit included');
    rerender(<ClosureLine event={{ ou: { id: 1, name: 'Faculty of Engineering', names: {} } }} />);
    expect(screen.getByTestId('shared-closure-reach')).toHaveTextContent('also closes every unit below this one');
  });
});

describe('links into the calendar', () => {
  it('opens a day by default, or the week or month asked for', () => {
    expect(linkChoices('?date=2026-12-25', [])).toEqual({ date: '2026-12-25', view: 'day' });
    expect(linkChoices('?date=2026-12-01&view=month', [])).toEqual({ date: '2026-12-01', view: 'month' });
    expect(linkChoices('?date=2026-12-01&view=week', undefined)).toEqual({ date: '2026-12-01', view: 'week' });
    expect(linkChoices('?date=2026-12-01&view=year', [])).toEqual({ date: '2026-12-01', view: 'day' });
  });

  it('ticks the calendar asked for, and leaves the other ticks alone', () => {
    expect(linkChoices('?date=2026-12-01&view=month&calendar=12', [0, 12, 4])).toEqual({ date: '2026-12-01', view: 'month', hidden_calendars: [0, 4] });
    expect(linkChoices('?date=2026-12-01&view=month&calendar=0', [0])).toEqual({ date: '2026-12-01', view: 'month', hidden_calendars: [] });
    expect(linkChoices('?date=2026-12-01&view=month&calendar=12', [4])).toEqual({ date: '2026-12-01', view: 'month' });
  });

  it('asks for nothing without a day', () => {
    expect(linkChoices('', [])).toBeNull();
    expect(linkChoices('?date=soon', [])).toBeNull();
  });
});

describe('unit names in the reader’s language', () => {
  const names = { en: 'Civil Engineering', ar: 'الهندسة المدنية' };

  it('takes the reader’s language, and the name as written when there is none', () => {
    expect(unitName({ name: 'Civil Engineering', names }, 'ar')).toBe('الهندسة المدنية');
    expect(unitName({ name: 'Civil Engineering', names }, 'en')).toBe('Civil Engineering');
    expect(unitName({ name: 'Civil Engineering', names: {} }, 'ar')).toBe('Civil Engineering');
  });

  it('names the calendars and the events’ units', () => {
    const calendars: SharedCalendars = {
      workspace: { may_post: true },
      units: [{ id: 2, name: 'Civil Engineering', names, parent_id: 1, may_post: true }],
      may_post: true,
      may_manage: false,
    };
    expect(calendarsInLanguage(calendars, 'ar').units[0].name).toBe('الهندسة المدنية');
    const [shown] = eventsInLanguage([event(1, { ou: { id: 2, name: 'Civil Engineering', names } })], 'ar');
    expect(shown.ou?.name).toBe('الهندسة المدنية');
    expect(toSharedItems([shown], ctx)[0].where).toBe('الهندسة المدنية');
  });
});

describe('closed days', () => {
  const closure = toSharedItems(
    [event(5, { start_date: '2026-12-24', end_date: '2026-12-25', is_closure: true, titles: { en: 'Independence Day holiday' }, category: closureCategory })],
    ctx
  );

  it('are shaded and locked in Month, and say so to a screen reader', () => {
    render(
      <MonthView
        anchor={{ year: 2026, month: 12, day: 1 }}
        weekStart="saturday"
        weekendDays={['friday']}
        today={{ year: 2026, month: 12, day: 10 }}
        timeZone={AMMAN}
        items={closure}
        onOpenItem={() => {}}
        onOpenDay={() => {}}
      />
    );
    const closed = screen.getAllByTestId('calendar-month-day').filter((day) => day.hasAttribute('data-closed'));
    expect(closed.map((day) => day.getAttribute('data-date'))).toEqual(['2026-12-24', '2026-12-25']);
    expect(closed[0].getAttribute('aria-label')).toContain('closed: Independence Day holiday');
    expect(screen.getAllByTestId('calendar-month-closed')).toHaveLength(2);
  });

  it('say Closed under the day in Week, not by shading alone', () => {
    render(
      <TimeGrid
        days={weekDays({ year: 2026, month: 12, day: 24 }, 'saturday')}
        items={closure}
        startHour={8}
        endHour={19}
        timeZone={AMMAN}
        weekendDays={['friday']}
        today={{ year: 2026, month: 12, day: 10 }}
        zone="GMT+3"
        selectedKey={null}
        onSelect={() => {}}
      />
    );
    expect(screen.getAllByTestId('calendar-day-closed').map((el) => el.textContent)).toEqual(['Closed', 'Closed']);
  });
});
