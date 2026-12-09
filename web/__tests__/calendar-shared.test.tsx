/**
 * Shared calendars on the calendar screen (WHIT-1565, design section 49 §9):
 * shared events become grid items of their own kind in the category's
 * colour, with the category and calendar written beside the title; all-day
 * ones cover their dates in the grid's zone; unticked calendars and search
 * leave them out; a closure shades the days it covers.
 */

import { render, screen } from '@testing-library/react';
import { TimeGrid, itemStyle } from '@/components/calendar/time-grid';
import { CalendarPanel } from '@/components/calendar/calendar-panel';
import { categoryColour, calendarOf, sharedRange, textOf, toSharedItems, WORKSPACE_CALENDAR, type SharedEvent } from '@/lib/calendar/shared';
import { viewRange, weekDays } from '@/lib/calendar/layout';

const AMMAN = 'Asia/Amman';
const TUE = { year: 2026, month: 11, day: 17 };

function shared(id: number, extra: Partial<SharedEvent> = {}): SharedEvent {
  return {
    id,
    ou: null,
    category: { id: 1, names: { en: 'Exam', ar: 'امتحان' }, colour: 4, closes: false },
    titles: { en: 'Midterm exams', ar: 'الامتحانات النصفية' },
    notes: {},
    start_date: '2026-11-17',
    end_date: '2026-11-18',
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

describe('shared events as grid items', () => {
  it('an all-day event runs from midnight on its first day to midnight after its last, in the grid zone', () => {
    const [item] = toSharedItems([shared(1)], ctx);
    expect(item.key).toBe('shared:1');
    expect(item.kind).toBe('shared');
    expect(item.allDay).toBe(true);
    expect(new Date(item.starts_at).toISOString()).toBe('2026-11-16T21:00:00.000Z');
    expect(new Date(item.ends_at).toISOString()).toBe('2026-11-18T21:00:00.000Z');
    expect(item.title).toBe('Midterm exams');
    expect(item.who).toBe('Exam');
    expect(item.where).toBe('Workspace calendar');
    expect(item.colour).toBe('var(--chart-4)');
    expect(item.can).toEqual({ open: true, move: false, resize: false, cancel: false });
  });

  it('keeps the instants of an event with times, and names its unit', () => {
    const [item] = toSharedItems(
      [shared(2, { all_day: false, start_time: '09:00', end_time: '11:00', starts_at: '2026-11-17T06:00:00Z', ends_at: '2026-11-18T08:00:00Z', ou: { id: 12, name: 'Faculty of Engineering' } })],
      ctx
    );
    expect(item.starts_at).toBe('2026-11-17T06:00:00Z');
    expect(item.ends_at).toBe('2026-11-18T08:00:00Z');
    expect(item.where).toBe('Faculty of Engineering');
  });

  it('marks a closure, and says so beside its category', () => {
    const [item] = toSharedItems([shared(3, { is_closure: true, category: { id: 9, names: { en: 'Holiday or closure' }, colour: 2, closes: true } })], ctx);
    expect(item.kind).toBe('closure');
    expect(item.who).toBe('Closed · Holiday or closure');
  });

  it('leaves out unticked calendars and what the search does not match', () => {
    const events = [shared(1), shared(2, { ou: { id: 12, name: 'Faculty of Engineering' }, titles: { en: 'Graduation' } })];
    expect(toSharedItems(events, { ...ctx, hidden: new Set([WORKSPACE_CALENDAR]) }).map((i) => i.key)).toEqual(['shared:2']);
    expect(toSharedItems(events, { ...ctx, hidden: new Set([12]) }).map((i) => i.key)).toEqual(['shared:1']);
    expect(toSharedItems(events, { ...ctx, search: 'engineering' }).map((i) => i.key)).toEqual(['shared:2']);
    expect(calendarOf(events[1])).toBe(12);
  });

  it('asks for the range by days, the last one included', () => {
    expect(sharedRange(viewRange('week', TUE, 'sunday'))).toEqual({ from: '2026-11-15', to: '2026-11-21' });
  });

  it('takes colours 1 to 6 from the series, and only what was typed of a text', () => {
    expect(categoryColour(1)).toBe('var(--chart-1)');
    expect(categoryColour(6)).toBe('var(--chart-6)');
    expect(categoryColour(9)).toBe('var(--chart-1)');
    expect(textOf(' Eid ', '')).toEqual({ en: 'Eid' });
  });

  it('draws a timed shared event outlined, not filled like a booking', () => {
    const style = itemStyle('shared', 'var(--chart-3)');
    expect(style.background).toBe('var(--card)');
    expect(String(style.border)).toContain('var(--chart-3)');
  });
});

describe('the grid and the panel', () => {
  it('shades the days a closure covers and writes its title on the All day row', () => {
    const items = toSharedItems(
      [shared(4, { start_date: '2026-11-18', end_date: '2026-11-19', is_closure: true, titles: { en: 'National holiday' }, category: { id: 9, names: { en: 'Holiday or closure' }, colour: 2, closes: true } })],
      ctx
    );
    render(
      <TimeGrid
        days={weekDays(TUE, 'sunday')}
        items={items}
        startHour={8}
        endHour={19}
        timeZone={AMMAN}
        weekendDays={['friday', 'saturday']}
        today={TUE}
        zone="GMT+3"
        selectedKey={null}
        onSelect={() => {}}
      />
    );
    expect(screen.getByTestId('calendar-bar-item')).toHaveTextContent('National holiday');
    const closed = screen.getAllByTestId('calendar-day-heading').filter((day) => day.hasAttribute('data-closed'));
    expect(closed.map((day) => day.getAttribute('data-date'))).toEqual(['2026-11-18', '2026-11-19']);
  });

  it('lists the shared calendars as ticks, with Add a shared event for those who may post', () => {
    const onNew = jest.fn();
    render(
      <CalendarPanel
        timeZone={AMMAN}
        weekStart="sunday"
        today={TUE}
        shownFrom={TUE}
        shownTo={TUE}
        onPickDate={() => {}}
        search=""
        onSearch={() => {}}
        people={[]}
        rooms={[]}
        services={null}
        onToggle={() => {}}
        alsoShow={[]}
        onAlsoShow={() => {}}
        canBook={false}
        onNewBooking={() => {}}
        shared={{
          entries: [
            { id: WORKSPACE_CALENDAR, label: 'Workspace calendar', colour: null, shown: true },
            { id: 12, label: 'Faculty of Engineering', colour: null, shown: false },
          ],
          onToggle: () => {},
          onNew,
        }}
      />
    );
    const ticks = screen.getAllByTestId('calendar-shared-check');
    expect(ticks.map((tick) => tick.textContent)).toEqual(['Workspace calendar', 'Faculty of Engineering']);
    expect(ticks[1].querySelector('input')).not.toBeChecked();
    screen.getByTestId('calendar-new-shared').click();
    expect(onNew).toHaveBeenCalled();
  });
});
