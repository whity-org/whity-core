# 48 · Goals, KPIs, milestones and blockers

**Status: decided by the owner on 4 December 2026 (WHIT-1509): "Accept all", every question in section 12 as recommended.** The register rows are GK.1–GK.10. Nothing here is built yet.

On 4 December 2026 the owner asked for our own progress dashboard to become a feature of Whity core, so that people "see their business goals, KPIs, Progress, performance, blockages". It should drive the decisions of teams and leaders, work with Power BI later through a paid plugin, and compute progress from the tasks in Taskaat. The owner then asked for release plans to be part of it, "since this helps us identify the top priority tasks and deadlines for tasks".

The feature answers five questions, in this order:

1. **Are we getting there?** Goals, with progress against the time that has gone.
2. **What is the business doing?** KPIs, counted by Whity where it can, and compared with a target.
3. **What must be ready, and by when?** Milestones (a release, a launch, an opening), with the deadlines counted back from them.
4. **What is stuck, and on whom?** Blockers.
5. **What should I do next?** A ranked list, with the reason beside each item.

## 1. What exists today (origin/develop, 4 December 2026)

| Part | State | Where |
| --- | --- | --- |
| Tasks and boards | Taskaat's (T.1–T.4). Whity reads and writes them and keeps no task table. | `src/Core/Taskaat`, `TasksApiHandler` |
| What a task record holds | Status and column, priority, due date, labels, assignee, checks met, the review gate, `completed_at`, `updated_at`, project, link. Lists have a cursor. | `TaskRecord` in `openapi.json` |
| Reports | Sources that return typed rows under the permission of the data's own screen. Money reports are registered. | `src/Core/Report`, section 43 §1 |
| CRM numbers | Deals by stage, forecast, win rate | `Whity\Sdk\Crm\PipelineReports` |
| Data feed | OData v4 with feed keys. Datasets: Invoices, InvoiceLines, Payments, Contacts, Branches, Accounts. | Section 43 |
| Home | Cards and widgets per person, in the person's own order (H.1–H.5) | Section 20 |
| Time log | Minutes per person and code, billable or not | Section 44 |
| Jobs and events | A scheduler, a durable event log, and channel posts about events | ADR 0013, section 47 |
| Roadmap | L7 Projects and L10 Reporting are both "To design" | Section 28 |

## 2. The gaps

| Gap | Here |
| --- | --- |
| No goal anywhere: nothing says what a company is trying to reach, or by when | §3 |
| Numbers exist only as reports for a period. Nothing keeps a value per week, so there is no trend and no target. | §4 |
| Nothing groups work under a release or a launch, so a task has only the date somebody typed | §5 |
| Nothing shows what waits for whom. Taskaat's record names no task that another one waits for. | §6, §9 |
| Progress over many tasks would mean reading every task on each page view | §7 |
| Numbers cannot reach Power BI as goals and targets | §8 |

## 3. Goals

A goal is one sentence, an owner, a period and a way to tell that it is reached. "Ten paying companies by 31 March" is a goal. "Improve sales" is not, and the form asks for what is missing.

- **Levels.** A goal belongs to the workspace, a branch or team (an organisational unit), or a person. It can support one goal above it. Two levels are enough for most companies, and nothing forces a tree.
- **Progress comes from one of four places.** The person chooses when making the goal:

| Progress from | How it is counted |
| --- | --- |
| **A KPI** | The way covered from the starting value to the target |
| **Tasks** | Finished work over all linked work. Each item counts by its importance (1, 2 or 3). A task that is closed but unverified (T.4) counts only after a person accepts it. |
| **Goals below it** | The average of them |
| **By hand** | A person types a percentage at each check-in. The goal shows "Typed by Rana on 4 Dec", so a guess never looks like a count. |

- **The verdict compares progress with time.** The share of the way covered is set against the share of the period that has gone:

| Verdict | When |
| --- | --- |
| Just started | Less than 10% of the period has gone |
| On track | Progress is at most 10 points behind the time gone |
| Behind | More than 10 points behind |
| Reached | The target is met |
| Missed | The period ended before that |

