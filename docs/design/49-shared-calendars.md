# 49 · Shared calendars: workspace and unit calendars, closures, periods, working days

**Status: the owner accepted the ask on 7 December 2026 (WHIT-1565): "Accept all".** Core and free, built after the 0.2.33 cut-off, in this order: asks 1–4, then 5–7, then the rest. Public holiday data ships as data files in core, for any country. The register rows are SH.1–SH.14. Asks 1–4 are built by WHIT-1565: the model and rules (§3–§7), the API (§8, except the SDK) and the screens (§9). §10 is the plan for the later asks and is not built yet.

## 1. Why

The calendar is personal. A `calendar_events` row needs a `profile_id`, and bookings, rooms, time off and the ICS feed all centre on one person. A workspace has nowhere for the dates everyone shares:

- a university's academic calendar: terms, add and drop, exam periods, holidays;
- a company's closures, fiscal periods and all-hands meetings;
- a clinic's public holidays.

The first user is a university workspace with 124 units whose 2026/27 academic calendar is waiting to be imported. Nothing here is for one client or one country.

## 2. What exists today

| Part | State | Where |
| --- | --- | --- |
| Personal events, meetings, time off | `calendar_events`, one person each (ADR 0018) | `CalendarRepository` |
| Bookable time | Weekly hours plus time off and extra hours, per person, in their branch's zone | `Availability::openWindows`, `CalendarRepository::exceptions` |
| Opening hours | One table for the workspace, branches and listings, with closed dates | `OpeningHours`, MK.9 |
| A person's branch | `calendar_staff.unit_id`, with the branch's own zone (AP.16) | `BranchZones` |
| The unit tree | `organizational_units.parent_id`; downward reach for templates | `OuSubtree`, `OuReachResolver` |
| Week settings | `calendar.week_start`, `calendar.weekend_days` | `SettingsRegistry` |

So the parts to build on are there. What is missing is a calendar that belongs to the workspace or a unit, a way to say "closed" once, and a day count that knows about it.

## 3. One shared calendar per workspace and per unit (asks 1 and 2)

There is no calendar object to create. **The workspace has one shared calendar, and every unit has one**, because an event names where it belongs:

- no unit: the **workspace calendar**, which every member sees;
- a unit: that **unit's calendar**.

A unit's events are seen by:

1. **the people in that unit and in every unit below it** (a faculty's exam timetable shows to each of its departments);
2. **the people whose reach includes it** (`OuReachResolver`: a dean's office, standing at the faculty, sees what each department posts);
3. anyone who may manage every shared calendar (§6).

A person "is in" a unit through an active membership there, or a role granted to them at it, the same two sources of standing `OuReachResolver` uses. Nobody else sees a unit's events. A person with no unit sees only the workspace calendar.

An event has:

| Field | Rule |
| --- | --- |
| Title | English and Arabic (`LocalizedText`), up to 200 characters, one language required |
| Notes | English and Arabic, optional, up to 2,000 characters |
| Category | One of the workspace's categories (§4) |
| Dates | A first and last day, inclusive. At most 366 days long. |
| Times | All day (the default), or a start and end time on those days |
| Zone | The unit's branch zone when the unit has one (AP.16), otherwise the workspace's |

A multi-day event with times runs from the start time on the first day to the end time on the last day.

The workspace's calendar is not a person's calendar, so shared events are **not busy time** for anyone. They never block a booking, except closures (§5).

## 4. Categories with colours (ask 3)

Each workspace has its own categories. Each has English and Arabic names, a colour from the categorical series (2.7, six colours, as in CV.4), and whether its events **close** the day. Seven are there from the start, made the first time the workspace's shared calendar is opened:

| Category | Colour | Closes |
| --- | --- | --- |
| Holiday or closure | 2 (amber) | Yes |
| Term or period | 1 (main) | No |
| Exam | 4 (plum) | No |
| Deadline | 6 (graphite) | No |
| Meeting | 3 (sky) | No |
| Ceremony | 5 (green) | No |
| Registration window | 1 (main) | No |

A workspace can rename, recolour, add (at most 30 in use) and archive categories. Categories are archived, never deleted, so every event keeps its colour. Only all-day events in a closing category close a day; an event with times in it is refused. Colour is never the only signal: the category name is written beside the event, as the name is on a booking (CV.4).

## 5. Closures: one rule for closed days (ask 4)

**A closure is a shared event in a category that closes.** It must be all day. One rule then answers "is this place closed on this day?":

> A day is closed for a unit when there is a closure on that day in the workspace calendar, or in the calendar of that unit or of any unit above it.

A faculty's closure closes each of its departments; a department's closure closes only that department.

The rule is applied in three places, and nowhere else keeps its own list:

| Where | What changes |
| --- | --- |
| **Bookings** | A closed day has no free times. For a staff member the unit is their branch (`calendar_staff.unit_id`), or the workspace when they have none. It is applied where time off is applied (`CalendarRepository::exceptions`), so free times, the public booking page, moves and the "closed" answer (409 `closed`) all follow. Staff can still book on a closed day with Book anyway, as they can outside hours today. |
| **Opening hours** | The workspace's and a branch's hours show a closed day on each closure day (from yesterday to a year ahead), with the closure's title as the note. A closure wins over hours typed for that date. The hours page shows these days as coming from the calendar, so nobody types the same holiday twice. Listings follow the workspace. Hours nobody has written still mean "always open", so closures only reach hours that are set. |
| **Working days** | A working day is a day that is not a weekend day (`calendar.weekend_days`) and not closed for that unit (§7). |

Closed dates typed into opening hours stay, for a one-off ("closed for stock-taking"), but the hours page now suggests adding a closure instead, so it reaches bookings and working days too.

## 6. Who may post

| Permission | Lets a person | Goes to |
| --- | --- | --- |
| `calendar:read` (exists) | See the workspace calendar and the unit calendars they reach (§3) | Every staff role |
| `calendar:shared_manage` (new) | Post to the workspace calendar and to every unit's calendar; change categories | The roles that run the workspace (`settings:write`) |
| `calendar:unit_post` (new) | Post to the calendars of the units in their reach (their units and the units below them) | Roles holding `settings:write`, since migration 479: nobody can give a permission they don't hold, and these roles already post everywhere. An admin grants it further, for example to the dean's office role. |

So a dean's office with `calendar:unit_post` posts for its faculty and its departments and nothing else. A role granted at a unit (a resource grant) widens that person's reach to the unit, as it does for templates. An agent posts only through a person's grant and, as everywhere, proposes (AG rules).

Every change is in the audit log ("Rana added Midterm exams to the Faculty of Engineering calendar").

## 7. Working days

`WorkingDays` answers, for the workspace or a unit:

- is this date a working day;
- the date N working days after a date ("reviewed within 15 working days");
- how many working days lie between two dates.

It reads the weekend days and the closures, and nothing else, at most 3 years ahead. Approvals, due dates and SLAs use it in later stages (ask 6); in this stage it is in the API and the SDK so plugins stop keeping their own lists.

## 8. API, MCP and SDK

All under `/api/calendar/shared`, gated by the router:

| Route | Permission |
| --- | --- |
| `GET /api/calendar/shared/events?from&to&ou_id` | `calendar:read`, filtered by reach (§3) |
| `POST /api/calendar/shared/events`, `PATCH` and `DELETE /api/calendar/shared/events/{id}` | `calendar:shared_manage`, or `calendar:unit_post` for a unit in reach |
| `GET /api/calendar/shared/categories` | `calendar:read` |
| `POST`, `PATCH /api/calendar/shared/categories[/{id}]` | `calendar:shared_manage` |
| `GET /api/calendar/shared/calendars` | `calendar:read`: the calendars this person sees and may post to |
| `GET /api/calendar/shared/closed-days?from&to&ou_id` | `calendar:read` |
| `GET /api/calendar/working-days?from&to&ou_id`, `GET /api/calendar/working-days/add?from&days&ou_id` | `calendar:read` |

Each route is an MCP tool with an Arabic name. The SDK gets read-only closed days and working days in a later step, so plugins (LMS, HR, booking) stop keeping their own lists. Data-feed datasets come with ask 13.

## 9. Screens

| Where | What |
| --- | --- |
| Calendar, left panel | A **Shared calendars** group under People and Rooms: the workspace calendar first, then the units the person sees, as checkboxes in the category's colours. Choices are remembered per person (CV.2). |
| Calendar grid | Shared all-day events in the All day row and in Month as bars with the category's colour at 20% and the 4px bar at the start (CV.5); timed ones in the grid, not busy, outlined rather than filled so they never look like a booking. Closures show the closed day shaded with the closure's title. |
| Event details | Title, dates, category, which calendar, notes; Edit and Delete for those who may post. |
| Creating | The quick panel's types become Booking, Event, Time off and **Shared event** (for those who may post): calendar, category, all day or times, title in both languages. |
| Shared calendars page (calendar tabs and the gear, `/calendar/shared`) | Categories (name, colour, closes), changed by those who may manage every shared calendar, and the list of upcoming closures for everyone. |
| Hours | Closure days listed as "From the calendar" with a link to the event. |
| Agenda (WHIT-1582, on the Shared calendars page) | Every shared event day by day, a month at a time, for all calendars or one (units under their parent). An event is listed once, under its first day. Choosing one opens it; Month view and Week view open the calendar on that month with that calendar ticked (`/calendar?date=…&view=month&calendar=…`, 0 for the workspace). |
| Closures (WHIT-1582) | A closure says what it closes: the whole workspace, or its unit and every unit below it (§5). Closed days carry a lock and "Closed" in Month and Week, not only the shade. |
| Unit names (WHIT-1582) | The API gives each unit's `names` in every language it has, so units show in the reader's language without `ous:read`. |

On a phone: the drawer lists the shared calendars (CV.11); events open a sheet.

## 10. Later asks (not built in this stage)

| Ask | Plan |
| --- | --- |
| 5 Periods | A period is a shared event in a category marked "period" (academic year, semester, quarter). Reports and form windows read them; "Week N of the semester". |
| 6 Working-day maths | Approvals, due dates and SLAs count with `WorkingDays`. |
| 7 Public holidays | Data files in core, `database/holidays/{country}.json`, one set per country, generic format, community-edited by pull request. A workspace switches a set on; its dates become closures. Dates from the Hijri calendar arrive **tentative** (dashed, "not happened yet") until an admin confirms or moves them. |
| 8 Recurrence | RRULE on shared events. |
| 9 Audience | Invite a unit, role or group; optional RSVP; reminders; rooms from appointments. |
| 10 Import and export | ICS upload, ICS subscription, CSV rows (date, end, title EN/AR, category); an ICS feed per calendar, private or public. |
| 11 Views | Year and term views with periods as bands. |
| 12 Public view | Chosen calendars on the workspace's public pages, in its brand. |
| 13 Feed | Data-feed datasets for events, periods and closures. |

## 11. Not in scope

- A second calendar engine. Shared events are drawn by the same calendar (CV.12) and closures reach bookings through the same place as time off.
- Shared events as anyone's busy time, except closures.
- Moving a booking already made on a day that later becomes closed. It stays where it is, and staff decide.
