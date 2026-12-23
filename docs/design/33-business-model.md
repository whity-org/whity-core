# The business model: everything in core, pay for seats, volume and outside services

Status: **decided on 21 November 2026.** Register rows BM.13–BM.20 record the decisions (WHIT-1319).

## 1. The direction

Everything a business needs is in Whity Core, free, on every plan and on a self-hosted install. What is paid:

- **Usage:** more staff seats, storage, records (customers, items, invoices), messages, and API or agent usage. Free keeps a generous base, and limits only warn until paid plans charge for them.
- **Plugins that connect outside services:** payment gateways, tax authorities' e-invoicing, live bank feeds, WhatsApp, SMS and calendar sync.
- **Hosted Whity services**, which keep their own pricing: Whity ID, hosted Whity Render, Whity Cloud and dedicated hosting.

Whity Studio (theme editor, custom records, views, formulas, page builder), the former Front Office add-on (stock, purchasing, bank, ledger and reports, invoices, quotes, receipts) and accounting's multi-currency, fixed assets, budgets and consolidation are free core features.

## 2. The placement test (BM.14)

Every new feature goes into core, free, on every plan and on a self-hosted install, **unless** it is one of these:

1. **Usage.** A counted volume of something that costs Whity Cloud to run or that grows with the business: staff seats, storage, records, messages, API and agent calls. The feature itself stays free; only the volume above the base is paid.
2. **An outside service.** It talks to a service outside Whity on the workspace's behalf: a payment gateway, a tax authority, a bank, WhatsApp, an SMS gateway, an outside calendar. These are paid integration plugins. Core keeps the extension point and a manual path, so nothing in core stops working without them.
3. **A hosted Whity service.** Whity ID, hosted Whity Render, Whity Cloud, dedicated hosting. They keep their own pricing (BM.7, BM.8).

A feature is never paid for being advanced, for serving one industry, for being new, or for being a "pro" version of something free. When unsure, it goes in core. The test applies to Whity's own work; third-party publishers may still sell their plugins in the store (S.2).

Worked examples:

| Feature | Test | Placement |
| --- | --- | --- |
| Quotes, invoices, receipts, purchasing, stock | Not usage, no outside service | Core |
| Multi-currency, fixed assets, budgets, consolidation | Not usage, no outside service | Core (was the paid accounting plugin) |
| Currency rates fetched from a central bank | Talks to an outside service | A rates plugin; typing a rate by hand stays in core; one free public source is core |
| Tax-authority e-invoicing (such as JoFotara) | Talks to the tax authority | Paid integration plugin; core keeps the e-invoicing point, the fields and the Tax invoice slots (AC.22) |
| Bank statement import | A file the person uploads | Core |
| Live bank feeds | Talks to a bank or an aggregator | Paid integration plugin |
| WhatsApp and SMS reminders | Talk to Meta or an SMS gateway | Paid integration plugins; email and in-app reminders stay in core |
| Theme editor, custom records, page builder | Not usage, no outside service | Core (was Whity Studio) |
| 5,000 inventory items | Volume | Core feature; items past the base are a meter |
| A salon's walk-in queue and commission | Not usage, no outside service | Core (was part of the paid Salons plugin) |

## 3. What moves into core

The former paid feature plugins are retired in favour of core:

- **Front Office:** stock, batches, purchasing and the ledger are rebuilt by the inventory (section 31) and accounting (section 32) lanes; quotes, the 80 mm receipt, trading emails and CSV import by section 34. "Front Office" stops being a product name; its parts are features with plain names.
- **Whity Studio and the theme editor:** the theme engine (section 30), custom fields and the declarative plugin host are core; the theme editor, custom records, views, formulas and the page builder follow.
- **Whity Builder:** its editor moves into core as Studio's editor, with AI authoring as ordinary agent work counted by the agent and API meters.
- **Accounting extras:** multi-currency, fixed assets, budgets and consolidation are core accounting (section 32).
- **Salons:** the walk-in queue, commission rates, price list and onboarding are core (section 35); a per-chair price is the seat meter.

The per-workspace plugin switch (`PluginWorkspaceGate`) stays: integration and third-party plugins still turn on per workspace, and `PluginAccessInterface`, trials, grace and read-only stay in the SDK for them.

## 4. Paid integration plugins