- **Check-ins.** The owner writes one or two sentences: what moved, what is in the way, and how sure they are. Weekly by default, and a goal may choose monthly. The counted verdict stays visible beside the person's own view, so neither hides the other.
- **Closing.** A goal ends as reached, missed or dropped, with a line on what was learned. It stays readable, and its numbers stop changing.
- **A goal's history is kept.** Changing a target or a date is allowed, and the page says who changed it, when, and from what.

## 4. KPIs

A KPI is a number that is watched over time: a name, a unit, whether up or down is good, an owner, how often it is counted, and targets by date.

### 4.1 Where the values come from

| Source | Example |
| --- | --- |
| **A Whity metric**, counted by a job | Invoiced this month, money received, overdue from customers, win rate, value of open deals, new customers, bookings kept, no-shows, stock value, billable share of hours, overdue tasks |
| **An app's metric** | Whatever an installed plugin declares |
| **Typed by a person** | Website visits, customer satisfaction |
| **Sent by another system** | Through the API with a service key (section 46 §3) |

A metric is a small contract, `Contribute\WorkspaceMetrics` (additive, SDK 1.x): keys, label in both languages, unit, direction, the permission that already governs the data, the cadences it supports, and `value(period, branch)`. Since SDK 1.223 the period may be one of the workspace's own (§4.3) and the scope a unit with the units beneath it. A metric runs its own query with a literal `tenant_id`, as a report source does. It returns numbers, never SQL. Core's metrics use the same contract, and are built on the queries behind the money and pipeline reports, so a KPI can never disagree with its report.

### 4.2 Rules

- **Every number says where it came from:** counted by Whity, typed by a person, or sent by a system, and when. A KPI with no value says "Not counted yet", never zero.
- **One value for each period.** Correcting a value keeps the old one in the history.
- **A period that is still running is marked as such,** and is not judged.
- **Money keeps its currency** (CU.1–CU.4). Amounts in different currencies are never added together.
- **Starter sets.** A workspace template (section 40) can bring a few KPIs for its kind of business. No targets come with them, because a target is the company's own.

### 4.3 Periods of the workspace's own, and a unit's tree (#2863)

Not every organisation runs on calendar months or on branches. Two additions, and nothing changes for the KPIs that exist:

- **Period calendars.** A workspace keeps named calendars (Terms, Fiscal years), each a list of named periods with a first and last day that never overlap. A KPI with the `period` cadence is counted for each period of one calendar, and each number is labelled with its period's name ("2026/27 Term 1"). People manage calendars in the settings; an app with its own table of terms keeps its calendar in step through the SDK (`Metrics\PeriodCalendars`), and only that app changes it. A calendar stays while a KPI is counted by it.
- **A unit and everything beneath it.** Besides the whole workspace and one branch, a KPI can be about an organisational unit together with every unit beneath it (a faculty with its departments). A metric says it can be counted that way (`Metrics\CountsByOu`). As with a branch, only people who reach the unit see the KPI, and the KPI screens show the unit's name.

## 5. Milestones, deadlines and release plans

A **milestone** is a date when something must be ready. Software teams will call it a release, a shop an opening, and a clinic an inspection. The person picks or types the word ("Release", "Launch", "Opening", "Event") and Whity uses it on the page.

It holds a name, the date, an owner, the last day for changes (three days before by default), what must be true to go ahead ("Release it only if the nightly tests are green"), and the linked work. Each linked item is **Must be in it** or **Can move to the next one**.

**A deadline is counted, not typed:**

1. A task's own due date in Taskaat always wins when it is earlier.
2. Otherwise the deadline is the milestone's last day for changes.
3. If another open item waits for this one, the deadline moves earlier by the time that item needs: none for under an hour, 1 day for about a day, 7 days for a week or more.

The page always says why: "Needed by: Outside security test", "Last day for changes", or "Its own date". A counted deadline is shown in Whity and is **not** written into Taskaat unless a person presses Use this date. A date that moves by itself would make people stop trusting dates.

**A milestone's verdict:**

