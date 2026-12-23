# 55 · Comparing two looks

**Status: approved to build by the orchestrator on 23 December 2026, not by the owner, who asked for the test itself.** Who decided what is at the end. Off by default, for any product with two or more skins.

## In short

An operator picks the skins, the workspaces, the share of people each skin gets, and a start and an end. Each person gets one look and keeps it everywhere. They can try the other one and go back. After two weeks they get one short question. A page shows totals for each look and says plainly when there are too few people to tell. An operator can stop it at once, and only an operator makes one look the normal one.

## What is already there

| Needed | Already in Whity | What is new |
| --- | --- | --- |
| Sharing people out evenly, also in a small workspace | `GuidedRuns::pick()`, from the guided way's test on forms: blocks that each hold the exact share, so at 50/50 two groups are never more than one person apart | The same for whole people instead of one form, for more than two looks |
| Comparing people by what they were given, not by what they switched to | `form_guided_runs`: `assigned` and `shown` | The same two columns |
| Times that can't be made up by a browser | `GuidedRuns::report()` keeps no more than the server's clock allows | The same rule for each job |
| The right look on the first paint | `GET /api/v1/branding` already knows who asks, and is not stored in a cache for them | It asks which look the person has |
| One question at a quiet moment | The queue after sign-in (`after-sign-in.tsx`), at most one question each sign-in | A new question in it |
| Errors in the browser | The error list (WHIT-1765), without people | A count for each look |
| Support reports | **Nothing in Whity takes them** | Left out, and the result says so |

Usage counts (`UsageMeters`) are for each workspace and month, for invoices. They can't be split by look, so they are not used.

## Who gets which look

- Drawn once, at the person's first visit after the start, and kept with their account. So it is the same on every device and in all their workspaces.
- Drawn in blocks inside the workspace they are in at that moment, so a small workspace is split evenly too.
- Somebody new joins during the month and is drawn the same way.
- **Not in it:** customers and private people, API keys and agents, and a workspace that looks like itself: it chose its own skin, theme or main colour, or shows its own name or logo and its plan lets it. A plan that would allow it, but where nothing was set, doesn't leave a workspace out.
- **Before the start** the operator sees how many workspaces and people take part, and which are left out and why. With nobody in it, it doesn't start.
- **The same for everybody:** sign-in, public pages, emails, printed papers, and the product's name and logos. They follow the installation's skin.

A small change to skins comes with it: the colour of the menu follows the person's look. Today it always follows the installation's skin, as the menu's entries do, and those stay. The logo in the menu is the supplied one for that colour, light or dark, never recoloured.

**The first paint.** A page is drawn before the browser says who is signed in. So the browser keeps the name of the look, and nothing else, in a small cookie (`whity_look`), and the page is drawn with it. It counts only while that look is being compared, and it is removed on sign-out and at the end. The sign-in page after that is the same for everybody again.

## What people see

- In the person's menu: **Try the other look**, and then **Go back to the first look**. It works at once, as often as they like.
- After 14 days with a look, once, after a sign-in: "How easy is {the product} to use with this look?", 1 to 5, and a free line under it that says not to write names. **Not now** is an answer too, and it is never asked again.
- No banner and no other message.

## What is measured

For each look, by the look a person was given:

1. **What people keep.** Of those who tried both, which one they use at the end. This is the main measure. Beside it always stands how many never tried the other look, so nobody reads it as everybody's opinion.
2. People using it, and how many tried the other one.
3. The answers: how many of each number, how many chose "Not now", and the free lines without who or where.
4. For each named job: how many were started, how many finished, and the usual time, by the server's clock. A product names its jobs through the plugin SDK, for example writing a question, building an exam and marking a sheet. A job sends its name, start and end, never what it was about.
5. Errors in the browser, for each 100 days of use: one person on one day is one.

The answers, jobs and errors count for the look a person was given first, also after they changed it.

**Privacy.** Totals only. A group under five people is not shown, and neither is one that could be worked out from the others. The free lines follow the same rule: they show only when at least five people with that look wrote one. Nothing about students or customers is kept. The rows with people in them are deleted 30 days after the end; the totals stay.

**Honest results.** The page compares two shares with a 95% range. While the ranges overlap it says "No clear difference yet". Under 30 people for each look who tried both, it says "Too few people to tell" and names no winner. It still shows, in plain words, what people kept, their answers and the free lines, because a small product has to choose from exactly that.

## Stopping and ending

- **Stop now** gives everybody the installation's look at their next page. The results so far stay.
- At the end date new people are no longer drawn and the question stops. Everybody keeps their look until the operator chooses, so nothing changes by itself.
- **Make this the normal look** sets the installation's skin and closes the comparison. The other look is no longer offered.
- Every start, stop and choice is written in the audit log.

## How it is stored

Migration 485, three tables: `look_comparisons` (the skins, shares, workspaces, dates and state), `look_comparison_people` (person, given look, look now, first day, tries, answer) and `look_comparison_jobs` (look, job, day, time band, total). The third has no person in it. Starting one needs the operator's own permission.

## In which order

1. The tables, the drawing and the look in the branding answer, with the menu entry.
2. The question, and the jobs with their part of the SDK (1.259).
3. The operator's page: start, stop, result, choose.

## Decisions

All of them by the orchestrator on 23 December 2026, not by the owner.

| | Decision | Why |
| --- | --- | --- |
| LC.1 | At the end date everybody keeps their look until the operator chooses | Changing it back and then again would be two changes for nothing |
| LC.2 | No winner under 30 people for each look who tried both, but what they kept, their answers and the free lines still show | With fewer, one person moves the result by more than 3 points |
| LC.3 | No support reports in the result | Whity has no place that takes them. A product with its own can put the look's name in a report and count by hand |
| LC.4 | The main measure counts only people who tried both, with the number who never did beside it | The others never compared |
| LC.5 | The menu's colour follows the person's look | Else the second look has the first one's menu |
