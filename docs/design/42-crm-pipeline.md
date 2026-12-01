# 42 · The sales pipeline: leads, deals, stages and the board

**Status: decided by the owner on 1 December 2026 (WHIT-1450): "Accept all (Recommended)", every question in section 14 as recommended.** The owner chose "CRM pipeline next" on 1 December 2026, right after the Money screens shipped (#2586–#2590). This section designs roadmap row L3's first part ("Sales: leads and pipeline"). The register rows are CR.1–CR.29 (section "The sales pipeline").

Business model (BM, 21 November 2026): all of this is core and free on every plan and self-hosted. What is paid is seats and volume, and the outside integrations it may use later (WhatsApp, an email mailbox sync, lead-ad connectors). Nothing in this section is a paid plugin.

The roadmap puts Studio (L1, custom record types and views) before L3 as its foundation. Studio is not built. The pipeline is built as a core module now, with its own tables, and it registers its records the way Studio will read them later (custom fields record types, tags, search sources and report sources), so Studio views can show deals without a rewrite.

## 1. What exists today (origin/develop at 7d8d710af)

- **Contacts** (`src/Core/Contacts`, table `contacts`): one flat address book. A row has `name`, `contact_person`, email, mobile, phone, tax number, payment terms, address, notes, `is_customer`, `is_supplier`, `profile_id` (the customer's own account, CA.9) and `archived_at`. There is no company record: a business is a contact whose `name` is the business and whose `contact_person` is one person in it. Tags come from the shared taxonomy (`entity_tags`, any `entity_type`). Custom fields attach by `record_type` (`custom_field_definitions`). Import runs on the one engine (`import_jobs`, IM.1). The contact page lists the customer's bookings, chats, forms and join requests through `CustomerActivity`, which reads those tables each time; nothing is stored for it.
- **Quotes** (`src/Core/Sales`, `sales_quotes`, QT.1–QT.12): a priced offer to a customer contact, with revisions, approval, a public accept page, expiry and conversion into a sales order or an invoice (`sales_quote_conversions`). They live in Operations › Sales.
- **Invoices and payments** (`acc_invoices`, `acc_payments`, AC.*), with the Money screens.
- **Calendar** bookings with `contact_id`, meetings, and the reminders, attendance and desk of section 39.
- **Tasks and boards** are Taskaat's (T.1–T.4). Whity's Tasks and Boards pages read and write Taskaat through `src/Core/Taskaat`. A Taskaat board is a view of tasks whose columns are fixed task statuses, drawn with `@whity/ui/board`; it has no dragging, and Whity keeps no task table and no link from a task to a record.
- **Notes and comments** exist only on documents (`document_comment_threads`, `document_comments`). `audit_log` and `domain_events` record changes but are not a customer timeline. There is no owner on contacts (only `created_by_profile_id`) and no general "own records only" rule; the appointments report forces the caller's own figures without `calendar:reports`, and documents use `documents:read:all`.
- **Chat and inbox** (UC.1–UC.13), **mentions** (`src/Core/Mention`), **notifications**, **routing** (route subjects), **search sources**, **report sources** (`src/Core/Report`), **agents and MCP** (proposals under Off, Ask first, Allowed).
- **The customer area** (CA.1–CA.24) shows a customer their quotes and invoices under Bills.

## 2. The gaps

The survey found these CRM gaps. This section covers the first six; the last three are later phases (section 12).

| Gap | Here |
| --- | --- |
| A pipeline: deals that move through stages, with a value and a close date | Yes (sections 4–7) |
| Leads: interest that is not a customer yet, and turning it into one | Yes (section 5) |
| An owner per deal and per lead | Yes |
| Companies (organisations) with people in them | Yes, inside contacts (section 3.3) |
| An activity timeline per deal and per contact: notes, calls, emails, meetings, stage changes | Yes (section 8) |
| Pipeline reports: value by stage, win rate, forecast | Yes (section 9) |
| Segments and campaigns | Later (section 12) |
| Finding and merging duplicate contacts | Later (section 12) |
| Sales orders, point of sale, price lists, deliveries (the rest of L3) | Not here: sales orders are inventory's IV.13; the others get their own sections |

## 3. Words

| On screen (en / ar) | Code | Meaning |
| --- | --- | --- |
| Lead / عميل محتمل | `lead` | Someone who showed interest and is not checked yet: a form, a chat, a call, a list. Not a contact until converted. |
| Convert / تحويل | `convert` | Turn a lead into a contact (and their company) and, if wanted, a deal. |
| Deal / صفقة | `deal` | One chance to sell something to a customer, with a value and a date we expect to close it. Called "opportunity" in some systems; the screens say Deal. |
| Pipeline / مسار المبيعات | `pipeline` | An ordered list of stages a deal moves through. A workspace can have several (new sales, renewals, projects). |
| Stage / مرحلة | `stage` | One step in a pipeline: New, Qualified, Proposal sent, Negotiation. |
| Won / تمت | `won` | The customer said yes. |
| Lost / لم تتم | `lost` | The customer said no or went quiet; always with a reason. |
| Owner / المسؤول | `owner` | The person responsible for the deal or lead. |
| Expected close / تاريخ الإغلاق المتوقع | `expected_close_on` | The day we think the deal will be won or lost. |
| Chance / فرصة النجاح | `probability` | How likely the deal is to be won, as a percentage. Comes from the stage unless someone sets it. |
| Forecast / التوقعات | `forecast` | Deals expected to close in a month, each counted at value × chance. |
| Activity / نشاط | `activity` | Something done or planned with a customer: a note, a call, an email, a meeting, a task. |
| Next step / الخطوة التالية | `next_activity` | The earliest planned activity on a deal. A deal with no next step is shown so. |
| Going quiet / بلا نشاط | `stale` | A deal with no activity for longer than its stage allows. |
| Company / شركة | contact `kind = company` | A business in the address book, with people who work there. |

Arabic stays plain: "صفقة" not "فرصة بيعية", "تمت / لم تتم" rather than accounting terms. The Arabic is reviewed with the rest of the strings before the first screen phase merges.

## 4. Data model

All tables are tenant-owned, carry `tenant_id`, get rows in `CrossTenantRejectionRealEngineTest`, and every query carries the tenant predicate. The prefix is `crm_`. Every foreign key is declared (the undeclared-reference guard). Amounts are minor units of the row's currency (CU.1–CU.4), as everywhere.

### 4.1 Tables

| Table | Holds | Key columns | Notes |
| --- | --- | --- | --- |
| `crm_pipelines` | Pipelines | `name` (bilingual through `LocalizedText`), `position`, `is_default`, `currency` (nullable: the default for new deals; null = the workspace's), `archived_at`, `owner_plugin` | One default per workspace. Archived when it has deals; deleted only when empty. |
| `crm_stages` | Stages of a pipeline | `pipeline_id`, `name` (bilingual), `position`, `probability_bp` (0–10000; 2500 = 25%), `stale_after_days` (nullable: no quiet marker), `archived_at` | Only open stages. Won and lost are a deal's status, not stages, so every pipeline closes the same way and reports can compare them. |
| `crm_lost_reasons` | Why deals are lost | `name` (bilingual), `position`, `archived_at` | Seeded: Price, Chose someone else, No budget, No reply, Not a fit, Other. |
| `crm_deals` | Deals | `number` (`DEAL-0042`, sequence key `crm:deal`), `title`, `pipeline_id`, `stage_id`, `status` (`open`, `won`, `lost`), `value_minor`, `currency`, `probability_bp` (nullable: null follows the stage), `expected_close_on` (DATE), `owner_profile_id`, `contact_id` (the main person or company), `company_id` (nullable: the company contact), `lead_id` (nullable: where it came from), `source` (`manual`, `lead`, `form`, `chat`, `import`, `agent`, a plugin's key), `lost_reason_id`, `lost_note`, `closed_at`, `closed_by`, `stage_entered_at`, `last_activity_at`, `next_activity_at`, `rank` (text, the order inside a column), `created_by`, `agent_id`, `on_behalf_of`, `external_ref`, `owner_plugin`, `archived_at` | `rank` is a fractional key (base-62 strings), so a drag writes one row. `last_activity_at` and `next_activity_at` are projections kept by the activity service. |
| `crm_deal_contacts` | More people on a deal | `deal_id`, `contact_id`, `role` (free text: Decision maker, Finance), `position` | The main contact is on the deal row; this holds the others. `UNIQUE (tenant_id, deal_id, contact_id)`. |
| `crm_deal_moves` | **Every stage and status change** | `deal_id`, `from_stage_id`, `to_stage_id`, `from_status`, `to_status`, `value_minor` and `currency` at the time, `moved_at`, `moved_by`, `agent_id`, `on_behalf_of` | Append-only (a trigger refuses `UPDATE` and `DELETE` on both engines, as `inv_moves`). It feeds the timeline, time in stage and stage conversion. |
| `crm_leads` | Leads | `name`, `company_name`, `email`, `mobile`, `phone`, `interest` (free text: what they asked about), `estimated_value_minor`, `currency`, `source` (as deals), `source_ref` (the form submission, conversation or import job), `status` (`new`, `contacted`, `converted`, `disqualified`), `owner_profile_id`, `disqualify_reason`, `contact_id` (once converted), `deal_id` (once converted), `converted_at`, `converted_by`, `created_by`, `agent_id`, `on_behalf_of`, `external_ref`, `owner_plugin`, `archived_at` | Kept after converting, as the record of where the customer came from. Personal data is deleted with the workspace's purge and on request like contacts. |
| `crm_activities` | Notes, calls, emails, meetings and tasks logged or planned | `kind` (`note`, `call`, `email`, `meeting`, `task`, a plugin's kind), `deal_id`, `contact_id`, `lead_id` (at least one is set; a deal's activity also names the deal's contact), `subject`, `body` (text with mentions), `outcome` (calls: `reached`, `no_answer`, `left_message`, `busy`), `direction` (calls and emails: `in`, `out`), `duration_minutes`, `occurred_at` (done) or `due_at` (planned), `done_at`, `assignee_profile_id`, `booking_id` (a calendar booking or meeting), `taskaat_task_ref` (a Taskaat task), `created_by`, `agent_id`, `on_behalf_of`, `edited_at`, `deleted_at`, `owner_plugin` | A planned activity has `due_at` and no `done_at`; marking it done sets `done_at`. Notes can be edited by their author (marked edited) and deleted (kept with `deleted_at`, shown as "Note deleted"). |

Changes to existing tables:

| Table | Change |
| --- | --- |
| `contacts` | `kind` (`person`, `company`; default `person`), `company_id` (nullable, a contact of kind company: where this person works), `job_title`, `owner_profile_id` (nullable), `website`. Existing rows stay `person`; nothing is guessed from `contact_person` (section 3.3). |
| `sales_quotes` | `deal_id` (nullable). |
| `acc_invoices` | `deal_id` (nullable; set while a draft, frozen with the rest when issued, AC rule 3.6). |

Settings (workspace settings, not tables): `crm.enabled` (on by default), `crm.own_deals_only` (section 10.1), `crm.won_on_quote_accept` (`ask`, section 6.4), `crm.stale_default_days` (14), `crm.lead_duplicate_check` (on).

### 4.2 Indexes and size

| Table | Indexes |
| --- | --- |
| `crm_deals` | `(tenant_id, pipeline_id, status, stage_id, rank)` for the board, `(tenant_id, owner_profile_id, status)`, `(tenant_id, status, expected_close_on)` for the forecast, `(tenant_id, contact_id)`, `(tenant_id, company_id)`, `UNIQUE (tenant_id, number)` |
| `crm_deal_moves` | `(tenant_id, deal_id, moved_at)`, `(tenant_id, to_status, moved_at)` for win rates |
| `crm_activities` | `(tenant_id, deal_id, occurred_at)`, `(tenant_id, contact_id, occurred_at)`, `(tenant_id, assignee_profile_id, done_at, due_at)` for "My next steps" |
| `crm_leads` | `(tenant_id, status, created_at)`, `(tenant_id, email)`, `(tenant_id, mobile)` |

A busy sales team (20 people, 2,000 open deals, 50,000 closed, 500,000 activities) is small for these indexes. The board reads one pipeline's open deals with one query and the column totals with one grouped query; it stays under 200 ms for 2,000 open deals in a load test in P2. Columns show the first 50 cards and load more on scroll; totals always count all.

### 4.3 Companies inside contacts

B2B deals need a company with several people in it: the deal is with Example Bakery, and Amro Saleh signs while Awss Haddad pays. Three ways were weighed:

1. **A separate companies table.** A second address book: invoices, quotes and bookings point at contacts, so a company could not be invoiced without also being a contact. Rejected.
2. **Keep the flat contact.** No way to see all deals and people of one business. Rejected.
3. **Contacts gain a kind (person or company) and "works at".** **Recommended (Q2).** A company is a contact like any other: it can be a customer, get quotes and invoices, and carry a tax number. A person can point at the company they work at. The company's page lists its people, deals, quotes and invoices, and its timeline includes its people's activity.

Existing contacts are all `person`; their `contact_person` stays as it is. Staff can turn a contact into a company with one action, which offers to make `contact_person` a person who works there. Import gets columns for kind and company name (matched or created). The customer area is unchanged: a person who works at a company and signs in sees their own records only (CA.9); seeing the company's records is a later question for the customer area, not this section.

## 5. Leads

### 5.1 Where leads come from

- **By hand**, on Sales › Leads with New lead.
- **Forms.** A form (section 22) gets a "When someone sends this: Create a lead" setting, with which fields are the name, email, phone, company and interest. The submission stays as it is; the lead points at it (`source_ref`).
- **Chat.** From a customer conversation (UC), **Make a lead** when the person is not a contact yet.
- **Import**, a new import kind `crm.leads` on the one engine (IM.1), undoable for 24 hours.
- **Agents** propose leads (from an email, a chat, a business card photo) under Ask first; a person accepts.
- **Plugins** through `Leads::capture()` in the SDK (a lead-ads connector, a website plugin). An outside connector is a paid integration plugin; the capture point is core.

Each new lead is checked against contacts and open leads by email and mobile (`crm.lead_duplicate_check`). A match is shown on the lead ("Looks like Amro Saleh, a customer since March"), never merged on its own.

### 5.2 Working a lead

Statuses: **New**, **Contacted** (set by hand or by logging a call or email), then **Converted** or **Not a fit** (`disqualified`, with a short reason). Leads have an owner; new leads with no owner go to the workspace's lead owner setting, or stay unassigned in the Leads list with a count on the Sales tab. Activities can be logged on a lead like on a deal.

### 5.3 Converting

**Convert** opens one dialog:
1. **The person.** Use the matched contact, or create one from the lead's name, email and phone.
2. **The company**, when the lead has a company name: use a matching company or create one; the person works there.
3. **A deal**, ticked by default: title (the interest), pipeline, first stage, value (the lead's estimate), expected close (default today + 30 days), owner (the lead's).

Converting is one transaction. The lead becomes `converted` and keeps links to what it made; its activities move with it (they keep `lead_id` and gain the new `contact_id` and `deal_id`), so the deal's timeline starts with the lead's history. `crm.lead.converted` fires after commit.

## 6. Deals

### 6.1 Pipelines and stages

Each workspace starts with one pipeline, **Sales**, with stages **New** (10%), **Qualified** (25%), **Proposal sent** (50%) and **Negotiation** (75%), plus Won and Lost as statuses (Q6). Workspace templates (section 40) can add their own pipelines and stages through the template SDK (a clinic's "Treatment enquiries", a trading company's "Tenders"). Settings › Sales › Pipelines lets people with `deals:manage` add pipelines, rename, reorder and archive stages, and set each stage's chance and going-quiet days. A stage with deals can be archived only after its deals are moved (the dialog offers to move them).

### 6.2 What a deal holds

Title, value and currency, pipeline and stage, chance (from the stage unless set), expected close, owner, the main contact and company, other people with roles, source, tags, custom fields (record type `crm.deal`), and links: quotes, invoices, tasks, appointments and files. The value is typed by a person; when the deal has quotes, the deal page shows the latest quote's total next to it with **Use this value** (never changed silently).

**Currency.** A deal's currency is the pipeline's, else the workspace's, and can be any currency (CU.1–CU.4). Until multi-currency accounting (A7) gives rates, nothing is converted: board totals and reports are shown per currency, one line per currency when a column mixes them. When A7 lands, reports add a total in the base currency at the day's rate, with no migration.

### 6.3 Moving, winning and losing

- **Moving** a deal to another stage (drag on the board, the Move button, the stage stepper on the deal page, or the keyboard) writes the deal and one `crm_deal_moves` row in one transaction, after the filter hook `crm.deal.stage_changing` (a plugin may refuse, for example "Proposal sent needs a sent quote"; the person sees the plain reason).
- **Won** asks only to confirm, with the value (editable) and the close date (today). **Lost** asks for a reason from the list and an optional note. Both set `closed_at` and `closed_by`, write a move, and fire `crm.deal.won` or `crm.deal.lost`.
- **Reopen** a won or lost deal puts it back in its last stage, with a move row; reports count it by its latest status.
- **Moving between pipelines** puts the deal in the first stage of the other pipeline unless a stage is chosen; the move row records both.
- Agents never move, win or lose a deal on their own: they propose, and a person accepts (section 10.2).

### 6.4 Quotes, invoices, tasks and appointments on a deal

- **Quotes.** **New quote** on a deal opens the quote editor (QT) with the customer and `deal_id` filled in. A quote can also be linked to a deal later from either side. When a customer accepts a quote linked to an open deal, the deal shows **Quote accepted: mark as won?** to its owner and in their Waiting for you, with Mark won and Not yet (Q4). `crm.won_on_quote_accept` can be set to `never`; it is never automatic.
- **Invoices.** An invoice made from a deal's quote (QT conversion) or from **New invoice** on the deal carries `deal_id`. The deal page lists them with their status and what is paid (from AC). A won deal's **Invoiced** and **Paid** amounts show on its header.
- **Tasks.** **Add a task** on a deal creates a Taskaat task (T.3) with a link back to the deal's page, and logs an activity of kind `task` with `taskaat_task_ref`. The deal page shows the task's status, due date and assignee from Taskaat; when Taskaat is not connected, the action says so and offers a planned activity instead. No second task engine (T.1–T.4).
- **Appointments.** **Book a meeting** opens the booking or meeting dialog (calendar) for the deal's contact; the booking is linked through an activity of kind `meeting` with `booking_id`. Upcoming ones are the deal's next step.
- **Files** use the existing attachments, shown on the deal.

### 6.5 Who owns a deal

Every deal and lead has one owner, a person in the workspace (shown as name and avatar, never an id). New deals belong to their creator; agents' proposals name the person they act for. Reassigning needs `deals:manage` or being the owner, notifies the new owner, and is a timeline event. When a person leaves the workspace, their open deals and leads are listed for an admin to hand over (the existing member removal flow gets a "Deals and leads" step).

## 7. Screens

All screens follow section 21 (list pages, record pages, the six states) and the existing cards until the brand team sends pipeline cards (section 13). Under 640px they follow the phone rules (PW.1–PW.11).

### 7.1 Where it lives

Operations › Sales, which already holds Quotes, gains tabs: **Pipeline** (the board, first), **Deals** (the list), **Leads**, **Quotes**, and **Reports**. Sales shows to everyone with `deals:read`, `leads:read` or `quotes:read`; each tab to its own permission. The Pipeline tab is the default when the person can see deals (Q6).

### 7.2 The board

- Drawn with `@whity/ui/board` (`Board`, `BoardColumn`, `BoardCard`, `BoardSlot`), the same parts the Taskaat boards use, so both boards look alike. The Taskaat boards have no dragging; P2 adds pointer and keyboard dragging to the shared package (no new drag library unless the bundle check allows it), and the Taskaat board can use it later.
- One column per open stage, in order, for the chosen pipeline (a picker when there are several). Each column's head shows the stage name, the count and the total value (per currency), and the weighted total on hover or in details.
- **Cards** show: title; company or contact name; value in Geist Mono with its currency; the owner's avatar; the expected close date ("Closes 12 Dec", red when past); the next step ("Call tomorrow") or "No next step" in the warning tone; "Quiet for 16 days" when stale. Tags as small chips, at most two.
- **Moving.** Drag a card to another column or within a column. While dragging, **Won** and **Lost** drop areas appear along the bottom. Every drag has a keyboard and button path, as on the calendar (CV.9): focus a card, press Space to pick up, arrows to move, Space to drop, Escape to cancel; and each card's ⋯ has Move to…, Won, Lost. A move shows Undo for a few seconds.
- **Filters** at the top: owner (Mine is a one-tap filter), tags, expected close (this month, next month, overdue), and search. The filter is in the address, so a view can be shared.
- The one filled button is **New deal**.
- Updates from others appear on the next light refresh (every 30 seconds while the tab is open, and at once after the person's own changes), as the desk does (AP.28).

### 7.3 The deals list

A table with columns Deal, Company or contact, Stage, Value, Chance, Expected close, Owner, Next step, Last activity, with sorting, the same filters as the board plus status (open, won, lost) and pipeline, selection with bulk Change owner, Move to stage, Add tag and Export CSV. Saved views: My open deals, Closing this month, Going quiet, Won this month.

### 7.4 The deal page

A record page (section 21):
- **Header:** title, number, value with currency, the stage stepper (click a stage to move there), owner, expected close, chance, and **Won** and **Lost** buttons (outline; the filled button on this page is **Log activity**). A won deal shows Invoiced and Paid; a lost one its reason.
- **Tabs:** **Activity** (the timeline, section 8, with the composer on top), **Details** (fields, people and roles, company, source, custom fields, tags, edit in place with the save bar), **Quotes**, **Invoices**, **Tasks**, **Appointments**, **Files**. A tab with nothing in it shows its action ("No quotes yet. New quote").

### 7.5 Leads

The Leads list (New, Contacted, Not a fit, Converted as a segment filter; owner; source; search) and the lead page (header with **Convert** as the filled button and Not a fit; tabs Activity and Details). The duplicate hint shows on top when there is one.

### 7.6 Contacts and companies

- The contact page gains **Deals** (open and closed, with New deal) and its Activity tab becomes the full timeline (section 8). A company's page also lists **People** (who works there, with Add a person) and shows the deals, quotes and invoices of the company and its people.
- The contacts list gains a Kind filter (People, Companies) and a Company column.

### 7.7 Phone (under 640px)

- **Pipeline:** no columns. A stage picker (segmented, scrolling sideways) with the count per stage, and below it the stage's deals as 48px rows (title, company, value, close date). Tapping a row opens the deal; **Move** is on the row's swipe and in the deal's bottom bar, as a sheet listing the stages, Won and Lost. New deal sits on the plane.
- **Deal page:** the header compact (title, value, stage), Log activity on the plane, the tabs as the PW segmented row. Call and WhatsApp buttons on the contact line open the phone's dialler or WhatsApp and then offer to log the call.
- Text 17px, targets 48px, filters as sheets (PW rules).

## 8. The activity timeline

One timeline per deal, lead, contact and company, newest first, with the composer on top.

**Stored activities** (`crm_activities`): notes (with mentions, which notify the person mentioned), calls (direction, outcome, duration), emails (logged by hand, with subject and body; syncing a mailbox is a later paid integration), meetings (linked to a booking or typed), and tasks (a Taskaat task). Each can be logged as done, or planned with a due time and an assignee. Planned activities show at the top under **Next steps**; when due they reach the assignee as a notification and in Waiting for you, and **Done** asks for the outcome.

**Events read from other modules**, read each time as `CustomerActivity` already does, so nothing is copied: stage changes and won or lost (from `crm_deal_moves`), owner changes, quotes sent, accepted, declined and expired, invoices issued and paid, bookings made, attended or missed, chats, form submissions, and join requests. `CustomerActivity` becomes the timeline's reader for a contact; each source shows only to someone who may read that kind of record, and a source the reader cannot see is left out, not shown empty (its existing rule).

**Filters** on the timeline: All, Notes, Calls, Emails, Meetings, Tasks, Changes. Each line shows who (avatar and name; an agent's line shows the agent and the person it acted for), when, and what, with a link to the record.

A deal's timeline includes the activity of its contacts that is linked to the deal; a company's includes its people's. A contact's timeline includes everything for that contact, with the deal named on each line that belongs to one.

## 9. Pipeline reports

Sales › Reports, for people with `deals:reports` (granted by capability to roles with `deals:manage`; every person sees their own figures, as AP.9 did for appointments). Period filter (this month to 12 months, or dates), pipeline, owner, and a trend against the period before. Every figure opens the deals behind it. CSV export in English or Arabic. The endpoint follows the appointments report (`GET /api/crm/reports/{key}` with `period` or `from`/`to`, `by` and filters, returning totals, the previous period and rows, `format=csv`), worked out from the deals each time. Deals and leads also register report sources (`ReportSourceInterface`, reading with `deals:read` and the own-only filter), so a later report builder (L10) can use them.

| Report | What |
| --- | --- |
| Pipeline by stage | Open deals per stage: count, value and weighted value (value × chance), per currency |
| Forecast | Open deals by expected close month for the next 6 months: weighted and full value, plus won so far in each month; overdue expected closes listed apart |
| Win rate | Won ÷ (won + lost) of deals closed in the period, by count and by value; by owner, pipeline and source |
| Lost reasons | Lost deals in the period by reason, with value |
| Sales cycle | Average and median days from created to won; days in each stage (from the moves) |
| Stage conversion | Of deals that entered each stage in the period, how many reached the next stage and how many were won |
| Activity | Activities logged per person and kind; deals with no next step; deals going quiet |
| Leads | New leads by source, converted and not a fit, conversion rate and days to convert |

A dashboard card **Sales pipeline** shows the open value, won this month against last month, and deals going quiet, for people with `deals:read` (own figures with `crm.own_deals_only`).

## 10. How it fits what exists

### 10.1 Permissions

Added to `CorePermissions`, granted by a forward idempotent migration, described in plain words on the roles page.

| Permission | Allows | Default roles |
| --- | --- | --- |
| `deals:read` | See deals, the board, the list and timelines | admin, manager, member |
| `deals:write` | Create and edit deals, move them, win and lose, log activities | admin, manager, member |
| `deals:manage` | Pipelines, stages and lost reasons; reassign any deal; see everyone's when own-only is on | admin, manager |
| `deals:reports` | Pipeline reports for everyone (own figures need only `deals:read`) | granted with `deals:manage` |
| `leads:read` / `leads:write` | See / create, work, convert and dismiss leads | admin, manager, member / admin, manager, member |

**Own deals only** (Q3): `crm.own_deals_only` is off by default, so everyone with `deals:read` sees every deal (most of our workspaces are small teams that share). When it is on, a person without `deals:manage` sees and edits only deals and leads they own or were added to (as an owner, or as an assignee of an activity on them), and the board, list, reports, search, timelines and MCP tools all apply the same filter in core. Branch scoping follows organisational units (section 31 D6): a person who holds the permission only for their unit sees deals whose owner is in that unit.

Approving is not a permission. A workspace may route large deals or big discounts through quotes' existing route subject (`sales.quote`); a new route subject `crm.deal_won` lets a workspace ask a manager to confirm wins above an amount (off unless a route is set).

### 10.2 Agents and MCP

- Tools come from the routes, as for every module (`ToolDeriver` over the OpenAPI schemas in a new `CrmApiSchemas`), under a new toolset `core.crm` in `CoreToolsets` (tag `crm`). The read routes give the read tools: deals list and get (with the timeline), the pipeline summary, leads list and get, and the reports. Each gets its English and Arabic name in `database/mcp-tool-names.json` (ToolCatalogueTest) and every request field described (ToolArgumentDescriptionsTest).
- Writes by agents are always proposals under Ask first: a new lead, a new deal, a move (stage, won or lost with a reason), and an activity (a note, a logged call, a planned follow-up). MCP call keys make them idempotent (WHIT-931).
- A **Sales assistant** preset (AI.2) proposes: a follow-up for deals with no next step, a lead from an incoming email or chat, a won mark when a quote is accepted, and a weekly summary of deals going quiet. Tier: notes and planned follow-ups are tier 1 (a person accepts with one click); moves, wins, losses and new deals are tier 2. Nothing changes without a person.

### 10.3 Search, import, custom fields, tags

- Search sources: `DealsSearchSource` (title, number, company, contact) and `LeadsSearchSource` (name, company, email, phone), respecting own-only.
- Import kinds: `crm.leads` and `crm.deals` (open deals with stage, value, owner and close date, matching contacts by email or name).
- Custom fields record types `crm.deal` and `crm.lead`; tags on deals and leads through `entity_tags` (`entity_type` `crm.deal`, `crm.lead`).
- Notifications: assigned to you, a mention, a planned activity due, a quote accepted on your deal, a deal going quiet (once, daily job). Each is a notification kind people can turn off.

### 10.4 The customer area

Customers do not see deals (Q5). A deal's value, chance, notes and owner are internal. What the customer sees is what they already see: the quotes and invoices linked to the deal, under Bills (CA.15), and their bookings. Nothing in the customer API changes.

### 10.5 Arabic and right to left

- Pipeline, stage and lost-reason names are bilingual through `LocalizedText`; the seeded ones ship with Arabic.
- The board's columns run in the reading direction: in Arabic the first stage is at the right, and Won and Lost keep their places at the bottom. Drag and keyboard moves follow the reading direction (the arrow toward the next stage moves forward).
- Numbers, amounts, percentages, dates and deal numbers stay Western digits, left to right, isolated in Arabic text (`<bdi>`), amounts in Geist Mono (CU.2). Dates go through the date-display helpers (the date-display guard).
- Every screen gets an Arabic check in a browser, in both themes and at phone width, before its phase is called done.

## 11. Plugin SDK

The rules of sections 31 §6 and 32 §10 apply unchanged: the workspace comes from the call, never from an argument; host services read; writes go through the plugin context (`$ctx->crm()`), act as a person, pass the same validation and permissions as the API, and stamp the plugin as the source; refusals throw `CrmRejected` (extends `\RuntimeException`, implements `Whity\Sdk\SdkException`) with a stable `reason` (`no_workspace`, `forbidden`, `not_found`, `invalid`, `conflict`, `vetoed`), a `status` and the `field` at fault.

### 11.1 Services (`Whity\Sdk\Crm\...`)

| Service | Methods (phase) |
| --- | --- |
| `Pipelines` | `list()`, `get(id)`, `default()`, `create(data, actingProfileId)` (plugin-owned), `addStage(...)` (P1) |
| `Deals` | `list(filter, limit)` (keyset), `get(id)`, `create(DealRequest)`, `update(id, data, actingProfileId)`, `move(id, stageId, actingProfileId)`, `win(id, ...)`, `lose(id, reasonId, note, ...)`, `reopen(id, ...)`, `linkQuote(id, quoteId)` (P1; `linkQuote` P3) |
| `Activities` | `log(ActivityRequest)`, `plan(ActivityRequest)`, `complete(id, outcome, ...)`, `timeline(subject, filter, limit)` (P3) |
| `Leads` | `capture(LeadRequest)` (with duplicate check and `external_ref` idempotency), `get`, `list`, `convert(id, ConvertRequest)`, `disqualify(id, reason, ...)` (P4) |
| `PipelineReports` | `byStage(...)`, `forecast(...)`, `winRate(...)` (P5) |

Value objects: `Deal`, `DealRequest`, `Pipeline`, `Stage`, `Activity`, `ActivityRequest`, `Lead`, `LeadRequest`, `ConvertRequest`, `CrmRejected`.

### 11.2 Events

Filter hooks (may veto with `HookVetoException`; the caller gets 409 with the reason): `crm.deal.stage_changing`, `crm.deal.closing` (before won or lost), `crm.lead.converting`.

Notification hooks, each with an `.async` twin after commit: `crm.deal.created`, `crm.deal.updated`, `crm.deal.stage_changed`, `crm.deal.won`, `crm.deal.lost`, `crm.deal.reopened`, `crm.deal.owner_changed`, `crm.lead.created`, `crm.lead.converted`, `crm.lead.disqualified`, `crm.activity.logged`, `crm.activity.due`. All go into the webhook event catalogue (ADR-0008), `EventCatalogue`, `HOOK_SYSTEM.md` and `docs/sdk-coverage/coverage.json`.

### 11.3 Extension points (`Whity\Sdk\Contribute\`)

| Interface | Lets a plugin |
| --- | --- |
| `WorkspaceActivityKinds` | Add an activity kind with its icon, words and fields (a WhatsApp conversation, a site visit), shown in the timeline and the composer |
| `WorkspaceTimelineSource` | Add read-only events to deal and contact timelines from its own records (an LMS's "enrolled in course 4"), with the permission that shows them |
| Template SDK (section 40) | Templates seed pipelines, stages and lost reasons |
| Route subjects, report sources, search sources, dashboard cards, MCP tools, custom field providers | Already in the SDK |

Each phase asks the orchestrator for its SDK minor (next free about 1.179). Exact names are settled with the SDK lane when each phase opens.

## 12. Build plan

Each phase is one pull request with its own WHIT ticket, migration numbers and SDK minor from the orchestrator, a changelog fragment, tests (unit, real-engine on both dialects, cross-tenant rows, RBAC on every route, own-only filtering, the append-only trigger on moves, idempotency), English and Arabic strings, and a browser check on a local stack in both themes, Arabic and at phone width.

| Phase | What | Migrations (about) | Screens |
| --- | --- | --- | --- |
| **P0** | This spec and the register rows (no code) | — | — |
| **P1 Deals and pipelines** | `crm_pipelines`, `crm_stages`, `crm_lost_reasons`, `crm_deals`, `crm_deal_contacts`, `crm_deal_moves` (append-only), contacts' `kind`, `company_id`, `job_title`, `owner_profile_id`, `website`; permissions; seeding the Sales pipeline; the deal service (create, edit, move, win, lose, reopen, owner, own-only filter); API under `/api/crm/*`, `CrmApiSchemas`, routes catalogue, OpenAPI and `web/routes.json`; the `core.crm` toolset; SDK `Pipelines`, `Deals`; MCP read tools; search source; custom fields and tags record types; settings › Sales › Pipelines; the deals list; the deal page (header, Details); contact kind and company on contacts | 2 | Sales › Deals, a deal, Settings › Pipelines, company on contacts |
| **P2 The board** | Dragging in `@whity/ui/board`; the kanban with drag, keyboard and Move paths, Won and Lost areas, column totals per currency, filters in the address, refresh, the phone stage list and move sheet, the 2,000-deal load test | 0 | Sales › Pipeline, phone pipeline |
| **P3 Activity and links** | `crm_activities`; the composer; planned activities, due notifications and Waiting for you; mentions; the timeline reader joining stored activities, moves and the other modules (extends `CustomerActivity`); `sales_quotes.deal_id`, `acc_invoices.deal_id`; New quote, New invoice, Add a task (Taskaat), Book a meeting from a deal; the won-on-accept prompt; deal page tabs; contact and company timelines, Deals and People tabs; SDK `Activities`, `WorkspaceActivityKinds`, `WorkspaceTimelineSource`; MCP propose tools | 2 | Deal Activity, Quotes, Invoices, Tasks, Appointments; contact Activity, Deals, People |
| **P4 Leads** | `crm_leads`; capture, duplicate check, statuses, owner; Convert; forms' Create a lead; chat's Make a lead; import kinds `crm.leads` and `crm.deals`; SDK `Leads`; MCP lead tools | 1 | Sales › Leads, a lead, Convert dialog, form setting |
| **P5 Reports and the assistant** | The reports of section 9, the dashboard card, CSV, report sources, `deals:reports`, `crm.deal_won` route subject, the going-quiet job, the Sales assistant preset; SDK `PipelineReports` | 0–1 | Sales › Reports, dashboard card |
| Later, **P6 Segments and campaigns** | Saved segments of contacts (by tags, fields, deals, activity), bulk email through the trading email layout (EM.1) with unsubscribe, a campaign's results. WhatsApp and SMS sends use the paid integrations. Its own spec section first | — | — |
| Later, **P7 Duplicates** | Finding likely duplicate contacts and companies, and merging two contacts with every linked record (quotes, invoices, bookings, deals, chats, activities) moved, audited and undoable for a time. Its own spec section first, because every module's records move | — | — |

About 5–6 migration numbers in all, asked for at PR time (the next free is about 374). P1 and P2 can be built back to back; P3 needs P1; P4 needs P1 and P3's activities; P5 needs P1–P3.

## 13. Asks for the brand team

No card exists for the pipeline. Until cards arrive, screens are built from the section 21 patterns, `TplBoard` and `TmBoards` (the board's look), `TplContacts`, the record page cards and the Pw cards. One ask goes to `brand-asks/brand-ask-crm-pipeline.md`: the board (desktop and phone), the deal card, the deal page, the timeline and composer, the Leads list and Convert dialog, the company page, Sales › Reports and the dashboard card, each in English and Arabic, light and dark.

## 14. Questions for the owner (answered 1 December 2026)

The owner answered **"Accept all (Recommended)"**, so each recommendation below is the decision.

1. **Leads: their own list, or just contacts?** **Recommended:** a separate **Leads** list for interest that is not checked yet (forms, chats, lists), turned into a contact and a deal with **Convert**. The address book stays clean of junk and every customer's origin is kept. The alternative is a "lead" status on contacts, which mixes unchecked names with real customers and their invoices.
2. **Companies: how?** **Recommended:** contacts gain a kind, **person or company**, and a person can say which company they **work at**. One address book, and a company can be quoted and invoiced like any customer. The alternative, a separate companies list, means a company has to exist twice to receive an invoice.
3. **Who sees which deals?** **Recommended:** everyone with access sees **all deals** by default, and a workspace setting, **Sales people see only their own**, limits people without the manage permission to deals they own or work on. Most of our workspaces are small teams that share; larger ones turn it on.
4. **When a customer accepts a quote on a deal, is the deal won?** **Recommended:** **ask, never automatic.** The deal's owner sees "Quote accepted: mark as won?" with one click to confirm. A deal can hold several quotes, and only a person knows if this one closes it.
5. **Do customers see deals in their customer area?** **Recommended:** **no.** A deal's value, chance and notes are internal. Customers keep seeing the quotes and invoices that belong to it under Bills, as today.
6. **The starting pipeline and where Sales lives.** **Recommended:** every workspace starts with one pipeline, **Sales**, with stages New, Qualified, Proposal sent and Negotiation, then Won or Lost; workspace templates can add their own. It lives in **Operations › Sales**, with tabs Pipeline (first), Deals, Leads, Quotes and Reports.

## 15. Not in scope

- Segments, campaigns and bulk sending (P6) and duplicate merge (P7): later, each with its own spec section.
- Syncing a mailbox (Gmail, Microsoft) or calls from a phone system: paid outside integrations, through `WorkspaceActivityKinds` and `Activities::log()`.
- Lead-ad connectors (Meta, Google): paid outside integrations, through `Leads::capture()`.
- Sales orders (IV.13), point of sale, price lists and deliveries: the rest of L3, in their own sections.
- Commission on deals, quotas and targets: a later step on the reports.
- Converting currencies in reports before multi-currency accounting (A7).
- Lead scoring by an agent beyond proposals.
- A second task engine (T.1–T.4).
- Plan names and prices (`[plan name]`, `[price]`).