| Verdict | When |
| --- | --- |
| Late | Its date has passed, or a must-have item is past its deadline |
| At risk | A must-have item is due within 7 days and has not started, waits for a person, or is blocked |
| On track | Neither, and its work has begun |
| Planned | Its work has not begun |
| Reached | A person marked it as done |

**Moving the date** shows what changes first: the items whose deadlines move, the goals that depend on it, and the milestones that would then overlap. The calendar shows milestones as all-day items (ADR 0018).

## 6. Blockers and what to do next

**Blockers** come from three places, in one list:

- **Counted:** an item that waits for an open item, an item waiting for review, an approval that waits for a person, or a must-have item past its deadline.
- **Raised by a person** on a goal, milestone or task: what is in the way, and who can clear it. That person gets it in Waiting for you (H.2).
- **Quiet work:** an item in Doing with no change for 10 days. It is shown as a question, "Still moving?", and not as a fault.

Each blocker shows who can clear it, since when, and what it frees. The list is sorted by how much it frees.

**Do these next** ranks open items that can start now. The score is (10 × importance + 5 × items it frees + urgency) ÷ the time it takes. The reason is written beside each item in words ("Frees 7 others, due in 4 days, under an hour"), and the score itself is under Show technical details. Importance and time are typed by people or suggested by an agent. They are always shown as estimates.

**Work, not people, is ranked.** The page shows what each person has open, what waits for them and what is overdue, so a leader can move work around. There is no score, ranking or league table of people (Q5).

## 7. Data and how progress is counted

| Table | Holds |
| --- | --- |
| `goals` | Title, reason, owner, branch or team, parent goal, period, progress source, state, result |
| `goal_updates` | Check-ins: the person's view, words, author. Also each change of a target or date. |
| `kpis`, `kpi_targets`, `kpi_values` | The definition; targets by date; one row for each value, with its source, its author and the row it replaces |
| `kpi_period_calendars`, `kpi_periods` | The workspace's own calendars (terms, fiscal years) and their periods, made in the settings or kept by an app (§4.3) |
| `milestones` | Name, word used, date, last day for changes, condition, owner, state |
| `goal_work_links` | A Taskaat task, section or board linked to a goal, a milestone or both; importance; must-have or not |
| `goal_blockers` | Raised blockers only: what, on which record, who can clear it, since, cleared by |
| `goal_snapshots` | One row a day for each goal and milestone: progress, items done and open, overdue, blocked, verdict |
| `taskaat_task_facts` | A read-only copy of a few fields for **linked** tasks only (below) |

All of them are kept to one workspace, with the usual literal predicate.

**The copy of task facts.** A goal over 400 tasks cannot ask Taskaat for 400 tasks each time somebody opens the page. Whity would keep, for linked tasks only: the reference, title, project, status and column, gate, assignee reference, priority, due date, `completed_at` and `updated_at`. No descriptions, comments or evidence. Nothing in Whity can edit it, it can be emptied at any time, and it fills again from Taskaat. Taskaat stays the only engine (T.3), but this does soften "Whity keeps no task table", so the owner was asked and agreed (GK.2).

**When it is counted:**
- The copy is refreshed by Taskaat's change events once they exist (§9), and every 15 minutes before that. A task opened in Whity is always read live.
- KPI values are counted each night after the workspace's day ends, and again when a person presses Count now.
- Snapshots are taken once a day. They begin on the day a goal is made. Whity does not invent a past.
- **When Taskaat is not connected or does not answer,** goals from KPIs, from other goals and by hand still work. Progress from tasks shows the last count and its date, and never drops to zero.

## 8. Power BI and other tools

**Core and free (DF.17):** the feed of section 43 gets these datasets, each with a key, `updated_at` and the usual permission rules.

| Dataset | Rows |
| --- | --- |
| `Goals` | One per goal, with its owner's name, period, target, progress and verdict |
| `GoalProgress` | One per goal and day |
| `Milestones`, `MilestoneProgress` | One per milestone; one per milestone and day |
| `Kpis`, `KpiTargets`, `KpiValues` | The definition; targets by date; one per value |
| `WorkItems` | One per linked task, from the copy in section 7 |
| `Blockers` | One per blocker, open or cleared, with the days it took |

