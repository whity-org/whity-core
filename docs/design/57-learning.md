# 57 · Learning

**Status: reviewed 25 December 2026 (WHIT-1661); building on its own branch.** The review's eight changes are in. Migrations 497 to 501 and the routes are read again before they merge. The owner agreed the direction on 19 December 2026: a learning engine in core, free, where a workspace's customers learn from the workspace's own questions. This section is the first slice, **L1: practice from a question bank**. It stores new personal data about learners, so sections 4 to 7 say who reads it, how long it is kept, what an export takes and what a deletion removes. They are read before the first migration.

Working numbers for L1: migrations 495 to 502 (renumbered at the end), SDK 1.280.

## 1. In short

- **A workspace can teach.** Staff write courses, questions, topics and skills, review them and publish them.
- **Its customers practise.** A customer enrolled in a course builds a test from topics, answers it in tutor mode (the answer and why after each question) or timed mode (all at the end), sees why each choice is right or wrong, flags questions, crosses out choices, keeps private notes, and sees results by topic. This works in the customer area and in the phone app (`whity_learning`).
- **Off until turned on.** Nothing in this section exists for a workspace until an administrator turns learning on (section 7).
- **Nothing is graded by AI.** Marking is fixed rules on the server. AI may later draft questions, which a person approves (L4).
- **No leaderboard.** A learner sees only their own results.

Later slices, not here: lessons and mastery (L2), review cards stored on the server and offline packs (L2), a learner web outside the customer area (L3), AI drafting (L4), a percentile shown only to the learner (L5), guardians (L6). In L1 review cards and the daily streak live only on the learner's phone.

## 2. What exists (origin/develop at c42ac5806)

- The **customer area** (section 41): customer routes, `CustomerCall`, customer permissions and `CustomerIsolationTestCase`.
- **Contacts** are the customers; a learner is a contact with an enrolment.
- **LocalizedText** for text in more than one language.
- **Workspace export** (`WorkspaceExporter`) takes every workspace table and leaves out private ones by name, counting them in the export's notes.
- **A person's own export** (`/api/me/export`, `CustomerExport`).
- **Agent proposals**: a write by an agent waits for a person.
- `plugins/MyCourses` is an example plugin only. There is no learning engine.

## 3. What is stored

Every table has `tenant_id` (indexed first in every index), `created_at` and `updated_at`. Text a learner reads is LocalizedText.

### Content (the workspace's)

| Table | What |
| --- | --- |
| `learn_courses` | handle (unique in the workspace), title, summary, languages, status (draft, published, archived), settings (seconds per question, largest test) |
| `learn_facets`, `learn_facet_values` | ways to group questions (for example subject and system) and their values |
| `learn_skills` | what a question practises |
| `learn_stimuli` | a shared case that several questions use |
| `learn_items` | a question: stable `uid` for imports, type, status (draft, in review, approved, published, retired), current version, where it came from |
| `learn_item_versions` | every version of a question: stem, choices each with an optional reason, answer key, explanation, key point, references, difficulty, who wrote and who approved it. **Never changed once approved**; an edit makes a new draft |
| `learn_item_skills`, `learn_item_facet_values` | links |

L1 question types: one answer, several answers, true or false, a number with a tolerance. Others are refused at publishing.

### About learners (personal data)

| Table | What | Written by |
| --- | --- | --- |
| `learn_enrolments` | which contact is in which course, an optional group, from and until | staff, or a plugin through the SDK |
| `learn_teachers` | which member of staff teaches which course, and optionally only one group of it | staff with `learn_enrolments:manage`, or a plugin |
| `learn_sessions` | one test: mode, filters, questions, time used, state | the learner |
| `learn_responses` | one answer: the answer, right or wrong (marked on the server), seconds, whether it was changed, when. **Insert only** | the learner |
| `learn_item_state` | per learner and question: seen, last right or wrong, flagged, crossed-out choices | the learner |
| `learn_notes` | the learner's own note on a question | the learner |

Nothing else about a learner is stored: no device, no place, no score across workspaces.

## 4. Who reads what

