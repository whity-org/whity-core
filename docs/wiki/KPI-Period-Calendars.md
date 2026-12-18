# KPI period calendars and unit scope

KPIs (design section 48 §4) are counted every week, month or quarter, for the
whole workspace or one branch. Two more choices exist since #2863 (SDK 1.223):

- **By the workspace's own periods.** A school counts by term, a company by a
  fiscal year that doesn't start in January. A *period calendar* is a named
  list of periods, each with its own first and last day, and a KPI with the
  `period` cadence is counted for each period of one calendar.
- **For a unit and everything beneath it.** A KPI can be about an
  organisational unit, such as a faculty, and is counted for it together with
  every unit beneath it (its departments, their classes). A branch KPI is
  still about that one unit only.

Week, month, quarter and branch KPIs are unchanged: the same periods, the same
request to the metric, the same answers from the API.

## Calendars

| Field | Meaning |
| --- | --- |
| `name`, `names` | The calendar's name in English and Arabic, such as Terms / الفصول. |
| `plugin` | The app that keeps it in step with its own dates, or null for one made in the settings. |
| `periods[]` | `name`, `names`, `starts_on`, `ends_on` (both included, `Y-m-d`), and `key` for an app's period. |
| `kpi_count` | KPIs counted by it, archived ones included. |

Rules:

- Periods of one calendar **never overlap**, so a day is in one period at most.
  Gaps are allowed: the summer between two terms belongs to no term.
- A workspace has at most 20 calendars and a calendar at most 500 periods.
- A calendar **stays while a KPI is counted by it**. Its periods can still
  change; numbers already counted keep their own days.
- A calendar an app keeps can only be changed by that app.

### The API

| Route | Permission | What it does |
| --- | --- | --- |
| `GET /api/kpis/calendars` | `goals:read` | Every calendar with its periods, earliest first. |
| `POST /api/kpis/calendars` | `goals:manage` | Makes a calendar: `{name, periods: [{name, starts_on, ends_on}]}`. |
| `PUT /api/kpis/calendars/{id}` | `goals:manage` | Renames it and replaces its periods. A period sent with its `id` keeps it; one left out is removed. |
| `DELETE /api/kpis/calendars/{id}` | `goals:manage` | Removes it, unless a KPI is counted by it or an app keeps it (409). |

Agents can read calendars; the writes are refused to them, as the other KPI
writes are. Making, changing and removing a calendar is in the audit log.

## Making a KPI

`POST /api/kpis` takes two more fields:

- `cadence: "period"` with `period_calendar_id`: counted for each period of that
  calendar. `GET /api/kpis/choices` lists the calendars, and each metric's
  `cadences` says whether it offers `period`.
- `ou_id`: the unit it is about, counted with every unit beneath it. Not
  together with `branch_id`. For a counted KPI the metric must say `by_ou` in
  the choices. Only people who reach the unit see the KPI, as with a branch's.

Both are fixed once the KPI is made, because its old numbers depend on them.
A KPI answers with `period_calendar` and `ou` (null when not used), and each
value of a period KPI carries `period_names`, such as "2026/27 Term 1".

## How a period KPI is counted

Each night, and on Count now, Whity asks the metric for the periods of the
calendar that have started: the one today is in, if any, and the one before;
on a day between two terms, the last two. A new KPI is counted for up to six
past periods. A number typed by a person goes to the period its date is in; a
date between two periods is refused.

## For plugins

A metric offers the period cadence by adding `Metric::PERIOD` to `cadences()`.
Nothing else changes: `from`, `to`, `fromAt`, `untilAt` and `asOf` are the
period's, and `MetricRequest::$periodId` and `$periodKey` name it.

A metric that can count a unit's tree implements `Metrics\CountsByOu` as well
as `Metric`, and returns true from `byOu()`. It then gets
`MetricRequest::$ouId` (the unit) and `$ouIds` (the unit and every unit beneath
it, walked by core inside the workspace) and counts what belongs to any of
them. `branchId` is null for such a KPI.

A plugin with its own table of terms keeps a calendar in step with it:

```php
use Whity\Sdk\Metrics\CalendarPeriod;
use Whity\Sdk\Metrics\PeriodCalendars;

\Whity\app(PeriodCalendars::class)?->for($this)->sync('terms', ['en' => 'Terms', 'ar' => 'الفصول'], [
    new CalendarPeriod('2026_27_t1', ['en' => '2026/27 Term 1', 'ar' => 'الفصل الأول 2026/27'], '2026-09-01', '2026-12-20'),
    new CalendarPeriod('2026_27_t2', ['en' => '2026/27 Term 2', 'ar' => 'الفصل الثاني 2026/27'], '2027-01-10', '2027-06-15'),
]);
```

`sync()` makes the calendar hold exactly these periods: a key already there is
changed in place (its KPIs keep their history), a new key is added, and one
left out is removed. The calendar key goes under the plugin's namespace
(`acme_school.terms`), so two plugins never share one. Call it in a request,
job or command that runs for a workspace; without one, and for overlapping
periods, it throws `Metrics\PeriodCalendarRejected`. `periods()` reads the
calendar back with ids, and `remove()` removes it unless a KPI uses it.

## On screen

The Add KPI dialog offers **Period of a calendar** once the workspace has a
calendar, with the calendar to choose, and offers each unit twice under
**About**: the unit alone (a branch) and "the unit and the units in it" when
the metric can be counted that way. The KPI list, the KPI's page and Home show
the period's own name and the unit's name.

The settings screen for making and editing calendars comes in a follow-up.
Until then calendars are made through the API above or by an app.
