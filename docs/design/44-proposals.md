# 44 · Proposals: fill-in-the-blanks quotes priced from real time and costs

**Status: decided by the owner on 2 December 2026 (WHIT-1465): "Accept all (Recommended)", every question in section 13 as recommended.** The register rows are PQ.1–PQ.24 (section "Proposals").

Business model (BM, 21 November 2026): proposals are core and free on every plan and self-hosted. What is paid is seats and volume, and outside integrations a proposal may use later (a provider price feed, an outside e-signature service). Nothing in this section is a paid plugin.

A proposal is how a service business (an agency, a builder, a consultant, a clinic fitting out a branch) answers "what will it cost?": it picks options from its own catalog, each with a written scope and its hours, and the price comes from what an hour really costs the business. The working example is the Almolakhas quote site (`almolakhas/quote-site`, outside this repository): a three-app builder, a 141-option marketplace in 10 phases, a running-costs calculator with dated provider prices, and a bilingual PDF whose scope becomes Annex A of the contract. This section takes its rules, not its code.

## 1. What exists today (origin/develop at a1088f389)

- **Quotes** (`src/Core/Sales`, `sales_quotes`, `sales_quote_lines`, `sales_quote_conversions`, QT.1–QT.12, section 34): a priced offer to a customer contact with revisions, `valid_until`, approval through the route subject `sales.quote`, a printed copy issued once (`TplDocQuote`), a public page with **Accept** (typed name) and **Decline**, expiry (`QuoteExpiryJob`) and **Turn into** a sales order or an invoice through `WorkspaceQuoteConversion`. Lines are items or free text with a price, discount and tax rate. There is no catalog of service options with a scope, no hours and no rate.
- **The CRM** (section 42, CR.1–CR.29, merged): leads, companies as contacts (`contacts.kind`, `company_id`), deals (`crm_deals`) with stages including **Proposal sent**, `sales_quotes.deal_id` and `acc_invoices.deal_id`, the activity timeline, and **Quote accepted: mark as won?** (CR.13, never automatic).
- **Accounting** (section 32, AC.*): the ledger (`acc_entries`, `acc_lines`, `acc_balances` by month), the Jordan chart with running costs under 6000 (6100 Salaries, 6110 Social security, 6200 Rent, 6400 Phone and internet, 6800 Software and subscriptions, …), expenses and expense claims, invoices with the tax engine (`JO-GST-16`, 1600 bp) and JoFotara-ready output (AC e-invoicing, the JoFotara send itself a paid plugin).
- **Time.** The calendar's Time work (merge map, T2–T6) unified meetings, events and time off on `calendar_events`. **There is no time log**: no table of hours worked, nothing billable, no time codes. The roadmap's L7 ("Projects: budgets, time tracking … with what Taskaat offers") is not designed, and Taskaat has no time tracking that Whity reads. This section needs one (section 6, Q2).
- **E-sign** (`src/Core/Document/Signing`): documents on a route can be signed with a consent line (`SigningConsent`), a drawn or typed appearance and a sealed record in `route_signatures`; company stamps (#1729); the final PDF and a public check page with a QR (`DocumentVerificationApiHandler`).
- **Issuing and printing**: the issuing service renders through the render service (blocks `table`, `facts`, `qr`, `signatureRow`, `notice`, `pageBreak`), stores the PDF with its hash and never changes it.
- **Taskaat projects and tasks** (T.1–T.4, `src/Core/Taskaat`): Whity creates and reads Taskaat projects (boards) and tasks through `TaskaatClient`; no Whity task table, no estimate or time fields Whity reads.
- **Report sources** (`src/Core/Report`, `ReportSourceInterface`, `QueryableReportSource`): modules register sources for the later report builder (L10).
- **Agents**: writes are proposals under Off, Ask first, Allowed, shown on Approvals (`/admin/approvals`). The word "proposal" is already on screen for these (Q1).

## 2. The gaps

| Gap | Here |
| --- | --- |
| A catalog of service options with includes, excludes, accepted limits, hours, dependencies and phases, in English and Arabic, versioned | Yes (section 4) |
| Building a quote by picking options from a template or a past proposal, with reuse and credits as rules | Yes (section 5) |
| A log of hours worked, billable or not, against a code | Yes, a minimal core time log (section 6, Q2) |
| An hourly rate worked out from real costs and billable hours, approved by a person | Yes (section 7) |
| Estimate against actual per option, and suggested new default hours | Yes (section 8) |
| Provider prices with a source and the date checked, and the client's running costs | Yes (section 9) |
| A client page and bilingual PDF with the full scope, a scope link and QR, and acceptance | Yes (section 10) |
| After acceptance: the deal, the contract annex, a project whose tasks are the options | Yes (section 11) |
| Time-and-materials billing, budgets per project, a project timeline (the rest of L7) | Later, its own section |

## 3. Words

| On screen (en / ar) | Code | Meaning |
| --- | --- | --- |
| Proposal / عرض مشروع | `proposal` | A quote built from catalog options, with a full written scope. Becomes a quote (QT) when sent. Agents' proposals are called Suggestions / اقتراحات on screen (Q1). |
| Option / بند | `option` | One thing the business offers: a name, what it includes and excludes, its accepted limits and its hours. |
| Phase / مرحلة | `group` with `is_phase` | A group of options sold as its own contract. Other groups (no phase) are only headings. |
| Includes / يشمل · Not included / لا يشمل · Accepted limits / حدود متفق عليها | `includes`, `excludes`, `limits` | The written scope. Anything not written is a change request. |
| Needs / يتطلب | `requires` | Options that must be in the proposal for this one to work; picking it adds them. |
| Instead of / بديل عن | `replaces` | Two options that cannot both be picked (a manual menu or a POS link). |
| Shared work / عمل مشترك | `feature_key` | Work several options share. Charged once in a proposal. |
| Credit / رصيد | `credit` | Work already sold and paid in an earlier proposal for the same customer, taken off this one. |
| Hourly rate / سعر الساعة | `rate` | What an hour is sold at: real cost per billable hour plus the target margin. |
| Price book / دليل الأسعار | `price_book` | Outside providers' prices (servers, SMS, maps, stores) with their source and the date checked. |
| Running costs / تكاليف التشغيل | `running_costs` | What the customer pays providers each month or year, outside our price. |
| Time code / رمز الوقت | `time_code` | What a logged hour belongs to: an accepted option of a proposal, or a general code (Internal, Sales, Leave). |

Arabic is reviewed with the rest of the strings before the first screen phase merges.

## 4. The option catalog

### 4.1 Tables

All tables are tenant-owned, carry `tenant_id`, get rows in `CrossTenantRejectionRealEngineTest`, and every query carries the tenant predicate literally. Prefix `prop_`. Amounts are minor units of the row's currency (CU.1–CU.4; JOD has 3 decimals). Hours are stored as whole minutes. Bilingual text uses `LocalizedText`.

| Table | Holds | Key columns | Notes |
| --- | --- | --- | --- |
| `prop_catalogs` | A catalog (a business may sell apps and websites separately) | `name`, `currency`, `round_to_minor` (the price step: JOD 5.000 = 5000), `reuse_share_bp` (what a reused feature still costs: 4000 = 40%), `credit_cap_bp` (6000 = a credit is at most 60% of the option), `care_bp` (yearly care as a share of the build price; null = none), `archived_at` | Rules are per catalog, so two lines of business can differ. |
| `prop_groups` | Phases and headings | `catalog_id`, `key`, `name`, `description`, `position`, `is_phase`, `colour` (a token, not a hex) | A phase is its own contract (section 10.3). |
| `prop_options` | An option's identity | `catalog_id`, `key` (stable: `found`, `android`), `group_id`, `position`, `current_version_id`, `archived_at` | Never deleted once a proposal used it. |
| `prop_option_versions` | **What an option says and costs, frozen** | `option_id`, `version`, `name`, `summary`, `includes`, `excludes`, `limits` (all bilingual), `pricing` (`hours` or `fixed`), `default_minutes`, `fixed_price_minor`, `feature_key` (nullable), `always_included`, `published_at`, `published_by`, `note` (why it changed) | Once published a version never changes (a trigger refuses `UPDATE` of its content on both engines). Editing makes a draft of the next version. A sent proposal points at versions, so it never changes (PQ.3). |
| `prop_option_links` | Needs and instead-of | `version_id`, `kind` (`requires`, `replaces`), `option_id` | Between options, not versions, so a new version of the other option does not break the link. Cycles are refused when publishing. |
| `prop_option_costs` | Which running costs an option triggers | `version_id`, `price_entry_id`, `quantity`, `quantity_note` (bilingual: "per 1,000 messages a month") | Section 9. |
| `prop_templates` | Starting points | `catalog_id`, `name`, `description`, `picks` (option keys with optional minutes), `terms` (bilingual), `payment_terms`, `valid_days` (default 10), `questions` (the guided setup, section 12 P6), `archived_at` | Templates point at options, not versions: a new proposal always uses current versions. |

### 4.2 Editing the catalog

Settings › Sales › Proposal catalog, for `proposals:catalog`. Options are edited in a side panel with English and Arabic side by side; an option without Arabic text cannot be published (the Arabic is the customer's contract too). **Publish** asks for a one-line note and writes the new version; options in draft proposals offer "Use the new version" per proposal, never silently. Import (one engine, IM.1) gets the kind `proposals.options` (a spreadsheet with key, group, names, includes, excludes, limits, hours, needs), so the 141-option example loads in one step.

## 5. Proposals

### 5.1 Tables

| Table | Holds | Key columns |
| --- | --- | --- |
| `prop_proposals` | A proposal | `number` (`PRP-0042`, sequence `sales:proposal`), `title`, `catalog_id`, `template_id`, `cloned_from_id`, `contact_id`, `company_id`, `deal_id`, `currency`, `rate_id` and `rate_minor` (the approved rate used, copied), `status` (`draft`, `sent`, `partly_accepted`, `accepted`, `declined`, `expired`, `cancelled`), `valid_until`, `terms`, `payment_terms`, `scope_token_hash`, `sent_at`, `created_by`, `agent_id`, `on_behalf_of`, `owner_plugin` |
| `prop_proposal_items` | Picked options, frozen at sending | `proposal_id`, `option_version_id`, `group_id`, `position`, `default_minutes` (the version's), `minutes` (as adjusted), `adjust_reason`, `list_price_minor` (minutes × rate, rounded), `reuse_of_item_id` (the item whose shared work this one reuses), `reuse_minor`, `credit_minor`, `price_minor` (what the customer pays), `added_by_rule` (`requires`, `always`, null), `note` |
| `prop_credit_uses` | Which earlier work paid for which credit | `source_item_id` (an item of an earlier, accepted and paid proposal), `item_id`, `amount_minor`; `UNIQUE (tenant_id, source_item_id)` so work is credited once |
| `prop_phase_quotes` | The quote each phase became | `proposal_id`, `group_id`, `quote_id` (`sales_quotes`), `accepted_at`, `annex_document_id`, `taskaat_project_ref` |

`sales_quotes` gains `proposal_id` (nullable).

### 5.2 Building one

**New proposal** (from Sales › Proposals, or **New proposal** on a deal, which fills the customer and `deal_id`) asks for one of: a **template**, a **past proposal** (copied with its picks and minutes, using today's option versions and rate, the old one untouched), or **blank**. The builder then shows the catalog's groups with each option's card (name, summary, hours, price, the **Needs** and **Shared work** chips), a **Add** toggle per option and a side summary with the running totals (section 10.1 shows the same lines). Includes, excludes and limits open under each card.

- **Hours.** Each picked option shows its default hours; a person may change them for this customer with a short reason ("two languages of content"). The change stays on this proposal; the calibration loop (section 8) is what changes defaults.
- **Needs.** Picking an option adds what it needs (marked "Added because Delivery needs it") and removing a needed option asks first and removes what depends on it. **Instead of** pairs behave as a choice: picking one takes out the other, with a line saying so.
- **Always included** options are picked and cannot be removed.

### 5.3 The pricing rules

Worked out by one service (`ProposalPricer`) on every change, the same on the page, in the PDF and in the API, and stored on each item when the proposal is sent.

1. **List price** = minutes ÷ 60 × the rate, rounded to the catalog's step (nearest; ties up). A fixed-price option uses its price.
2. **Shared work is charged once** in a proposal. Among picked items with the same `feature_key`, the first in catalog order pays its list price; each other one pays `reuse_share_bp` of its own, and the difference shows as **Shared work** on its line. Never hidden in the price.
3. **Credits are automatic.** For the same customer (the contact, or the company and its people), every item of an earlier proposal whose phase was **accepted and whose invoice is paid in full** (AC allocations) is a credit source. An item with the same `feature_key` as a source gets a credit of the source's paid price, capped at `credit_cap_bp` of the item's own price after shared work. Each source is used once (`prop_credit_uses`); a sent proposal holds its credits, and a declined or expired one gives them back. A person may remove a credit with a reason; never add one by hand (a discount is a quote discount, visible as such).
4. **Yearly care** when the catalog has `care_bp`: a line "First year of care" at `care_bp` of the build price after credits, and "Care from year two: … a year" as text.
5. **Tax** on our lines through the tax engine (`JO-GST-16` by default, from the workspace's tax pack). Running costs are not taxed by us and are not in our total.
6. The order on the page and paper is always: built alone, shared work, credits, price before tax, care, tax, total with tax.

### 5.4 Example

Example Bakery asks the Whity team for an ordering app. Rate JOD 33.500 an hour, step JOD 5.000, shared work 40%, credit cap 60%.

| Option | Hours | List (JOD) | Shared work (JOD) | Credit (JOD) | Price (JOD) |
| --- | --- | --- | --- | --- | --- |
| App foundation (feature `found`) | 30 | 1,005.000 | | −603.000 (paid in PRP-0031, capped at 60%) | 402.000 |
| Online ordering | 16 | 535.000 | | | 535.000 |
| Driver app foundation (feature `found`) | 20 | 670.000 | −402.000 | | 268.000 |
| Android app | 5 | 170.000 | | | 170.000 |
| **Price before tax** | | | | | **1,375.000** |
| Sales tax 16% | | | | | 220.000 |
| **Total with tax** | | | | | **JOD 1,595.000** |

(30 × 33.5 = 1,005, already on the step; 16 × 33.5 = 536, rounded to 535; 5 × 33.5 = 167.5, rounded to 170. The driver app's shared work keeps 40% of 670 = 268.)

## 6. The time log (core Time)

Needed by both the rate (billable hours) and the calibration (actual hours per option). Kept minimal; budgets and time billing are L7 (Q2).

| Table | Key columns | Notes |
| --- | --- | --- |
| `time_codes` | `code`, `name` (bilingual), `kind` (`general`, `proposal_item`), `billable`, `proposal_item_id`, `taskaat_task_ref`, `contact_id`, `closed_at` | Seeded: Internal (not billable), Sales (not billable), Training (not billable). Each accepted item gets one code (section 11). |
| `time_entries` | `profile_id`, `date`, `minutes`, `time_code_id`, `billable` (from the code, a person may change it), `note`, `source` (`manual`, `timer`, `agent`), `created_by`, `agent_id`, `on_behalf_of`, `locked_at` | Indexes `(tenant_id, profile_id, date)`, `(tenant_id, time_code_id)`, `(tenant_id, date, billable)`. Locked when the month's rate is approved, so the rate's input does not move under it. |

**My time** (Work › My time): a week grid per person (codes as rows, days as columns), a start/stop timer, and "Log time" on a Taskaat task opened from Whity, which picks its code. Leave comes from time off (calendar) and is not logged twice. Agents may propose entries (from a calendar, a commit log) under Ask first; a person accepts. People see their own; `time:read:all` sees everyone's. Permissions `time:log` (all members) and `time:read:all` (admin, manager).

## 7. The hourly rate

### 7.1 The formula

For a period a person chooses (default the last 6 closed months):

```
cost per billable hour = costs in the period ÷ billable hours in the period
rate                   = cost per billable hour ÷ (1 − target margin), rounded up to the rate step
```

- **Costs** are the ledger's posted expense lines (`acc_balances`, so no sum over all lines) for the accounts ticked in the rate's setup. By default every account under 6000 Running costs (salaries, social security, rent, phone and internet, software and subscriptions, other costs, depreciation), not 5000 Cost of sales (goods are priced on their own) and not accounts mapped as costs passed on to customers. A person can untick or add accounts; the choice is kept for next time.
- **Billable hours** are the billable `time_entries` in the period. When a period has under 100 billable hours, the screen says so and offers a **capacity estimate** instead: people × hours a week × weeks × an expected billable share, each typed by a person and marked "estimated" on the rate. Never guessed.
- **Target margin** is the share of the price that is profit (4000 bp = 40%). The screen also shows it as a markup ("40% margin = 66.7% on cost") so nobody confuses the two.
- One rate per catalog currency (Q4 asks about rates per role).

Example (Whity team, July–December): costs JOD 10,800.000 ÷ 540 billable hours = JOD 20.000 an hour; ÷ (1 − 0.40) = 33.333; rounded up to the 0.500 step → **JOD 33.500**.

### 7.2 Showing the working

The rate page shows each account's total for the period, the billable hours by person (names, not ids), the cost per hour, the margin and the rounding, line by line, with the period and who approved it. Because it shows salary totals, it needs `proposals:rates` and the accounting read permission; a person with only `proposals:write` sees the rate, not how it was made.

### 7.3 Approving

`prop_rates`: `catalog_id`, `period_from`, `period_to`, `costs` (JSON: account, name, amount), `costs_minor`, `billable_minutes`, `estimated` (bool, with the inputs), `margin_bp`, `step_minor`, `rate_minor`, `status` (`proposed`, `approved`, `replaced`, `dismissed`), `proposed_by`, `agent_id`, `approved_by`, `approved_at`, `note`. Only an approved rate prices proposals; a new one applies to new proposals and to drafts after **Use the new rate**, never to sent ones. A monthly job works out the rate for the trailing period and, when it differs by more than 5% from the approved one, proposes it (an Approvals item, tier 2); an agent may do the same. A person approves; nothing changes on its own (PQ.12).

## 8. The calibration loop

Every accepted item has a time code (section 11), so each option collects **estimate vs actual**: the item's `minutes` against the minutes logged to its code, once its Taskaat task is done (or its code closed).

- **Proposals › Calibration** lists options with at least 3 finished items in the last 12 months: default hours, the median and range of actual hours, the median overrun, and the items behind each (open on click).
- When the median actual differs from the default by more than 15%, the row shows a **suggested default** (the median, rounded to half an hour) with **Make it the default** (publishes a new option version with the note "Calibrated from 5 projects") or **Not now**. The same suggestion goes to Approvals once, from the monthly job; agents may propose it with their reasoning. A person decides every change (PQ.14).
- A finished project's page shows its own table: each option, estimated, logged, difference, so the team sees it on the day the project closes.

`prop_hour_suggestions`: `option_id`, `from_version_id`, `sample_count`, `median_minutes`, `suggested_minutes`, `status` (`proposed`, `accepted`, `dismissed`), `decided_by`, `decided_at`, `agent_id`.

## 9. The provider price book and running costs

### 9.1 Entries

`prop_price_entries`: `provider` (Hostinger, Google Maps, an SMS gateway), `item` (bilingual: "KVM 2 server"), `unit` (`month`, `year`, `once`, `per_1000`, `per_unit`), `price_minor` (nullable), `currency`, `free_quantity` and `free_unit` (the free tier), `intro_months` and `renewal_price_minor` (an introductory price and what it renews at), `tier_group` and `capacity` (sizes of one product, for picking the smallest that fits), `source_url`, `checked_on`, `checked_by`, `note`, `archived_at`. Every change writes `prop_price_checks` (append-only: old and new price, source, date, who), so a proposal can show what it was priced on.

- **Older than 90 days** (`proposals.price_stale_days`): the entry, every option that uses it and every draft that shows it carry "Price checked 4 months ago". Sending such a proposal asks once to confirm (Q6).
- **A missing price is an input, never a guess.** An entry with no price shows as "Price to fill in" on the proposal; the person types it (with a source and date, which updates the book) or marks the line "Quoted by the provider" on the PDF. A proposal with an unfilled price cannot be sent.
- Agents may propose price updates with the source page and the date; a person accepts. A live price feed from a provider would be an outside integration (paid plugin).
- Prices in another currency are shown in theirs; nothing is converted before multi-currency accounting (A7).

### 9.2 Running costs on a proposal

From the picked items' `prop_option_costs`, the proposal shows **Running costs (paid by you to the providers)**: each provider line with its quantity, the monthly or yearly price, the free tier used, the cost for the first 24 months month by month (intro price, then the renewal price), and the yearly cost after renewal. A tiered entry picks the smallest size whose capacity meets the inputs (expected users, orders a month), each typed by a person with its default from the template. A growth input (a monthly percentage) and the chart are P5 (section 12). Running costs are never in our total and are listed as "not included" in the terms.

## 10. What the customer gets

### 10.1 The client page and the PDF

**Send** checks the proposal (every price filled, Arabic text present, the rate approved), freezes the items, and makes **one quote (QT) per phase** with one line per item (name, its net price, and the hours, shared work and credit in words in the description, because a quote has no negative lines; the proposal itself shows each reduction as its own amount), linked through `prop_phase_quotes` and `sales_quotes.proposal_id`. The quote's existing approval route, numbering, printing, email, public page, expiry and conversion all apply unchanged.

- **The client page** is the quote's public page (QT, no sign-in, the workspace's brand) with a proposal view: the phases, each option with its includes, excludes and limits, the totals in the order of section 5.3, running costs, terms, and Accept per phase. English and Arabic with a switch, right to left in Arabic, amounts and numbers in Western digits isolated in `<bdi>` (Geist Mono), as every public page.
- **The PDF** (A4, issued through the issuing service, stored with its hash, never changed): cover with number, date, valid until, from and for; the option table per phase (#, option, hours, price, shared work, credit, net); totals; running costs; terms; **Annex A: Scope** (every option with what it includes, excludes and its accepted limits); the QR to the scope link; signature blocks per phase. One document in the customer's language, or both side by side (Q7). Drawn from a new starter `editor.proposal` through the document theme, until the brand team sends `TplDocProposal` (section 14).
- **The scope link** is a random token (only its hash stored, as quote links) to a read-only page with the full scope; the PDF's QR opens it. The example's `#m=` / `#s=` links put the picks in the address; Whity does not, so nothing about the customer is in a URL.

### 10.2 Terms that every proposal prints

From the template, editable per proposal, in both languages:
- Valid until the date (default 10 days).
- Sales tax 16% (or the workspace's rate) is added to our price.
- Payment terms (default: 50% on accepting a phase, 50% on its delivery).
- **Each phase is its own contract** with its own Annex A; accepting one phase does not commit either side to the next.
- **Anything not written in an option's scope is a change request**, priced at the hourly rate in force and agreed in writing before work starts.
- Running costs and outside services are paid by the customer at the providers' prices.
- Credits count only for work in an accepted and paid earlier proposal.

### 10.3 Accepting

Each phase is accepted on its own (Q3). **Accept** follows the quote's flow: the customer types their name and ticks "I accept phase 1 and its Annex A"; the record keeps the name, the time, the IP's hash, and the hash of the issued PDF they saw. A workspace may instead require a signature (Q5): Accept then opens the document signing flow (`SigningService`, consent line, drawn or typed signature, optional company stamp) on the phase's annex. A person can record "Accepted on paper" with the scanned copy.

## 11. After acceptance

When a phase's quote is accepted, one transaction after commit (`proposals.phase.accepted`):

1. **The deal.** The linked deal's owner gets **Proposal accepted: mark as won?** (CR.13, never automatic). Accepting a later phase of a won deal adds a note to its timeline.
2. **The contract annex.** The issued PDF and Annex A are filed on the deal and the contact (`annex_document_id`), and appear in the customer area under Bills with the quote (CA.15).
3. **The project.** With Taskaat connected, a Taskaat project for the customer (one per proposal; later phases add a section), a section per phase and **a task per accepted option**: the title, the scope as its detail (includes, excludes, limits), the estimated hours, and a link back. Without Taskaat, the codes are made and the page says tasks need Taskaat (no second task engine).
4. **Time codes.** One billable `time_codes` row per accepted item, linked to its task, so logging time on the task logs to the option. This closes the loop: estimate (item minutes) → actual (time entries) → calibration (section 8).
5. **Invoices.** The phase's quote is turned into an invoice through QT's `invoice` target (AC), with the payment terms making one draft per instalment (50% now, 50% on delivery, the second dated when the person marks the phase delivered). JoFotara sending is the paid plugin's.

Change requests are new proposals cloned from the accepted one with only the new options, linked to the same deal and project.

## 12. How it fits, and the build plan

**Where it lives** (Q8): Operations › Sales gains a **Proposals** tab between Deals and Quotes; Settings › Sales gains **Proposal catalog**, **Price book** and **Hourly rate**; Work gains **My time**.

**Permissions**, granted by capability in a forward migration: `proposals:read`, `proposals:write` (admin, manager, member), `proposals:catalog` (catalog, templates, price book; admin, manager), `proposals:rates` (the rate's working and approving rates and hours; admin), `time:log`, `time:read:all`. Approving a rate or hours is the person's act on Approvals, never a permission an agent holds.

**Agents and MCP.** Tools derived from `/api/proposals/*` and `/api/time/*` in a toolset `core.proposals`. Reads: catalog, proposals, price book, calibration. Writes are proposals under Ask first: a draft proposal from a deal's notes (tier 1), sending (tier 2), a price update with its source (tier 1), a rate or default hours change (tier 2), time entries (tier 1). English and Arabic tool names in `database/mcp-tool-names.json`.

**SDK** (`Whity\Sdk\Proposals\…`): `Catalog` (read, `importOptions`), `Proposals` (`list`, `get`, `createDraft`, `addItems`, `price`, `send`), `PriceBook` (read, `proposeUpdate`), `TimeEntries` (`log`, `list` own). Events `proposals.proposal.sent`, `proposals.phase.accepted`, `proposals.phase.declined`, `proposals.rate.approved`, `proposals.option.published`, `time.entry.logged`, each with its `.async` twin, in the webhook catalogue. Filter hook `proposals.proposal.sending` may veto. Report sources for proposals, items (estimate vs actual) and time entries. One SDK minor per phase, from the orchestrator.

**Arabic and right to left**: every option text and term is bilingual and required in both; Arabic screens and PDFs are checked in a browser, both themes and phone width, before each phase is called done.

| Phase | What | Migrations (about) |
| --- | --- | --- |
| **P0** | This spec and the register rows (no code) | — |
| **P1 Time log** | `time_codes`, `time_entries`, My time (week grid, timer), Log time on a task, permissions, SDK `TimeEntries` | 1 |
| **P2 Catalog and price book** | `prop_catalogs`, `prop_groups`, `prop_options`, `prop_option_versions` (frozen), links, costs, templates, `prop_price_entries` and checks, the settings screens, import kind `proposals.options`, staleness | 2 |
| **P3 Proposals** | `prop_rates` with the rate typed by hand, `prop_proposals`, items, credit uses, phase quotes, `sales_quotes.proposal_id`; the builder; `ProposalPricer` (rounding, shared work, credits, care, tax); one quote per phase; client page proposal view; PDF with Annex A; scope link and QR; accept per phase | 2 |
| **P4 Rate and calibration** | The rate worked out from the books and the time log, its page and working, the monthly rate job, `prop_hour_suggestions`, Calibration, Approvals items, agent suggestions, the report sources for time and proposals | 1 |
| **P5 After acceptance and running costs** | Taskaat project and tasks per option, time codes per item, annex on the deal and in the customer area, instalment invoices, the won prompt; the 24-month running costs, tier picking, growth chart | 0–1 |
| **P6 Guided setup** | A template's questions (single or several answers, each adding or removing options, with an optional short animation per question from the brand team), shown to staff or sent to a customer as a link | 1 |

About 7–8 migration numbers in all, asked for at PR time (380 is already used on develop; the next free is 381 or later), and one SDK minor per phase (next about 1.185). P2 can start alongside P1; P3 needs P2; P4 needs P1 and P3; P5 needs P3.

**Changed while building (3 December 2026).** The report sources (time entries, proposals) move from P1 and P3 to P4, where the numbers they show come together. A sent proposal needs an approved rate, so `prop_rates` and approving a typed rate come with P3, and P4 adds working it out. The number (`PRP-0042`) is taken when a proposal is first sent, so dropped drafts leave no gaps. Yearly care is worked out per phase, because each phase is its own contract. Running costs on a proposal take the largest quantity any option needs for a subscription (one server serves them all) and add up what is priced by use (messages). P3 comes as several pull requests: the server, the PDF and the customer's answers, the builder, the customer's page, and Suggestions.

**P4, changed while building (3 December 2026).** The rate uses whole months that have ended, the last six unless a person picks others (24 at most). Costs come from the profit and loss, so a year's closing entry does not empty them. The books do not say which costs are passed on to customers, so a person unticks those accounts; running costs start ticked and cost of sales does not. The margin has no default and must be typed; the step starts at half a unit (JOD 0.500). Seeing the working needs access to the books as well, because it shows salary totals; everyone else who may read proposals sees only the rate. Approving a rate worked out from real hours locks that period's time; an estimated rate locks nothing. The monthly look runs on the fifth, skips a period with under 100 billable hours, a move of 5% or less, and months a person already decided. Each accepted option gets its time code on acceptance, in P4 rather than P5, because Calibration needs it; P5 links the code to its Taskaat task. An option counts as finished when its time code is closed and something was logged to it; until P5 closes it with the task, a person marks it as finished. "Not now" on suggested hours holds until another project finishes. An agent that suggests a rate or hours goes through Ask first like any other write, so there is no separate endpoint for it and no agent column.

**P5, changed while building (3 December 2026).** The share paid on accepting is a number on the template and the proposal, half by default; the rest is paid on delivery. The payment line is written from it unless a person writes their own. Turning a phase's quote into an invoice makes one draft for each part, and marking the phase as delivered dates the second one that day. It can be taken back while that invoice is a draft. Credits for earlier work now wait until every part is paid. The worker makes the Taskaat project and tasks right after a phase is accepted, tries again for three days, and leaves the rest to a person with **Make tasks**; what stopped it shows on the proposal. An option's time code closes when its task is done in Taskaat, looked at once an hour; an option a person opens again stays open until its task is finished anew. A change request starts with no options, keeps the customer and the deal, and adds its sections to the same project. The deal's owner is asked once, however many phases were accepted. Sizes are picked only where a person typed what they expect, counted as the price book counts it; otherwise the size an option names is used. Growth is one number for the whole proposal, at most 30% a month. A yearly price is counted in full when the year starts, and again on moving to a larger size. A provider's price nobody knows stays out of the sum, and the sum says so. A proposal sent before this keeps its running costs without months. In the customer area a proposal is read and answered as on its link, with who was signed in kept on the acceptance. Bills lists its phases by the proposal's name, and a phase's quote cannot be answered on its own there.

**P6, changed while building (3 December 2026).** A template has up to 20 questions with up to 12 answers each; an answer may add options, take them out, or change nothing. The template's usual options come first, then the answers in order, so a later answer wins over an earlier one. A question can be left out if the template says so. Staff answer while starting the proposal, send the questions to the customer, or start without them. The customer's link is `/proposal-questions/{token}`: no sign-in, the workspace's brand, no prices, stored as a hash, and it works for 14 days. It is answered once, with a name and an optional note, and makes a draft for the person who sent it, who finds it in Waiting for you. Nothing is sent or ordered by answering. If the questions changed while the customer was answering, the page shows them as they are now. A new link stops the old one, and **Withdraw** stops it for good. The draft keeps the questions and answers as they were worded, and names any option that could not be added. Animations are a list in the web app that is empty until the brand team's files arrive; a question without one shows its words alone.

**Accepting, as built (WHIT-1480).** What proves an acceptance is kept as one record and sealed with the instance's signing key, so a later change shows: the name, the words ticked, the time, the hash of the address, the hash of the PDF, and a hash of the phase's scope, prices and terms. **Ask for a signature** adds a signature drawn on the customer's page to that record. It does not open `SigningService`, which needs someone signed in, and the customer has only a link; company stamps on the customer's side wait for that too. The customer's links are `/proposal/{token}` to answer and `/proposal-scope/{token}` for the QR. If the PDF or the email can't be made, the proposal still goes out and the answer says which of them was made. PDFs are printed by the document templates `proposals.proposal.en`, `.ar` and `.both`, seeded the first time and editable like any other.

## 13. Questions for the owner (answered 2 December 2026)

The owner answered **"Accept all (Recommended)"**, so each recommendation below is the decision. Renaming agents' proposals to Suggestions (Q1) ships with P3, when the word Proposal first appears on screen.

1. **What do we call it?** "Proposal" already names agents' proposals on Approvals. **Recommended:** keep **Proposal / عرض مشروع** for this feature, and rename agents' items on screen to "Suggestions / اقتراحات" in the same release. Alternatives: call this **Project quote / عرض سعر مشروع** and leave agents' proposals alone; or **Estimate / تقدير**, which sounds non-binding to customers.
2. **Where does the time log live?** **Recommended:** a **minimal time log in core now** (section 6: codes, entries, My time, a timer), because the rate and the calibration need real hours; budgets and time billing stay in L7 Projects. Alternatives: design L7 Projects first and build proposals after it (slower, but one design); or read time from Taskaat once Taskaat has time tracking (depends on another product's roadmap).
3. **Is each phase accepted on its own?** **Recommended:** **yes**: one quote per phase, accepted, annexed and invoiced on its own, as the terms say. Alternatives: the whole proposal is accepted at once with the phases only as payment milestones; or a choice per proposal.
4. **One rate or rates per role?** **Recommended:** **one rate per catalog** from the whole business's costs and billable hours, as the example does. Alternatives: a rate per role (designer, developer) from each role's salaries and hours, which needs payroll by role (L6); or one rate per workspace for all catalogs.
5. **How does a customer accept?** **Recommended:** **typed name and tick, with time, IP hash and the PDF's hash** by default, and a per-proposal switch **Ask for a signature** that uses document signing (and a stamp) for larger contracts. Alternatives: always signing; or only the typed name.
6. **Prices older than 90 days.** **Recommended:** **warn everywhere and ask once when sending.** Alternatives: block sending until each stale price is checked again; or warn only in the price book.
7. **One language or both on the PDF?** **Recommended:** **the customer's language**, with **Both languages** as an option that prints English and Arabic side by side (a contract in Jordan is often signed bilingual). Alternatives: always both; or always the workspace's language.
8. **Where does it live, and who sees the rate's working?** **Recommended:** Sales › **Proposals** tab between Deals and Quotes; the rate's working (it shows salary totals) only for admins (`proposals:rates`) who can read the books; everyone else sees the rate. Alternatives: Proposals as its own sidebar item; or the working visible to managers too.
9. **Credits: paid in full, or accepted is enough?** **Recommended:** **accepted and paid in full**, as the example says, so credits never pay for unpaid work. Alternatives: accepted is enough (credits from day one, risk if the earlier invoice is never paid); or paid in part gives a credit in proportion.

## 14. Asks for the brand team

No card exists. Until cards arrive, screens follow section 21 and the quote screens. One ask goes to `brand-asks/brand-ask-proposals.md`: the builder (option cards, summary panel, desktop and phone), the catalog editor, the price book, the rate page with its working, Calibration, My time, the client proposal page, the PDF `TplDocProposal` with Annex A, and the guided setup with its short animations, each in English and Arabic, light and dark.

## 15. Not in scope

- Time-and-materials billing, project budgets and a project timeline: L7, its own section.
- Payroll by role (L6) and rates per role (Q4).
- Converting currencies before multi-currency accounting (A7).
- A live provider price feed and an outside e-signature service: paid integrations.
- Copying the example's code, data or customer: the catalog starts empty, with templates from the workspace templates (section 40) able to seed one.
- Plan names and prices (`[plan name]`, `[price]`).