With these, a Power BI report can put goals beside the money datasets that already exist, and needs nothing else.

**The paid plugin, later:** the certified Power BI connector that DF.17 already allows, with a ready-made report (goals, KPIs, milestones, blockers and money), and a scheduled refresh set up from Whity. It is paid because it works with an outside service. It only reads the feed, so a company that builds its own report never needs it.

Showing Power BI reports inside Whity stays "not planned" (section 43 §9).

## 9. What to ask the Taskaat team for

The feature can start without any of these, and gets better with each. The first three matter most.

| # | Request | Why Whity needs it | Until then |
| --- | --- | --- | --- |
| TK.1 | `updated_since` on `list_task_records`, deleted and moved tasks included, up to 500 records a page | To refresh many tasks without reading all of them | Read each linked board every 15 minutes |
| TK.2 | Dependencies on the record: the tasks this one waits for, and those that wait for it | Blockers, counted deadlines and "frees 7 others" | A person raises the blocker in Whity |
| TK.3 | Signed change events (task created, changed, finished, accepted, sent back, deleted), in the [Standard Webhooks](https://github.com/standard-webhooks/standard-webhooks/blob/main/spec/standard-webhooks.md) form that Whity's own webhooks use | Progress that is right within seconds | TK.1 on a timer |
| TK.4 | `created_at`, `started_at` and the history of status changes with times | How long work takes and how long it waits for review | Only from the day Whity starts its snapshots |
| TK.5 | A size on a task: under an hour, about a day, about a week, more; or hours | Counted deadlines and the ranking | Whity treats it as about a day, and says so |
| TK.6 | Outside links on a task: a label and an address, with the id of the app that made them | "For goal: Ten paying companies" on the task in Taskaat, with a way back | The link is visible only in Whity |
| TK.7 | Counts for each board and section in one call: open, done, overdue, awaiting review | Fast progress over whole boards | Count from the copy |
| TK.8 | Reading several tasks by id in one call | Opening a milestone with 40 items | One call for each board |
| TK.9 | Documented limits on calls, and `Retry-After` when they are reached | So that Whity slows down instead of failing | Careful fixed pauses |

Two things need agreeing, and not building. First, Taskaat already has **milestones inside a task** (a checklist) and **phases**. Whity's milestone is a date over many tasks, so the two must not share a name on screen: Whity would show Taskaat's as "Steps". Second, if Taskaat plans releases of its own, Whity should read those and not keep a second list (Q3).

None of this has been tried on a real connected workspace yet. Connecting one is the first step of G3.

## 10. Screens, permissions and agents

**Screens.** One new item in the sidebar, **Goals**, under Work:

- **Overview:** the five answers from the top of this section, for the branch or team chosen at the top. It can be printed, and sent as a Monday summary by email or to a chat channel.
- **Goals, KPIs, Milestones, Blockers:** list and record pages as in section 21.
- **A goal's page:** progress against time, its KPI or linked work, check-ins, and what is in the way.
- **A milestone's page:** days left, verdict, must-have items with deadlines, what can move, and the condition.
- **On other pages:** a task shows the goal and milestone it serves. Home gets a Goals card (my goals, next milestone, what waits for me), and each KPI can be a stat widget (H.5).
- **Present:** the overview in large type for a meeting or a screen on the wall.

**Permissions.**

| Permission | Allows | Given to |
| --- | --- | --- |
| `goals:read` | Seeing the goals, milestones and blockers one can reach | All staff |
| `goals:write` | Making and changing goals and milestones for one's own branch or team, and personal goals | Managers |
| `goals:manage` | The same for the whole workspace, and KPI definitions and targets | Owners and admins |
| `kpis:enter` | Typing values for KPIs one owns | The KPI's owner, through `goals:read` |

- **Seeing a goal never opens data.** A KPI made from money follows `accounting:read` or `invoices:read`. A person without it sees the goal's name and verdict ("On track") but no amount and no percentage. Someone who holds the permission may choose to show the number to everyone, and that choice is in the audit log.
- **Branch reach applies** to goals, KPIs and linked work, as everywhere.
- **Personal goals** are visible to the person and their manager.

**Agents** may read what the person they act for can read. They may propose a goal, link tasks, suggest importance and time, and draft a check-in from what changed. Each is a proposal that a person accepts. An agent never types a KPI value, changes a target, moves a milestone or marks a goal as reached.

**Arabic, phones and large text:** every screen in both languages. Timelines run right to left in Arabic, while numbers and dates keep Western digits. On a phone the overview is a list, one answer at a time.

## 11. Build plan

| Milestone | Holds | Needs |
| --- | --- | --- |
| **G1 KPIs** | `WorkspaceMetrics`, the first core metrics, values, targets, the nightly count, the KPI pages, the stat widget | 1–2 migrations, one SDK minor |
| **G2 Goals** | Goals from a KPI, from goals below and by hand; check-ins; verdicts; snapshots; the overview; the Home card | 1–2 migrations |
| **G3 Work from Taskaat** | Connect a real workspace; links; the copy of task facts; progress from tasks | 1 migration; better with TK.1 and TK.3 |
| **G4 Milestones** | Milestones, counted deadlines, verdicts, the calendar, moving a date | 1 migration; better with TK.2 and TK.5 |
| **G5 Blockers and next steps** | Blockers, the ranked list, Waiting for you, the Monday summary, Present | 1 migration |
| **G6 Feed** | The datasets of section 8 | No migration |
| **G7 Agents and starter sets** | Proposals, drafted check-ins, KPI sets in workspace templates | One SDK minor |
| **Later, paid** | The Power BI connector and its ready-made report | Its own repository |

G1 and G2 need nothing from Taskaat, so they can start while that team looks at section 9. G6 can follow each stage with the datasets it makes possible.

**We use it first.** When G4 is live, the program's own dashboard (95 items, seven planned releases, 14 KPIs) moves into Whity's own workspace. Whatever the old page could show and Whity cannot is a missing feature, and is fixed before G5 closes.

**Proven end to end:** a test workspace with a fake Taskaat makes a goal from tasks, closes some, sees the progress and the deadline change, loses the connection and keeps the last count. A person without `invoices:read` reads the page, the API and the feed, and finds no amount in any of them.

## 12. Questions for the owner (all accepted as recommended, 4 December 2026)

1. **Core and free?** **Recommended: yes**, on every plan and for self-hosted installations (BM.14). Only the Power BI connector with its ready-made report is paid.
2. **May Whity keep a small read-only copy of linked tasks?** **Recommended: yes**, with the fields and limits in section 7. Without it, progress over many tasks is too slow to show. Taskaat stays the only place where tasks live and change.
3. **Where do milestones and releases live?** **Recommended: in Whity**, because they join goals, money and people as well as tasks. If Taskaat says it is building releases, we read theirs.
4. **Counted deadlines: show them, or write them into Taskaat?** **Recommended: show them**, and write one only when a person presses Use this date.
5. **Performance: teams or people?** **Recommended: goals, teams and work, with no score or ranking of people.** A person sees their own numbers, and a manager sees the workload. Scoring staff needs a legal check in each country, and people start to close easy tasks to look good. A lawyer could look at it later if customers ask.
6. **Who sees goals?** **Recommended:** all staff see the goals of the workspace and of their own branch or team. Amounts follow the permission of their own data.
7. **How often are check-ins?** **Recommended: weekly**, with monthly as a choice, and one quiet reminder.
8. **Which numbers first?** **Recommended:** invoiced, money received, overdue from customers, value of open deals, win rate, new customers, bookings kept and no-shows, and overdue tasks.
9. **May we send section 9 to the Taskaat team now?** **Recommended: yes**, with TK.1 to TK.3 marked as the ones that matter most.
10. **When?** **Recommended:** G1 and G2 after 0.2.33, beside the Connections work, and G3 and later once Taskaat has answered.

## 13. Asks for the brand team

- The overview, for a computer, a phone, Arabic and Present.
- A goal's page, with progress against time and a check-in.
- The KPI page: value, trend, target, and "Not counted yet".
- The milestone timeline and the milestone page, with deadlines and their reasons.
- The blocker list, and the words and colours for the verdicts. They must be readable without colour.