| Plugin | Outside service | Status | Core's free side |
| --- | --- | --- | --- |
| **Whity Pay** | Stripe, Polar, Paddle with the installer's own account | Built | Mark paid by hand, cash payments, payment slots (AC.14, IV.13) |
| **JoFotara** | Jordan's e-invoicing system | **Needed.** No connector exists in any repo: Front Office only stores the UUID and QR | E-invoicing point, gap-free numbers, e-invoice fields, Tax invoice slots, retry queue (AC.22) |
| **Live bank feeds** | Banks or an aggregator | Needed (AC.16) | Statement file import and matching |
| **WhatsApp** | Meta WhatsApp Business | Needed | Email and in-app messages, one chat (UC.\*) |
| **SMS** | An SMS gateway | Needed | Email and in-app |
| **Calendar sync** | Google, Microsoft | Needed (CV.12) | Core calendar, .ics links |
| **Deposits** | Through Whity Pay | Needed; part of Pay or its own plugin | Bookings without deposits |
| **Other countries' e-invoicing** | Their tax authorities | Later | The same e-invoicing point |
| **Currency rates** | A paid rates source | Later | Typing the rate; one free public source |

These are sold through the store (S.2). On Whity Cloud the price is per workspace; on a self-hosted install, per installation licence (BM.3). Their prices stay `[price]`.

Hosted services keep their own pricing and are not plugins: Whity ID, hosted Whity Render, Whity Cloud plans, dedicated hosting (BM.7), the on-premises licence (BM.8), and the own app in the stores (M.16).

## 5. Usage meters

"Seats and volume" means core has to count each of these reliably, per workspace, with history a bill can be made from. Today only staff, customers and items are counted from real data; the rest are short-lived counters or nothing.

| Meter | Key today | How it is counted today | Free base today | What is missing |
| --- | --- | --- | --- | --- |
| **Staff seats** | `members.max` | Live count of members, not customers or service accounts; invitations count (`src/Core/Seat/SeatService.php:125-141`) | 2 in the register; not seeded in core | Agree the number; seats warn, not block (BM.17); a monthly snapshot for billing |
| **Customers a month** | `customers.per_month` | Real table `tenant_monthly_customers` (migration 242; `CustomerUsage`) | 100 (BM.3) | Agree the number |
| **Inventory items** | `inventory.items.max` | Live count of variants that aren't archived (`src/Core/Usage/PlanLimitsReport.php:119-129`) | 100 (IV.24) | Nothing; warn-only already |
| **Invoices** | none | Not counted | Suggested 50 a month (AC.29) | A key and a count once accounting A2 ships |
| **Other records** (contacts, documents, form responses, custom records) | none | Not counted; contacts are "always unlimited" (BM.3) | none | Decide which records count |
| **Storage** | `storage.quota_bytes` | **Not counted**: the key is seeded (migration 152) but nothing reads it; no total of file sizes | none | A per-workspace byte total kept as files are added and removed, and a rebuild job |
| **Messages** | `messages.outbound.per_month` | Short-lived counter, one per message queued, no split by channel (`src/Core/Messaging/MessagingService.php:430-441`) | none | A durable count per channel (email, WhatsApp, SMS); chat is not counted (`src/Core/Chat`) |
| **Agent usage** | `agents.runs.per_month` | Short-lived counter, one per agent MCP tool call (`src/Mcp/Tools/ToolsCallHandler.php:590-601`) | none (catalogue example 200) | A durable count; model tokens if Whity supplies the model |
| **API and MCP calls** | `ratelimit.rpm`, `mcp.access` | Only a per-minute rate limit; people's MCP calls are never counted | none | A durable monthly count per workspace |
| **Document renders** | `documents.render.per_day`, `per_month` | Short-lived counter; **refuses** past the limit because `meters.enforcement` defaults to `block` (`src/Core/Settings/SettingsRegistry.php:1330`) | seeded per old plan | Warn instead of refuse (BM.17); hosted Render is a service with its own price (BM.18) |
| **Owned workspaces** | `workspaces.max_owned_per_person` (a global setting, not an entitlement) | Count of owned workspaces that aren't paid for: free, trial, lapsed and closing ones. Paid ones don't count (owner, 23 December 2026, WHIT-1817) | First free, more on a trial then paid (WHIT-1203), by all owned workspaces, paid ones too | Whether this is a meter under the new model |

**The common gap: no usage ledger.** `MeterService` keeps counters in `SharedStore` keyed by window, so they vanish when the window ends. Charging for volume needs a durable, per-workspace, per-period usage table (one row per meter, workspace and period, plus snapshots for live counts like seats and items) that Billing, the limits banner (`GET /api/billing/limits`) and Whity Pay's metered lines all read. That is the first build step for meters (section 6, step 7).

**Warn, never block, until paid plans charge (BM.17, SC.14).** Two places block today and change to warn: document renders (`meters.enforcement = block` by default) and seats where `seats.enforcement = block` is set.

**Docs out of step with the code**, to fix with the meter work: `docs/wiki/Monetization-and-Metering.md` and ADR 0010 say plan values are copied onto the workspace at subscribe time, but the code reads the tier live (`EntitlementService.php`, migration 151); the wiki misses add-on packs, `MeterService`, warn-only keys, seat enforcement, customer usage, the limits API and plugin entitlements, and says there is no payment provider or `plan_prices`, which exist (migrations 140, 153).