| Who | Content | A learner's results | Answers one by one | Notes |
| --- | --- | --- | --- | --- |
| **The learner** | published questions of their courses | their own | their own | their own |
| **A teacher** (a role with `learn_results:read`, and a row in `learn_teachers`) | the courses they teach | of the courses and groups they teach, by name; another course's answer 404 | yes, for those learners | **never** |
| **An administrator** (`learn_results:read_all`) | all | all, by name | yes | **never** |
| **An AI app, agent, API key or service account** | read with `learn_items:read` | **by code, not name**, unless the workspace turns names on | no | **never** |
| **A plugin** | through the SDK, its workspace only | totals only, and none for a group of fewer than 5 learners | no | never |
| **Other learners** | — | nothing, not even a rank | — | — |

- **Codes instead of names.** For AI apps and the like, results name each learner by a code such as `L-7F3KQ9MA` (eight letters, so codes in a large course don't clash; a rare clash in one answer gets a longer code): the same code for the same learner in the same course, a different code in another course, made from a keyed hash so it can't be reversed. A workspace setting, off by default, lets them see names; changing it is written to the audit log. Totals for a group of fewer than 5 learners are not given to AI apps or plugins at all, by code or otherwise: nothing is shown unless every group in the answer has at least 5, and a topic or skill answered by fewer than 5 learners is left out.
- **Codes stay codes.** Rows for AI apps and plugins without names carry no contact id and no group, and come in the order of the codes, so neither a customer list nor moving one learner to another group shows which code is whose. Enrolling or ending an enrolment by an AI app waits for a person's yes. **Known limit:** a machine allowed to enrol could still enrol one person alone in a new course and read that course's totals; the five-learner rule hides them, but a course that grows from four to five learners by one known enrolment tells it that learner's results. Only people should be given `learn_enrolments:manage` together with results.
- **Only a person changes these.** The setting for names and the keeping time (section 5) are changed by a signed-in person in Settings, never by an AI app, agent, API key or service account. The routes refuse those callers. The same for adding or removing a teacher, since a teacher reads learners' results, and for approving, publishing and forgetting.
- **Notes are private.** No staff screen, route, export of the workspace, data feed or AI tool reads them. Search doesn't find them.
- **Results are not marks.** Practice results never feed outcomes or marks elsewhere in Whity.
- **The audit log** records turning learning on or off, enrolments, publishing and retiring questions, changing who sees names, and every deletion of a learner's data. Never an answer or a note.

## 5. How long it is kept

| What | Kept |
| --- | --- |
| Content | until the workspace deletes it; a retired question keeps its versions while answers point at them |
| Sessions, answers, question states | while the learner is enrolled, then **24 months** after the enrolment ends; then deleted |
| Notes | until the learner deletes them, or with the answers above |

- A **nightly job** deletes what has passed its time. A week before, it counts what would go and writes the numbers and the day to the audit log, naming nobody; the deletion writes its own numbers too, as in section 51. If the audit log can't be written, nothing is deleted that night.
- **It runs whether learning is on or off**, for the workspace and for the installation: data that has passed its time is deleted on time either way.
- Administrators can set the 24 months to anything from 3 to 60. Before somebody saves a shorter time, the page says how many learners' answers it would delete a week later.
- Copies stay in backups until the backups run out.
- **What ends an enrolment by itself.** An enrolment nobody ends, with no answer, test, note or flag for the keeping time, ends on its own, dated its last use, and is then cleared like any other. A dry run of the nightly job counts these too.
- **The job checks again before deleting.** Each enrolment is checked once more, locked, inside the deletion's own transaction: someone enrolled again in the meantime keeps everything.
- **Devices are told.** What the nightly job clears is written to the sync feed with the reason `expired`, as forgetting writes `forgotten`, so the learner's phone drops its copy.
- **Answers left after a deleted account** get new random ids, so the person's phone no longer knows them, and go after the keeping time.

## 6. Export and deletion

- **The workspace's export** takes the content and the enrolments, sessions, answers and question states. It **leaves out notes**, as it leaves out other private notes, and says how many in its notes.
- **The learner's own export** (`/api/me/export`) adds their courses, tests, answers, question states and notes in each workspace.
- **Forgetting one learner.** An administrator with `learn_learners:forget` can delete one learner's sessions, answers, states and notes in this workspace, after typing the learner's name. Their enrolment ends. It is written to the audit log with the numbers, not the content. A learner can delete their own notes at any time.
- **Ending an enrolment** keeps the data for the period in section 5, so a learner who comes back finds their results.
- **Deleting a contact** (an import's undo) deletes their learning data too, in the same transaction.
- **Forgetting also reaches devices.** It ends the learner's open tests, and at the next sync their phones are told to remove their copies of the course's states, notes and tests (a deletion in the sync feed), and drop answers still waiting to be sent for that course.
- **Two contacts merged into one.** Core has no merge of contacts today; when one is added, it calls learning's own step in the same transaction. Enrolments, tests and answers move to the contact that stays. Where both had a state for the same question, the newer one stays; where both had a note, the two are joined, the newer first. Teachers then see one learner. A test covers it.
- **A customer who deletes their Whity account.** On `account.deleted`, in every workspace: their notes, question states and open tests are deleted, and their answers lose the link to them, so a question's totals still count but nobody can tell whose they were. Their enrolments end. This follows core's rule for a deleted person ("Deleted person", the profile kept). A test covers it.
- **Deleting the workspace** deletes everything here, as for every workspace table.

## 7. On and off

- **Off by default.** `learning.enabled` is off for every workspace. While it is off, every route in this section answers 404, no menu shows it, no MCP tool is offered and no plugin call reaches it. This holds for staff too: a course can't be prepared before learning is turned on, so nothing about learners can be gathered in a workspace that never chose it. The switch's text says: “Turn it on to prepare courses. Students see a course only once you publish it.” (a test checks the second sentence). Three things still work while off: reading and changing these settings (to turn it on), forgetting a learner, and the nightly keeping job (section 5), so nothing is kept longer than its time.
- **Turned on** by an administrator in Settings. Customers practise through the customer area's own rule, as every core customer route does (a customer member, the area on); there is no customer permission. Turning it on adds the Teacher role (`learn_courses:manage`, `learn_items:write`, `learn_results:read`), which nobody has until it is given.
- **Turned off again**, nothing is deleted at once: learners lose access, and data still goes when its time is up. A learner enrolled in a published course gets the 404 with the reason `learning_off`, so their phone keeps the answers it is holding (sync rule 3); anybody else gets the plain 404, so nothing tells an outsider that learning exists.
- The operator can turn the engine off for the whole installation (`learning.allowed`, System settings).

## 8. Keeping workspaces apart

- **Every query carries `tenant_id` from `TenantContext`**, read, write and delete, including the nightly job, which runs one workspace at a time.
- **No shared bank.** In L1 a question belongs to one workspace. Moving questions between workspaces is only by exporting JSON and importing it: a copy, never a link.
- **An import can't reach another workspace.** It matches questions by `uid` within the course; ids in the file are ignored.
- **A learner reaches a course only through their own enrolment.** A course they aren't enrolled in, or another workspace's, answers 404, never 403, so they can't learn it exists.
- **Customer routes** read the learner from `CustomerCall`; a learner who is a customer of two workspaces sees each one's courses only inside it.
- **Draft, in-review and retired versions** never reach a learner. Answer keys reach only enrolled learners, for published questions.

### Reasons and explanations

A reason for each choice and the explanation are optional: many exam banks have neither. Two rules make up for it:

- **Whoever approves sees what is missing.** The question list counts, over the whole list and not one page, how many questions explain nothing (no explanation and no reason on any choice) and how many choices have no reason, so the screen can say "4 of 20 questions explain nothing" beside Approve. Each row says the same for its newest version.
- **A wrong answer always shows the right one**, in words ("The answer: Pancreas"), plus the reason or the explanation when there is one. Blank text never makes an empty box.

### Answer keys and exams

A practice bank gives an enrolled learner its published answer keys, so the phone can mark in tutor mode without a connection. That is right for practice and wrong for an exam:

- **The bank must not hold questions of an exam to come.** The publish and import screens say so in plain words beside the button: "Learners in this course can see these answers. Don't publish questions from an exam that is still to come."
- **Timed mode** gets no keys: `/me/courses/{id}/content?mode=timed` leaves them out, and the answers and reasons of a timed test come from `GET /me/sessions/{id}/review` only after it is submitted.
- **A timed test is practice, never an exam.** The same learner can open tutor mode and read every key, so a timed test proves nothing about what they know. Never use it for marks, certificates or admission. What it does guarantee: while it is open, an answer's reply says nothing about right or wrong and nothing counts in results; it holds only published questions of its course; an answer to a question it doesn't hold is refused; the review gives keys only for the questions answered; an answer that arrives after the review was opened is kept, marked late, and never counts. An exam needs its own questions with no tutor mode, and is not part of this section.
- **Timed-only courses.** A course can be set to timed tests only (`timed_only`, off by default; practice courses stay as they are). Then no route gives a learner a question's answer, reasons or explanation before their hand-in is recorded in core, whatever mode they ask for: content has no keys in any mode, a tutor test is refused, an answer outside a test is refused (it would be marked at once), an open test's answers say nothing about right or wrong (in the reply, the state route and the learner's own download), and the review comes only after the hand-in, with only that test's questions. Teachers see questions as before. The learning AI tools, search and print are staff-only and reach no learner. Turning it on can't take answers back from phones that already opened the course: they drop them the next time they open it, and the teacher's screen says so. *Tests: each learner route, and content asked with every mode.*
- **Core's clock times a timed test, not the phone's.** The phone sends, with a test's start, how many seconds the test had already run (`elapsed_s`), and with each answer how long it waited on the phone (`waited_s`); both are differences on the phone's own clock, so a wrong date or time zone changes nothing. A start that arrives within 2 minutes makes the test *timed by the school*: core notes when it began, caps the time used at the time that really passed, and marks an answer given more than a minute past the limit late (kept, shown to the teacher, never counted, never refused). A start that arrives later (the test began offline) can't be timed by core: the test is *timed on the phone*, nothing in it is marked late for time, and teachers see those words beside it. Staff help says plainly: an answer's own time comes from the phone (how long it waited before it was sent), only the start and the hand-in times come from the school. Each session says which (`timed_by`: `core` or `phone`); results show teachers, per learner, how many timed tests each way and how many answers came late. *Tests: a hand-in claiming more time than passed is capped; an answer that waited on the phone but was given in time is not late; one given after the limit is; a test started offline is timed on the phone and marks nothing late.*
- **Fetching a whole bank is limited** for each learner: content with keys at most 20 times an hour and 100 a day for a course, and the ETag answers 304 without counting. More answers 429 with the time to wait.
- **The SDK** works in the calling plugin's workspace only. Declaring the service is not enough: each kind of call needs a core permission an operator approved for one of the plugin's roles in that workspace (`learn_courses:read`, `learn_items:read`, `learn_items:write`, `learn_enrolments:manage`, `learn_results:read_all`).

## 9. Routes

All under `/api/v1/learn`. Every route has a schema, so it is also an MCP tool where its permission allows.

### Staff

| Route | Permission | Agents |
| --- | --- | --- |
| `GET/POST /courses`, `GET/PATCH /courses/{id}` | `learn_courses:read`, `learn_courses:manage` | read; write is a proposal |
| facets, values and skills under a course | `learn_courses:manage` | proposal |
| `GET /courses/{id}/items` with filters | `learn_items:read` | read |
| `POST /courses/{id}/items`, `PUT /items/{id}` (a new draft version) | `learn_items:write` | proposal |
| `POST /items/{id}/submit`, `approve`, `return`, `publish`, `retire` | `learn_items:write` to submit, `learn_items:approve` for the rest | proposal; an agent never approves |

**Who approves:** the person who wrote a version can't approve it, unless the workspace allows it in Settings (a workspace of one person needs that). Allowing it is written to the audit log, and each version keeps who wrote and who approved it.

| Route | Permission | Agents |
| --- | --- | --- |
| `POST /courses/{id}/items/import` (JSON, by `uid`) | `learn_items:write` | proposal |
| `GET/POST/DELETE /courses/{id}/enrolments` | `learn_enrolments:manage` | proposal |
| `GET/POST/DELETE /courses/{id}/teachers` | `learn_enrolments:manage` | proposal |
| `GET /courses/{id}/results` by group, topic and skill | `learn_results:read` for the courses one teaches, `learn_results:read_all` for every course | read, by code; none under 5 learners (section 4) |
| `POST /learners/{contact}/forget` | `learn_learners:forget` | refused |

### The learner (customer routes)

| Route | What |
| --- | --- |
| `GET /me/courses` | their courses |
| `GET /me/courses/{id}/content` | topics, skills, published questions; keys only for tutor mode; an ETag; limited (section 8) |
| `GET /me/courses/{id}/state` | their question states, notes and open tests |
| `POST /me/sessions` | a test, made or repeated by `client_uuid` |
| `PATCH /me/sessions/{id}` | time used and state, with `If-Match` |
| `POST /me/responses` | an answer by `client_uuid`: the same one twice is stored once; marked again on the server |
| `PUT /me/items/{id}/state`, `PUT /me/items/{id}/note` | flags, crossed-out choices, note, with `If-Match`; an empty note deletes it |
| `GET /me/sessions/{id}/review` | a submitted test's answers, keys and reasons |
| `GET /me/courses/{id}/results` | their own results over time |

A phone sends answers when it can; `client_uuid` makes sending twice harmless.

## 10. Sync and the SDK

- Question states, notes and tests are sync resources for the learner's own devices, filtered to the learner. Answers are not sent back down.
- SDK 1.280, `Sdk\Learning`: list courses and questions, add a draft version of a question by `uid` (never a silent change to a published one), enrol and end an enrolment; events `learn.item.published`, `learn.session.submitted`, `learn.enrolment.created`.

### Rules for the phone's sync client

Whoever builds the client must keep these; each gets a test in the client (tests to come with WHIT-1667's sync work).

1. **Waiting answers go before the submit.** Before sending "submitted" for a test, the phone sends every answer it still holds for that test, oldest first. An answer that reaches the server after the review has been opened is late and never counts. *Test: a queue with two answers and a submit sends the answers first; a submit with answers still waiting is held.*
2. **"Already submitted" is a success.** A submit whose reply was lost comes back as 409 "This test was already submitted", with the test's state. If that state is `submitted`, the phone treats it as done and moves on. *Test: a 409 whose current state is submitted ends the submit without an error.*
3. **Paused is not gone.** A 404 with the reason `learning_off`, and a timeout, a server error or no connection, keep every waiting answer; the phone says "Your answers are safe on this phone and will be sent when the course is open again." Only a refusal of the answer itself (409 for its id, 422 for its content) drops one answer. A 410 with removals follows the removal. *Test: a 404 `learning_off` keeps the queue; a 422 drops only that answer.*
4. **Kept answers have an end, and an owner.** An answer put off again and again (a 403, or a 404 that stays because the learner was removed or the course deleted) is tried more and more rarely, at least once a day. After 30 days, or when the person signs out, the phone says "These answers could not be sent", with what they were, and only then lets them go: never silently. On a shared phone, one person's waiting answers are never sent under another person's sign-in. *Test: the wait grows to a day; a 31-day-old answer is shown and stays until released; answers of two people on one phone go only under their own sign-in.*

## 11. Tests

- **Isolation** (`CustomerIsolationTestCase`): learner A gets 404 for B's test, answer, state and note, and for a course A isn't in; a learner of workspace X sees nothing of workspace Y with the same course handle.
- **Off means off**: with learning off, every route answers 404 and no MCP tool is listed.
- **Sending twice**: the same `client_uuid` stores one answer; a different body with the same id keeps the first and answers 409.
- **Marking**: the server agrees with the phone for every L1 type.
- **Versions**: an edit to a published question makes a new draft; answers keep their version.
- **Keys**: no draft, in-review or retired version reaches a learner.
- **Who reads**: notes are refused to every staff permission, the workspace export and AI apps; AI apps get codes, not names, until the setting is on.
- **Keeping**: the nightly job counts a week ahead, deletes after, and stops when the audit log can't be written.
- **Forgetting** removes one learner's data and nobody else's, ends their open tests, and puts a deletion in their sync feed.
- **Teachers** of course A get 404 for course B's results and learners.
- **Small groups**: totals for fewer than 5 learners are refused to plugins and AI apps.
- **Approving**: the writer can't approve their own version until the workspace allows it.
- **Keys**: timed content has no keys; the review comes after submitting; the hourly and daily limits answer 429.
- **Merging and deleted accounts** do what section 6 says.
- **Settings** for names and keeping refuse AI apps, agents and keys; the keeping job runs with learning off.
- **Migrations** run twice cleanly on SQLite and PostgreSQL.

## 12. Build plan

| Step | Migrations | What |
| --- | --- | --- |
| 1 | 494–496 | content tables, versions and links |
| 2 | 497–499 | learners, teachers, tests, answers, states and notes |
| 3 | 500 | the staff permissions, held by the roles that change settings |
| 4 | 501 | what devices must remove at the next sync; the settings (on and off, keeping, names for AI apps, approving one's own) need no migration |
| 5 | — | staff routes, import, review flow |
| 6 | — | learner routes, sync, results |
| 7 | — | nightly keeping job, forgetting, exports |
| 8 | — | SDK 1.280 and events |

## 13. Questions

1. **Keeping answers for 24 months after an enrolment ends**, changeable from 3 to 60. Built as the default; the owner is asked.
2. Codes instead of names for AI apps: decided, codes by default.
3. Notes never in the workspace's export: decided, by the rule for private notes.
