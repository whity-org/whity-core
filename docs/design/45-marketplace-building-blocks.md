# 45 · Marketplace building blocks: apps like delivery, classifieds and loyalty built as plugins, without changing core

**Status: decided by the owner on 2 December 2026 (WHIT-1473): "Accept all (Recommended)", every question in section 16 as recommended.** The register rows are MK.1–MK.32 (section "Marketplace building blocks"). Building starts when the owner opens a milestone lane (section 15); each lane asks the orchestrator for migration numbers and an SDK minor first.

Business model (BM.13–BM.20, 21 November 2026): everything in core is free on every plan and self-hosted; what is paid is seats, volume, and plugins that connect to outside services. In this section that means: the building blocks are core; a card gateway, CliQ, Google Maps, SMS, WhatsApp, wallet passes and ID checks are adapter plugins; delivery, classifieds, home services, recipes and professional profiles are vertical plugins. The **platform layer** itself is core and free too (Q1, decided).

The starting point is `marketplace-needs-for-whity-core.md` (2 December 2026, outside this repository). It was written while quoting one large marketplace (delivery, classifieds, home services, recipes, professional profiles) and three smaller client apps (loyalty and rentals). This section is not about that client. It asks: **what must core have so that any app of that shape is a set of plugins plus configuration, and no core change?** The test for every block below is the needs file's own rule: *if a vertical needs a core change, the primitive is missing something.*

Example data in this section uses **Example Bakery** as a vendor. Amounts are stored in minor units of their row's currency and shown in normal units (JOD 10.000), as CU.1–CU.4 require. The blocks are for any country; Jordan (JOD, 16% tax, JoFotara, CliQ) is the first market they are checked against.

## 1. What exists today: the needs file checked against the code

The needs file's "Have" column was written from notes. Each row was checked against `origin/develop` at `70e4e43b7` (2 December 2026). **Confirmed** means the claim holds; **partial** means some of it, or something close, exists; **missing** means nothing usable. Where the notes said "–" but code exists, the row says so: several rows have more groundwork than the notes thought.

### 1.1 Accounts and tenancy

| Need | Notes said | Verdict | What the code has | Files |
| --- | --- | --- | --- | --- |
| Vendors as workspaces | Workspaces, owners, @handles, roles | **Confirmed**, more than claimed | Workspaces with co-owners, @handles and per-workspace roles. Anyone can register a workspace, and with approval on it waits for tenant 0 (`RegistrationsApiHandler`). Signed-in people can create more (`WorkspaceCreator`, per-person limit). **No relation between workspaces**: `tenants` has id, name, slug, branding_host, name_language. | `src/Core/Tenant/WorkspaceOwners.php`, `src/Api/RegisterApiHandler.php`, `src/Api/RegistrationsApiHandler.php`, `src/Core/Workspace/WorkspaceCreator.php` |
| Platform owner over vendors | Operator console | **Partial** | "Operator" means acting in tenant 0. Tenant 0 lists, edits and deletes any workspace, sets plans and entitlements, approves registrations, reads every audit log. The console of section 36 is a design; `/api/usage` shows only the caller's workspace. Tenant 0 is the **installation**, not a platform: there is one per install, and a platform is a business on it. | `src/Core/Plugin/PluginOperatorGate.php`, `src/Api/TenantsApiHandler.php`, `src/Api/SubscriptionApiHandler.php`, `docs/design/36-operator-console.md` |
| One customer across vendors | Whity ID sign-in | **Partial** | One global `profiles` row per person, mapped from Whity ID by `external_identities`. A profile can be a customer (`memberships.kind = customer`, migration 222) of several workspaces, and the customer area lists them (`otherPlaces()`). Inside each workspace the customer is that workspace's own `contacts` row (`CustomerContacts::forCustomer()`). No cart, history or balance spans workspaces, and no consent model exists for sharing. | `database/migrations/028_create_profiles.php`, `src/Core/Contacts/CustomerContacts.php`, `src/Api/CustomerAreaApiHandler.php` |
| Permissions, activity log | Roles | **Partial** | RBAC with a permission registry, per-workspace roles, per-resource grants (which only widen), a customer cap (`CustomerSafeRole`). The audit log is append-only and hash-chained (migration 348) but **not every write is logged**: it is hook events plus explicit `record()` calls in 51 of 187 API handlers; contacts, accounting, inventory and CRM writes are not logged there. OU reach narrows documents and report sources only. | `src/Core/Audit/AuditLogger.php`, `src/Core/Ou/OuReachResolver.php`, `src/Core/RBAC/GrantResourceScope.php` |

### 1.2 Customer-facing shell

| Need | Notes said | Verdict | What the code has | Files |
| --- | --- | --- | --- | --- |
| Public pages and portal | Customer area | **Confirmed** for one workspace | The customer area (section 41) is built: home, bookings, bills, quote accept, receipts, messages, account, and plugin tabs through `PluginCustomerScreensInterface`. Branded public pages `/book`, `/booking`, `/chat`, `/f`, `/join`, `/quote`, `/verify`. **No browsing across workspaces.** | `src/Api/CustomerAreaApiHandler.php`, `sdk/src/Contribute/PluginCustomerScreensInterface.php`, `web/app/w/[handle]/layout.tsx` |
| Web, PWA, iOS, Android | Web, PWA, desktop | **Partial** | Per-host PWA manifest and service worker; Tauri desktop update and native PKCE sign-in (migration 357). `flutter/` holds only `whity_tokens`; section 26 is design only. Push is VAPID web push; no FCM or APNs sender. | `web/app/manifest.webmanifest/route.ts`, `web/app/sw.js/route.ts`, `src/Core/Notification/Push/PushEndpoint.php` |
| Role modes in one app | – | **Missing** | Nothing. | – |
| Deep links, share and SEO pages | – | **Partial** | Share cards (`web/lib/share-cards`) and booking-page metadata. The customer area is `noindex`; no sitemap; `/@handle` is decided (HD.5). | `web/app/book/[workspace]/layout.tsx` |

### 1.3 Catalogue, cart and orders

| Need | Notes said | Verdict | What the code has | Files |
| --- | --- | --- | --- | --- |
| Items with variants, add-ons, photos, stock, hours | Basic inventory | **Partial**, more than "basic" | Items, variants with their own SKU and price, exact units (selling by weight works: kg kept in grams), one image per item, barcodes, lots, stock levels with a `reserved` column. **No add-ons or modifiers, no gallery, no price lists** (`WorkspacePriceList` is planned in section 31, not in the SDK), **no shop opening hours** (working hours are per staff member; `TimeWindow` is accounting periods). | `database/migrations/317_create_inventory_items.php`, `docs/design/31-inventory.md`, `src/Core/TimeWindow/WindowTypeDefinition.php` |
| Cart and checkout | – | **Missing** | Every checkout in `src/` is plan or plugin-licence billing. The only customer payment step is a booking deposit (`PluginBookingPaymentInterface`). | `src/Core/Billing/External/CheckoutHandoff.php`, `sdk/src/PluginBookingPaymentInterface.php` |
| Orders with statuses | – | **Partial** | `inv_orders` has `kind`, statuses (draft, waiting_approval, approved, partly_done, done, cancelled) and `payment_status`; only purchase orders are built, sales orders are inventory P5. Quotes are built and convert to an invoice or order. **No shared state-machine helper**: each module keeps its own transitions list. | `database/migrations/321_create_inventory_orders.php`, `src/Core/Inventory/PurchaseOrders.php`, `src/Core/Sales/QuoteConversions.php` |
| Promotions | – | **Partial, platform only** | `promotions`, `promotion_plans`, `promotion_redemptions`: codes, percent or fixed, windows, caps. They discount **plans** and have no `tenant_id`, so a workspace cannot make coupons for its customers. | `database/migrations/141_create_promotions.php`, `src/Core/Promotion/PromotionEligibility.php` |

### 1.4 Money

| Need | Notes said | Verdict | What the code has | Files |
| --- | --- | --- | --- | --- |
| Payment abstraction | Whity Pay | **Partial: two seams** | (a) Core `PaymentProviderAdapter`: start a payment, store a card, read a signed webhook; only a mock and a placeholder card adapter that refuses every call (PayTabs and MyFatoorah are named candidates). (b) SDK `BillingPortal`, which Whity Pay implements: checkout, change plan, `refund()`. **No authorize, capture or hold anywhere.** Cash exists for the operator (`Billing/Cash/CashPayments.php`) and accounting payments carry a method. | `src/Core/Payment/PaymentProviderAdapter.php`, `src/Core/Payment/CardPaymentProviderAdapter.php`, `sdk/src/Billing/BillingPortal.php` |
| Ledger | Accounting basics | **Confirmed**, stronger than "basics" | Real double entry per workspace: balanced entries (checked at commit on PostgreSQL), append-only, hash-chained, reversals, monthly balances. `Money` has plus, minus, multiply and percentage but **no allocate or split**. Each workspace keeps its own books; nothing records money owed **between** parties. | `database/migrations/345_create_accounting_ledger.php`, `database/migrations/344_create_accounting_chart.php`, `src/Core/Money/Money.php` |
| Commission and payouts | – | **Partial, two narrow versions** | Affiliates: an append-only commission ledger (rate copied onto each row, clawbacks as reversals) and payouts that claim commissions exactly once; platform-level, no `tenant_id`. Staff commission per booking, booked to the journal at close. **Nothing sends money**; payouts are recorded and paid by hand. | `database/migrations/154_create_affiliates.php`, `src/Core/Affiliate/PayoutAssembler.php`, `src/Core/Accounting/CommissionBooks.php` |
| Holds | – | **Missing** | `calendar_holds` holds a time slot, not money. Booking deposits (migration 373) are taken in full. | `database/migrations/373_add_calendar_deposits.php` |
| Vendor plans | Subscriptions in Whity Pay | **Partial, installation only** | `plans` has a global `plan_key` and no `tenant_id`; `tenant_plan` is one plan per workspace set from tenant 0. A workspace cannot define plans for other workspaces. | `database/migrations/055_create_plans.php`, `src/Core/Plan/PlanService.php` |
| Invoices | Jordan 16% and JoFotara | **Confirmed; JoFotara is an interface** | `acc_invoices` with credit notes, gapless numbers, frozen when issued, `JO-GST-16` (1600 bp). Core stores the JoFotara UUID, QR and status and calls a bound `WorkspaceEInvoicing::submit()`; nothing implements it yet (a paid plugin). | `database/migrations/350_create_accounting_invoices.php`, `sdk/src/Contribute/WorkspaceEInvoicing.php`, `src/Core/Accounting/Invoices.php` |
| Stored balance | – (leave out) | **Confirmed absent** | No wallet, store credit, gift card or prepaid balance in `src`, `database` or `sdk`. | – |

### 1.5 Places and movement

| Need | Notes said | Verdict | What the code has | Files |
| --- | --- | --- | --- | --- |
| Addresses, pins, areas | – | **Partial** | One free-text `contacts.address`; invoices copy addresses as text. No coordinates, geocoding, cities or map component. | `database/migrations/261_create_contacts.php` |
| Zones and distance | – | **Missing** | `BranchZones` is time zones. No polygons, no PostGIS. | `src/Core/Calendar/BranchZones.php` |
| People who move | – | **Partial** | Staff working hours, time off and a branch per staff member; devices have `last_seen_at`. No online status, live location or shifts as such. | `database/migrations/247_create_calendar.php`, `src/Core/Calendar/Availability.php` |
| Jobs and assignment | – | **Partial** | "Anyone" bookings take the first free staff member in list order; the walk-in queue hands a waiting customer to staff; Taskaat tasks have assignees. No dispatch, offers, accept or decline, or proof. (`src/Core/Queue/Jobs` are background jobs: the word clashes, see section 3.) | `src/Core/Calendar/BookingService.php`, `src/Core/Calendar/WalkinQueue.php`, `src/Core/Taskaat/TaskPeople.php` |
| Live tracking | – | **Missing** | No websocket or SSE channel for the app; chat polls every 5 s and 15 s. SSE is used only by the MCP transport. FrankenPHP's Mercure is not configured. | `web/components/chat/chat-screen.tsx`, `src/Mcp/Transport/McpTransportHandler.php`, `Caddyfile` |

### 1.6 People talking

| Need | Notes said | Verdict | What the code has | Files |
| --- | --- | --- | --- | --- |
| Chat on orders, jobs, listings | Messages, team chat | **Partial** | Team chats link to `board`, `meeting` or `record` (`kind:id`), with photos, video and voice up to 25 MB, polls, mentions and bots. Customers are in a separate Messages conversation (one per customer). All participants are in one workspace; cross-workspace messaging is designed (section 36) but not built. | `database/migrations/253_create_team_chat.php`, `src/Core/Chat/ChatRecordAccess.php`, `database/migrations/289_one_conversation_per_customer.php` |
| Notifications | – (verify) | **Confirmed** | In-app, email and web push transports; preferences per type and channel; plugins add transports (`NotificationTransport`). No native push. | `src/Core/Notification/CoreTransports.php`, `sdk/src/Notification/NotificationTransport.php`, `database/migrations/071_create_user_notification_preferences.php` |
| SMS and WhatsApp | Planned as paid plugins | **Confirmed: the interface exists** | SDK `MessageChannel` (send, verified inbound webhook, capabilities, templates) is meant for these plugins; booking reminders already go out on any channel that is on. No provider is built; no phone one-time-code sign-in. | `sdk/src/Messaging/MessageChannel.php`, `src/Core/Messaging/MessageChannelRegistry.php`, `src/Core/Calendar/BookingTextReminders.php` |

### 1.7 Content people post

| Need | Notes said | Verdict | What the code has | Files |
| --- | --- | --- | --- | --- |
| A generic post | – | **Partial: the parts exist** | `DataType` gives lifecycle and trash to a table a plugin owns; custom fields per record type; tags. No location field, expiry, gallery or one content type. | `src/Core/DataType/DataTypeDefinition.php`, `database/migrations/263_create_custom_fields.php` |
| Search and filters | – | **Partial** | Permission-filtered substring search (`LIKE` over folded text) over documents, forms, people, OUs, items, deals, leads and plugin data types, 20 hits per type, **one workspace only**; no facets, distance, ranking or saved searches. | `src/Core/Search/SearchService.php`, `src/Core/Search/CoreSearchSources.php` |
| Reviews and ratings | – | **Missing** | "Review" means form review steps only. | – |
| Moderation | – | **Partial** | Blocking a sender per channel with `reported_spam`; agent Approvals; store marks (unverified until the Verified design). No report queue, badges or ID checks. | `database/migrations/283_create_chat_bots_and_blocking.php`, `src/Core/Plugin/StoreCatalogueEntry.php` |
| Profiles, follow, feed | whity-social (verify) | **Missing** | "whity-social" is not in this repository; section 14 is about social-media **image sizes**. Profiles are sign-in identities with no bio or follows. @handles (section 36) are the nearest public profile. | `docs/design/14-social.md`, `database/migrations/028_create_profiles.php` |

### 1.8 Growth, data, SDK and scale

| Need | Notes said | Verdict | What the code has | Files |
| --- | --- | --- | --- | --- |
| Points, stamps, referrals | – | **Missing** for customers | `Affiliate` refers **workspaces** to the installation; `Audience` is member groups for routing and permissions. | `src/Core/Affiliate/AffiliateAttribution.php`, `src/Core/Audience/ExplicitRuleResolver.php` |
| Campaigns, wallet passes | – | **Missing** | Section 36's Campaigns is the operator's, and is design only. | – |
| Reports per vendor | Dashboards (verify) | **Partial** | Report sources (printed or Excel), plugin `WorkspaceReports`, plugin dashboard widgets with a per-person layout. Every report is scoped to one workspace by its literal tenant predicate. No platform-owner view, no scheduled exports. | `src/Api/ReportsApiHandler.php`, `src/Core/Report/SpreadsheetWriter.php` |
| Power BI | OData in progress | **Designed, not built** | Section 43, decided 2 December 2026 (DF.1–DF.20). | `docs/design/43-data-feed-odata.md` |
| SDK: tables, routes, jobs, screens, events | (section 10 of the notes) | **Partial** | Own migrations (`PluginMigrationRunner`), routes, jobs and scheduled jobs, staff screens, customer screens, hooks and events, own data types with states and vetoes. **Missing:** adding states to a core state machine, new ledger flows, job and post types (none exist), declaring running costs (`Usage` reads core's fixed meters only). The PHP SDK is `sdk/src`; `packages/plugin-sdk` is the TypeScript side (blocks, client). | `sdk/src/PluginInterface.php`, `src/Core/PluginMigrationRunner.php`, `sdk/src/Usage/Usage.php` |
| Scale | Realtime, queues, search, Postgres | **Partial** | Postgres is the main database (SQLite for tests); a database `jobs` queue claimed with `FOR UPDATE SKIP LOCKED`; **no search engine, no realtime server**. | `src/Core/Queue/JobRepository.php`, `src/Database/Database.php` |

**Also there, and not in the notes:** a waitlist (`src/Core/Calendar/Waitlist.php`); chat blocks that offer bookable times, forms and payment links (`src/Core/Chat/CustomerBlocks.php`); `usage_ledger` for metered entitlements (migration 332); exchange rate and fee on each accounting payment; a time log in review (#2622, section 44 P1).

## 2. The gaps, and the rule this section follows

What is missing is not features but **five shapes core does not have**: (1) a relation between workspaces; (2) a person who is a customer of a *platform*, not of one workspace; (3) a generic, extendable state machine; (4) money owed between parties; (5) a place on a map. Everything else in the needs file (cart, jobs, posts, reviews, loyalty) is built from those five plus what exists.

**The rule.** Each block below gives its data model, API and events, what plugins can extend, and its migrations. A block is core only if at least two verticals in the needs file need it; anything one vertical needs is that vertical's plugin. Anything that calls an outside service is an adapter behind a core interface, so core runs with none installed.

## 3. Words

| On screen (en / ar) | Code | Meaning |
| --- | --- | --- |
| Platform / منصة | `platform` | A business that runs a marketplace on Whity: one owner workspace and many vendor workspaces under its rules. Not tenant 0. |
| Vendor / تاجر | `vendor` | A workspace that joined a platform. It keeps its own staff, roles, books and data. |
| Platform owner / مالك المنصة | `platform owner` | The workspace that owns a platform. Its staff act on the platform through permissions under `platform:*`. |
| Customer / عميل | `customer` | A person (`profile`) who buys or books. Inside each vendor they remain a contact. |
| Listing / عرض | `listing` | An inventory item or variant made sellable: price, photos, add-ons, availability. |
| Cart / السلة | `cart` | What a customer is about to order, from one vendor or several. |
| Order / طلب | `order` | What a customer bought from one vendor. A checkout across three vendors makes three orders. |
| Payment / دفعة | `payment intent` | One attempt to take money: authorised, captured, refunded. |
| Hold / حجز مبلغ | `authorization` | Money a card gateway reserved but did not take; captured or released later. |
| Platform ledger / دفتر المنصة | `platform ledger` | Who owes whom inside a platform: customer, platform, vendor, driver. Not the vendor's books. |
| Commission / عمولة | `commission` | The platform's share of an order, from rules. |
| Statement / كشف حساب | `statement` | A vendor's or driver's period summary from the platform ledger. |
| Payout / دفعة للتاجر | `payout` | Money the platform sends to a vendor or driver for a statement. |
| Address / عنوان | `address` | A saved place with a pin. |
| Zone / منطقة | `zone` | An area on the map where a vendor delivers or a provider works. |
| Courier, provider / مندوب، مقدم خدمة | `mover` | A person whose location matters while they work. |
| Task / مهمة ميدانية | `field job` | Work at a place: a delivery, a pickup, a home visit. Code says `field_job` because `job` already means a background job. |
| Post / منشور | `post` | Content people publish: an ad, a recipe, a profile, a job opening. |
| Review / تقييم | `review` | A rating with text and photos on any object. |
| Points / نقاط | `loyalty` | Rewards that are never money (section 11). |

Arabic is reviewed with the rest of the strings before the first screen milestone merges.

## 4. The platform layer

### 4.1 Data model

A platform is a row, not a new kind of tenant. Vendor data stays in vendor workspaces, under their own `tenant_id`. Tables that a platform owner must read across vendors (orders, ledger, posts, reviews) carry a second column, `platform_id`, and are listed in a new registry, `PlatformSharedTables`.

| Table | Holds | Key columns |
| --- | --- | --- |
| `platforms` | One per platform | `id`, `owner_tenant_id` (unique), `handle`, `name` (LocalizedText), `status` (draft, live, paused), `join_mode` (closed, approval, open), `currency`, `settings` json |
| `platform_vendors` | Membership of a vendor workspace | `platform_id`, `tenant_id`, `status` (applied, approved, suspended, left, refused), `plan_id`, `category_ids`, `applied_at`, `decided_at`, `decided_by_profile_id`, `reason`. Unique (`platform_id`, `tenant_id`) |
| `platform_rules` | Platform-wide rules | `platform_id`, `key`, `value` json, `effective_from`. Append-only: a change is a new row, so a past order can show the rule that applied |
| `platform_plans` | Plans a platform sells to its vendors | `platform_id`, `key`, `name`, `price_minor`, `currency`, `interval`, `limits` json, `commission_rule_id` |
| `platform_categories` | The platform's browse tree | `platform_id`, `parent_id`, `key`, `name` LocalizedText, `sort` |
| `platform_applications` | A vendor's sign-up answers | `platform_vendor_id`, `form_submission_id`, `verification_request_id` |

**As built (MK1, WHIT-1519).** Eight differences from the table, none of which changes what people see:

- `platforms` has no `handle` column. A platform is found at its owner workspace's @handle, so there is one set of handles, a renamed workspace keeps its links, and nobody can take a name by starting a platform.
- `platform_vendors.status` also has `invited`, which closed sign-up needs. An invitation holds no place, so it can't keep a workspace off another platform.
- `platform_applications` also carries `platform_id`, `tenant_id`, the answers to plugins' questions and how it was decided. `verification_request_id` comes with MK12, with a real foreign key.
- A workspace joins an open platform at once only the first time. One that left, was refused or was removed applies and waits for a person, so leaving is no way out of a suspension. Whoever joins an open platform starts on no plan: the standard commission and no limits.
- A decision names the application it is about, so a vendor that takes its application back and sends another is never approved on the first one. Where the platform has a sign-up form, nobody applies without it.
- The commission of a plan or a vendor is kept in `platform_rules` too (`commission.plan.<id>`, `commission.vendor.<id>`), so a past order can show which one applied.
- A platform's owner sells its plans through an optional interface beside `BillingPortal` (`SellerCheckout`), because a new parameter on `startCheckout` would break every portal there is. What a vendor pays is in `platform_subscriptions`. Not paying takes nothing away by itself.
- The agents' toolset is `core.marketplace`: `core.platform` is the operator's. Joining, accepting and leaving are not in it.

**A workspace joins at most one platform** in the first version (Q10). The platform owner's own workspace may also sell, as a vendor of its own platform.

**Tenant isolation.** Every query still carries a literal predicate. A vendor reads with `tenant_id = :tenant_id`. A platform owner reads shared tables with `platform_id = :platform_id`, and only tables in `PlatformSharedTables` accept it; the tenant-predicate guard learns that second form and refuses it anywhere else. `CrossTenantRejectionRealEngineTest` gains a vendor-of-another-platform case for each shared table.

**What a platform owner sees** (MK.4): the vendor's name, @handle, status, plan, its platform orders, its platform ledger and statements, its posts and reviews on the platform, and the totals those make. **Never** the vendor's own books, contacts, staff, chats or anything sold outside the platform. A vendor's staff never see another vendor.

### 4.2 Vendor sign-up and approval

1. A person opens `/@platform/sell` (a public page in the platform's brand) and signs in with Whity ID.
2. They create a new workspace or pick one they own; the platform's sign-up form (a core form, section 22) collects what the rules ask, and verification (section 10.4) if the rules require it.
3. `join_mode`: **approval** puts a row in `applied` and an item on the platform owner's **Waiting for you**; **open** approves at once; **closed** accepts invitations only.
4. Approving sets the plan, the categories and the commission, and starts the vendor's platform plan through the gateway (section 7). Refusing records a reason the applicant sees.

### 4.3 Platform-wide rules and plans

Rules are typed keys with defaults, registered by core and by plugins (`Contribute\PlatformRulesInterface`). Core rules: `commission.default`, `vendor.verification.required`, `orders.auto_accept_after_minutes`, `orders.cancel_window_minutes`, `payouts.schedule` (weekly, monthly), `payouts.min_minor`, `customers.share_contact_on_order` (section 5.3), `reviews.require_purchase`, `posts.require_approval`. A delivery plugin adds `delivery.base_fee`, and so on.

Platform plans are sold through the same subscription path a workspace already uses with Whity Pay, with the **platform owner** as seller. That needs `BillingPortal` to accept a seller tenant other than tenant 0 (additive: a `sellerTenantId` on `startCheckout`). Plan limits are read by a new `PlatformEntitlements` that sits beside installation entitlements; neither can raise the other.

### 4.4 API and events

- `GET/POST /api/platform` (the owner's settings), `/api/platform/vendors` (list, approve, refuse, suspend, set plan), `/api/platform/rules`, `/api/platform/plans`, `/api/platform/categories`, `/api/platform/reports/{key}`.
- Vendor side: `GET /api/platform/membership`, `POST /api/platform/leave`.
- Public: `GET /api/public/platforms/{handle}` (name, brand, categories, open for sign-up).
- Permissions: `platform:read`, `platform:vendors`, `platform:rules`, `platform:money` (owner workspace); `platform:membership` (vendor).
- Events: `platform.vendor.applied`, `.approved`, `.refused`, `.suspended`, `.left`; `platform.rule.changed`. Filter hook `platform.vendor.approving` may veto (a plugin checks a licence was uploaded).
- MCP: toolset `core.platform`; approving a vendor and changing commission are tier 2 under Ask first.

### 4.5 Plugins can

Add rules (typed, with defaults), add sign-up questions, add vendor categories' fields, veto approval, add platform report sources, and add screens to the platform console (`Contribute\PlatformScreensInterface`).

### 4.6 Migrations

2: `platforms`, `platform_vendors`, `platform_rules`, `platform_categories`, `platform_applications` (one); `platform_plans` plus the `platform_id` column registry (one).

## 5. One customer account across workspaces

### 5.1 Data model

The person is already one `profiles` row. What is added is the platform's view of them and their consent.

| Table | Holds | Key columns |
| --- | --- | --- |
| `platform_customers` | A person's membership of a platform | `platform_id`, `profile_id`, `joined_at`, `marketing_consent_at`, `share_consent` (section 5.3), `status` (active, blocked) |
| `customer_consents` | Every consent given or withdrawn, append-only | `profile_id`, `scope` (platform id or tenant id), `purpose` (fulfil, marketing, profile_share), `granted` bool, `at`, `text_version` |

Inside each vendor the customer is still that vendor's `contacts` row, found or made by `CustomerContacts::forCustomer()` when they first order, and linked by `profile_id`. Nothing about CRM or accounting changes.

### 5.2 What spans vendors

- **Cart** (section 6.3): one cart per customer per platform, lines from many vendors.
- **Order history**: orders carry `customer_profile_id` and `platform_id`, so "My orders" is one query on a shared table.
- **Loyalty**: a platform programme's balance (section 11) is one ledger per customer per platform.
- **Addresses** (section 8.1): a customer's own address book belongs to the profile, not to a vendor.

### 5.3 Data-sharing rules (Q4)

| Who | Sees about a customer | When |
| --- | --- | --- |
| The customer | Everything about themselves, across vendors | Always; export and delete from Account |
| A vendor | Name, phone, the delivery address and notes of **their own orders** | From placing to 30 days after the order closes (purpose **fulfil**, needed to deliver, no consent box) |
| A vendor | The customer as a contact in their CRM, for marketing | Only with consent to that vendor (purpose **marketing**, per vendor) |
| The platform owner | Name, contact details, orders, reviews, loyalty on the platform | Purpose **fulfil** for support, as the platform's terms say |
| Another vendor | Nothing | Never, not even that the person exists |
| Agents | What the person acting could see | The agent never widens access |

Withdrawing consent stops new sharing; it does not delete a vendor's invoices (tax law keeps them).

### 5.4 API, events, plugins, migrations

- `GET /api/me/platforms`, `/api/me/orders` (across vendors), `/api/me/consents` (list, grant, withdraw), `/api/me/export`.
- Events `customer.joined_platform`, `customer.consent.changed`.
- Plugins can declare a consent purpose (`Contribute\ConsentPurposesInterface`) and must check it through `Consents::allows()` before using data for it.
- Migrations: 1 (`platform_customers`, `customer_consents`).

## 6. Selling: catalogue, cart, orders

### 6.1 The catalogue on top of inventory

A listing makes an existing `inv_items` item or variant sellable. Stock, units, SKUs and costs stay in inventory (section 31); nothing is copied.

| Table | Holds | Key columns |
| --- | --- | --- |
| `cat_listings` | A sellable item | `tenant_id`, `platform_id` null, `item_id`, `variant_id` null, `names`/`description` LocalizedText null (the item's own when null), `price_minor`, `currency`, `tax_code`, `status` (draft, live, hidden, sold_out, or a plugin's), `sell_by` (unit, weight), `min_steps`, `max_steps`, `when_out` (ask, similar, refund), `pricing_key` null (a plugin's rule), `category_id`, `position`, `published_at`, `archived_at` |
| `cat_categories` | The menu's headings | `tenant_id`, `names`, `position` |
| `cat_media` | Photos per listing | `listing_id`, `stored_file_id`, `position`, `alt` LocalizedText |
| `cat_addon_groups` | Add-ons and choices, shared by the workspace's listings | `tenant_id`, `names`, `currency`, `min_choices`, `max_choices` null |
| `cat_listing_groups` | Which listing asks which group | `listing_id`, `group_id`, `position` |
| `cat_addons` | One choice | `group_id`, `names`, `price_minor`, `variant_id` null and `variant_steps` (to take stock), `is_default`, `available` |
| `opening_hours` | Weekly hours and dates that differ, for the workspace, a branch or a listing | `tenant_id`, `subject_type` (workspace, ou, listing; zone with MK6), `subject_id`, `weekday` or `on_date`, `opens`, `closes` (both null: closed that date), `note` |

Built in MK3 with three changes from the first draft: categories are their own table, add-on groups are always shared, and "what may replace it" is one column (`when_out`) instead of `cat_substitutions`. Video waits for a need.

`opening_hours` is generic (MK.8): a shop's hours, a listing's breakfast-only window and a zone's delivery hours are the same table. Price lists come from inventory's planned `WorkspacePriceList` and are used, not reinvented.

### 6.2 Promotions

Workspace and platform promotions are one engine. The existing `promotions` tables stay for installation plans; the engine is extracted to `PromotionRules` and a new tenant-scoped set reuses it.

| Table | Key columns |
| --- | --- |
| `promo_rules` | `tenant_id` (the owner: a platform's own rule belongs to the platform's workspace), `platform_id` null, `kind` (code, automatic, free_delivery, sponsored), `names`, `code` null, `percent_bp` or `amount_minor`, `currency`, `applies_to` json (listings, categories, first order, plugins' conditions; vendors come with platforms), `min_subtotal_minor`, `starts_at`, `ends_at` (exclusive), `max_uses`, `max_per_customer`, `funded_by` (vendor, platform, split) and `vendor_share_bp`, `paused` |
| `promo_redemptions` | `rule_id`, `subject_type` and `subject_id` (`order`, or a plugin's `rentals.booking`), `profile_id`, `contact_id`, `guest_hash`, `amount_minor`, `currency`, `voided_at` |

Built in MK3. A use names what was bought rather than an order, so bookings count too and MK4 adds nothing to the table. On one order at most one promotion takes money off and one pays for delivery, whichever takes most off; a typed code wins a tie.

`funded_by` is what makes the ledger right: a platform coupon is the platform's cost, not the vendor's (section 7.3). **Sponsored places** are a promotion of kind `sponsored` that the search index (section 10.2) ranks first and labels **Sponsored / مُموَّل**.

### 6.3 Cart and checkout

| Table | Key columns |
| --- | --- |
| `cart_carts` | `profile_id` or a guest token hash, `platform_id` null or `tenant_id`, `fulfilment` (delivery, pickup, on_site), `address_id`, `scheduled_for` null, `expires_at` |
| `cart_lines` | `cart_id`, `tenant_id` (the vendor), `listing_id`, `qty` (exact decimal for weight), `modifiers` json, `note`, `price_snapshot_minor` |

Checkout (`POST /api/checkout`): price every line again, apply promotions, ask the zone (section 8.2) for fees and whether each vendor delivers there, then in one transaction create one `ord_orders` row per vendor under one `ord_checkouts` row and one payment intent for the total (section 7.1). Stock is reserved (inventory's `reserved` column) and released if payment fails or expires.

### 6.4 Orders and the state machine

| Table | Key columns |
| --- | --- |
| `ord_checkouts` | `platform_id` null, `profile_id`, `payment_intent_id`, `total_minor`, `currency` |
| `ord_orders` | `tenant_id`, `platform_id` null, `checkout_id`, `contact_id`, `customer_profile_id`, `number` (gapless per vendor), `state`, `fulfilment`, `address_snapshot` json, `scheduled_for`, `subtotal_minor`, `discount_minor`, `fees_minor`, `tax_minor`, `tip_minor`, `total_minor`, `currency`, `placed_at`, `closed_at` |
| `ord_lines` | `order_id`, `listing_id`, `item_id`, `variant_id`, `title_snapshot`, `qty`, `unit_price_minor`, `modifiers` json, `tax_code`, `line_total_minor` |
| `state_changes` | Every subject's history in one table (built in MK3, it replaces the `ord_transitions` this row first named): `tenant_id`, `platform_id` null, `subject`, `subject_id`, `from_state`, `to_state`, `by_kind` (person, customer, system), `profile_id`, `agent_id`, `reason`, `created_at`. Append-only |

**The state machine is a core service, not an order feature** (MK.10). `StateMachines` holds definitions keyed by subject (`order`, `field_job`, `post`, `review`); each definition has states, transitions, who may make each, and guards. Core's order machine:

```
draft → placed → accepted → preparing → ready → completed
           ↘ rejected     ↘ cancelled (before ready, within the window)
completed → refunded | partly_refunded
```

A plugin **adds** namespaced states and transitions between existing ones; it never removes core's. Delivery inserts `ready → delivery.assigned → delivery.picked_up → delivery.on_the_way → completed`. A plugin's states are a detour on a step core has: it can't skip one, and core's own steps stay open from the state the detour began at, so a record is never stuck when the plugin is turned off. Every transition writes `state_changes`, fires `order.transitioning` (filter, may veto with a reason) and `order.transitioned` (event, with `.async` twin in the webhook catalogue). Existing per-module transition lists (forms, purchase orders, quotes) can move onto it later; nothing forces them.

**Inventory sales orders.** Section 31 plans sales orders as `inv_orders` kind `sale` (P5, not built). This section proposes that P5 builds them as `ord_orders` with fulfilment `stock`, and `inv_orders` stays purchase orders (Q5).

### 6.5 API and events

- `/api/catalogue/listings` (CRUD, media, modifiers), `/api/opening-hours`, `/api/catalogue/promotions` (`/api/promotions` is the operator's, on plans), `/api/cart`, `/api/checkout`, `/api/orders` (list, get, transition, refund), `/api/me/orders`.
- Public: `/api/public/menu/{workspace}` (the pattern booking and the help centre use), `/api/public/platforms/{handle}/browse`.
- Permissions: `catalogue:read/write`, `orders:read/write/refund`, `promotions:read/write`.
- Events: `catalogue.listing.published`, `cart.checked_out`, `order.placed`, `order.transitioned`, `order.refunded`. Filter hooks `order.transitioning`, `checkout.pricing` (a plugin adds a fee line, such as a bag fee).

### 6.6 Plugins can

Add order states and transitions; add checkout fee lines; add fulfilment kinds (`table_service`, `rental_return`); add listing fields (custom fields, record type `listing`); add promotion conditions; contribute a pricing rule for rentals (price per day) through `Contribute\ListingPricingInterface`.

### 6.7 Migrations

4: catalogue (`cat_*`, `opening_hours`); promotions (`promo_*`); cart (`cart_*`); orders (`ord_*`).

### 6.8 Sections and add-on groups from plugins (WHIT-1578, SDK 1.208)

**The gap.** `Catalogue\Listings` (SDK 1.196) makes and changes listings, and a listing already takes `category_id` and `addon_group_ids`. But a plugin can't make the sections or the add-on groups those ids point at, so a menu brought in from a till (Foodics, from the Almolakhas modules) arrives flat: every listing without a section and without its choices. The tables and the routes are there since MK3 (`cat_categories`, `cat_addon_groups`, `cat_addons`, `cat_listing_groups`; `/api/catalogue/categories`, `/api/catalogue/addon-groups`); only the SDK is missing.

**What is added.** Two host services, resolved from the container like `Listings`, in the workspace the call runs in:

| Service | Calls | Does what |
| --- | --- | --- |
| `Catalogue\Sections` | `list()`, `get(id)`, `create(data, actingProfileId)`, `update(id, changes, actingProfileId)`, `delete(id, actingProfileId)` | The menu's headings, in order. `data`: `name` (text or by language). `changes`: `name`, `position` (0 first; the others move along). Deleting keeps its listings, without a section. |
| `Catalogue\AddOnGroups` | the same five | Shared groups of choices. `data`: `name`, `min_choices`, `max_choices` (null: no limit), `choices` [{`name`, `price_minor`, `variant_id`, `variant_quantity`, `is_default`, `available`}]. In `changes`, `choices` is the whole list: one with an `id` changes, one without is added, one left out goes. Deleting takes it off every listing. |

Each returns value classes, `Catalogue\Section` and `Catalogue\AddOnGroup` with its `Catalogue\AddOn` choices, in the API's form. **Attaching a listing** stays where it is: `Listings::create()` and `update()` with `category_id` and `addon_group_ids` (the whole list, in order). Nothing new there.

**Rules, the same as the routes.** Reads are not permission-checked (show a person only what `catalogue:read` lets them see). Every write acts as `$actingProfileId`, an active member who holds `catalogue:write`, and calls the very service the routes call, so limits and checks can't differ (50 choices, 20 groups per listing, prices from 0, an add-on group's currency is the workspace's). Refusals are `CatalogueRejected` with the reasons it has (`no_workspace`, `forbidden`, `not_found`, `invalid` and its `field`); an id from another workspace is `not_found`. Absent (null from the container) on a host older than 1.208.

**Bringing a menu in again.** There is no "ref" column for a till's own ids: the plugin keeps its own map from the till's ids to ours, as it already does for listings, and calls `update()` for what it has seen before. That keeps the change additive (no migration) and leaves one place, the plugin, that knows the till. If a second importer needs the same map, a `ref` per plugin on `cat_categories` and `cat_addon_groups` is the next step, as its own ticket.

**For tests.** `Testing\FakeSections` and `Testing\FakeAddOnGroups` keep them in memory. `Testing\FakeListings::useAddOnGroups()` lets a fake listing's `addon_group_ids` turn into its `addOns`, so an importer can be tested end to end without a host. A contract test runs the fakes and core's own services against the same promises.

**Not in this step.** Photos and opening hours from a plugin, events when a section or a group changes, and agents: they already reach both through the `core.catalogue` MCP tools.

## 7. Payments

### 7.1 The gateway interface and payment intents

One interface for taking a customer's money, `Whity\Sdk\Payments\PaymentGateway` (MK.12):

```
key(), label(), capabilities(): GatewayCapabilities   // cards, saved cards, holds, partial capture, partial refund, redirect, push payment, currencies
createIntent(IntentRequest): IntentResult            // amount, currency, capture: now | later, return URLs, reference
capture(intentRef, ?amountMinor), void(intentRef), refund(intentRef, ?amountMinor, reason)
status(intentRef): IntentStatus
receive(tenantId, rawBody, headers): GatewayEvent[]  // signed webhooks, verified by the adapter
```

| Table | Key columns |
| --- | --- |
| `pay_intents` | `tenant_id` (the seller: vendor or platform owner), `platform_id` null, `gateway`, `gateway_ref`, `subject_type`/`subject_id` (checkout, booking, invoice), `amount_minor`, `captured_minor`, `refunded_minor`, `currency`, `state` (created, requires_action, authorised, captured, partly_refunded, refunded, voided, failed, expired), `capture_by` |
| `pay_events` | `intent_id`, `type`, `gateway_event_id` (unique, for idempotency), `payload_hash`, `at` |
| `pay_refunds` | `intent_id`, `amount_minor`, `reason`, `by`, `gateway_ref`, `state` |

**How it fits the two seams that exist.** Core's `PaymentProviderAdapter` was written for the installation's recurring card; it stays for that. `BillingPortal` stays for subscriptions. `PaymentGateway` is for a workspace taking money from **its** customers, and Whity Pay implements it for Stripe, Polar and Paddle as one more contract. Booking deposits (`PluginBookingPaymentInterface`) become a payment intent with subject `booking`; the old interface keeps working and calls the new one underneath (section 15).

**Adapters** (paid, outside services): a Jordanian card gateway (Q2), CliQ, and the existing Whity Pay. **Cash on delivery** is built into core: it is not an outside service. A cash intent is `authorised` when the order is placed and `captured` when the courier or the shop marks it paid; the ledger then records who holds that cash (section 7.3).

**CliQ** is a push payment: the customer sends money to an alias from their bank app. The adapter shows the alias and a reference and keeps the intent at `requires_action` until the bank's notification or a person confirms it against the statement. It has no holds and no refunds through the rail; refunds are a manual bank transfer recorded on the intent.

**Built in WHIT-1518 (MK5).** What the points above left open, and where the build differs:

- The screens call it **Takings** (Arabic **المقبوضات**), a tab in Money, because Payments there is what people record by hand. Ways to pay are in Money settings.
- The workspace chooses one gateway for booking deposits, taken when they book or reserved until the visit. With none chosen, `PluginBookingPaymentInterface` works as it did. It does **not** call the new interface underneath: that plugin already took the money its own way, so its deposits have no intent. Whity Pay gives a gateway as well, and a workspace moves by choosing it.
- A deposit's hold is captured when they came, missed it or cancelled late, and voided when it is cancelled in time. A refund of money that was taken still needs a person's press (AP.26).
- A payment of another amount or currency, or one that came too late, is never counted toward what it was for; a person decides.
- A repeated refund keeps its key. An unanswered one is asked again for 20 hours, then a person says what happened.
- `platform_id` is there and empty until the platform layer (MK1). Captured payments don't make `acc_payments` yet (section 15.2), and plugins can't ask for a payment through the SDK yet.

### 7.2 Capture later

For "pay after the job": the intent is created with `capture: later`, and the gateway authorises. The order or field job's state machine captures on `completed` (or on the customer's confirmation, when the rule `payments.capture_on` says so), and voids on `cancelled`. A job that runs past the gateway's hold window (often 7 days for cards) is captured as agreed or re-authorised; core warns a day before. Gateways without holds (CliQ, cash) cannot be chosen for capture-later orders; checkout hides them.

"Release to the vendor on confirmation" is **not** a hold of the customer's money. It is the ledger keeping the vendor's share `pending` until confirmation, then `available` for payout (section 7.3).

### 7.3 The platform ledger

Each workspace's books (section 32) stay as they are. The platform ledger is a sub-ledger of **who owes whom** inside a platform, double entry, append-only and hash-chained like `acc_entries`.

| Table | Key columns |
| --- | --- |
| `ldg_accounts` | `platform_id`, `party_type` (platform, vendor, mover, customer, gateway, tax), `party_id`, `kind` (receivable, payable, revenue, cash_held, pending, available), `currency` |
| `ldg_entries` | `platform_id`, `flow` (a registered key), `subject_type`/`subject_id`, `occurred_at`, `prev_hash`, `hash` |
| `ldg_lines` | `entry_id`, `account_id`, `debit_minor`, `credit_minor`. Balanced per entry, checked at commit |
| `ldg_commission_rules` | `platform_id`, `scope` (default, plan, category, vendor), `scope_id`, `percent_bp`, `fixed_minor`, `min_minor`, `max_minor`, `base` (subtotal, subtotal_after_vendor_discounts, delivery_fee), `effective_from` |

**Flows** are named posting recipes. Core registers `order.captured`, `order.refunded`, `order.cash_collected`, `tip.added`, `payout.paid`, `promotion.funded`. An order of JOD 10.000 at Example Bakery, 15% commission, a JOD 1.500 delivery fee to the courier, captured by card (amounts in JOD):

| Account | Debit | Credit |
| --- | --- | --- |
| Gateway receivable | 11.500 | |
| Example Bakery, pending | | 8.500 |
| Platform commission revenue | | 1.500 |
| Courier, pending | | 1.500 |

`Money::allocate()` (largest remainder, never losing a fils) is added for every split. Plugins register their own flows (`Contribute\LedgerFlowsInterface`: a rentals plugin adds `deposit.held`, `deposit.returned`) with a test that each flow balances.

**Into the books.** A vendor's statement (section 7.4) posts one summary entry into the vendor's own accounting books; the platform owner's commission invoices go out from `acc_invoices` in the owner's workspace, with 16% sales tax on the commission and JoFotara through the e-invoicing plugin.

### 7.4 Statements and payouts

| Table | Key columns |
| --- | --- |
| `ldg_statements` | `platform_id`, `party_type`, `party_id`, `period_from`, `period_to`, `opening_minor`, `sales_minor`, `commission_minor`, `refunds_minor`, `cash_held_minor`, `closing_minor`, `state` (draft, issued), `document_id` |
| `ldg_payout_runs` | `platform_id`, `scheduled_for`, `state` (draft, approved, sent, done) |
| `ldg_payouts` | `run_id`, `statement_id`, `amount_minor`, `rail`, `rail_ref`, `state` |

The payout assembler follows the affiliate one (claims each line once, one currency, negative balances carried forward). A run is approved by a person on **Waiting for you**; an agent may only draft it (MK.17). Sending goes through `Whity\Sdk\Payments\PayoutRail` (bank transfer file, CliQ to an alias, a gateway's payout API); with none installed, the run produces a bank file and people mark each payout paid. Cash a courier holds is netted against what they are owed.

### 7.5 No stored balance

Core never holds a customer's money as a balance: no wallet, top-up, gift card or store credit (MK.16). Refunds go back to the original method. Loyalty points cannot be cashed out. A licensed wallet is possible later only as an adapter whose provider holds the money.

### 7.6 API, events, plugins, migrations

- `/api/payments/intents` (create, capture, void, refund), `/api/payments/gateways` (settings per workspace), `/api/webhooks/payments/{gateway}` (signed), `/api/platform/ledger`, `/api/platform/statements`, `/api/platform/payouts`, `/api/platform/commission-rules`; vendor side `/api/platform/my-statements`.
- Permissions: `payments:read/refund/settings`, `platform:money`, `platform:payouts:approve`.
- Events: `payment.authorised`, `payment.captured`, `payment.failed`, `payment.refunded`, `ledger.entry.posted`, `statement.issued`, `payout.sent`, `payout.paid`.
- Plugins: gateways, payout rails, ledger flows, commission bases.
- Migrations: 3 (`pay_*`; `ldg_*`; statements and payouts).

## 8. Places

### 8.1 The address book

| Table | Key columns |
| --- | --- |
| `geo_addresses` | `owner_type` (profile, contact, ou), `owner_id`, `tenant_id` null (null for a profile's own), `label`, `line1`, `line2`, `building`, `floor`, `city`, `area`, `country`, `lat`, `lng` (decimal 9,6), `accuracy_m`, `notes`, `geocoded_by`, `verified_at` |
| `geo_areas` | `country`, `city`, `name` LocalizedText, `parent_id`: the city and area lists people pick from |

Many Jordanian addresses are a pin and a description, not a street number, so the pin and the notes are the address; the lines are optional.

### 8.2 Zones and distance behind a map provider

`Whity\Sdk\Places\MapProvider`: `geocode`, `reverse`, `autocomplete`, `distanceMatrix`, `route` (distance and time), `tileConfig` (for the web and the app). Core ships **Straight line** (haversine distance, a speed setting for time, no geocoding); an **OpenStreetMap** adapter talks to a self-hosted Nominatim and OSRM; a **Google Maps** adapter is a paid plugin (MK.19). Results are cached per tenant with the provider's terms (Google forbids long caching).

| Table | Key columns |
| --- | --- |
| `geo_zones` | `tenant_id` or `platform_id`, `kind` (delivery, service), `name`, `polygon` (GeoJSON), `bbox` (four numbers for a fast filter), `fee_rules` json (base, per km, free above), `min_order_minor`, `active` |

**No PostGIS dependency** (MK.20): point-in-polygon runs in PHP after a bounding-box filter in SQL, which is enough for hundreds of zones and keeps SQLite tests working. A PostGIS index can be added later behind the same `ZoneIndex` class.

### 8.3 People who move

| Table | Key columns |
| --- | --- |
| `mv_movers` | `tenant_id` or `platform_id`, `profile_id`, `kind` (courier, provider), `status` (offline, online, busy), `vehicle`, `zone_ids`, `last_lat`, `last_lng`, `last_seen_at` |
| `mv_shifts` | `mover_id`, `starts_at`, `ends_at`, `zone_id` |
| `mv_locations` | `mover_id`, `lat`, `lng`, `at`, `field_job_id` null. Kept 30 days, then deleted (MK.21) |

Location is sent from the app only while the person is **online**, and the app says so. A mover of a platform may be shared by its vendors (the platform's fleet) or belong to one vendor.

### 8.4 Field jobs and assignment

| Table | Key columns |
| --- | --- |
| `field_jobs` | `tenant_id`, `platform_id` null, `type` (registered: `delivery`, `pickup`, `visit`), `subject_type`/`subject_id` (an order, a booking), `state`, `window_from`, `window_to`, `assignee_mover_id`, `strategy`, `price_minor` |
| `field_job_stops` | `job_id`, `seq`, `address_id`, `kind` (pickup, dropoff, visit), `arrived_at`, `done_at` |
| `field_job_offers` | `job_id`, `mover_id`, `state` (offered, accepted, declined, expired), `expires_at` |
| `field_job_proofs` | `job_id`, `stop_id`, `kind` (code, photo, signature, note), `file_id`, `code_hash` |

The job's states use the same state machine (section 6.4): `open → offered → assigned → on_the_way → arrived → in_progress → done | failed | cancelled`. **Assignment strategies** implement `Whity\Sdk\Places\AssignmentStrategy`: core ships **manual**, **broadcast** (offer to all online movers in the zone, first to accept wins) and **nearest first** (offer in order of distance, each for N seconds). A plugin adds its own (batching, skills).

### 8.5 Realtime tracking

`Whity\Core\Realtime\Hub`: publish to a topic, authorise a subscriber. The first transport is **Mercure**, which FrankenPHP already ships (Q7); topics are `field-job/{id}`, `order/{id}`, `conversation/{id}`, and a subscriber gets a short-lived token for exactly the topics it may read. Without Mercure (some self-hosted installs) the same API falls back to long polling. Chat moves from 5-second polling to the hub in the same milestone.

### 8.6 API, events, plugins, migrations

- `/api/me/addresses`, `/api/addresses` (staff, on contacts), `/api/zones`, `/api/places/quote` (fees and time for a cart), `/api/movers` (status, shifts), `/api/movers/me/location`, `/api/field-jobs` (create, offer, accept, decline, transition, proof), `/api/realtime/token`.
- Events: `field_job.created`, `.assigned`, `.transitioned`, `mover.online`, `mover.offline`.
- Plugins: map providers, job types (with their own stops and proofs), assignment strategies, zone fee rules.
- Migrations: 3 (`geo_*`; `mv_*`; `field_job_*`).

## 9. Conversations and notifications

### 9.1 Conversations on anything, across workspaces

Team chat's `link_type` widens from `board`, `meeting`, `record` to any **registered resource type** (`PluginResourceTypesInterface` already exists), so a conversation can sit on an order, a field job, a post or a booking. A conversation gains participants from other workspaces and customers:

| Change | Columns |
| --- | --- |
| `chat_participants` (new, replaces the one-workspace member list for linked conversations) | `conversation_id`, `profile_id`, `tenant_id` (whose staff they are, or null for a customer), `role` (customer, vendor, mover, platform), `joined_at`, `left_at` |

The conversation is **owned** by one workspace (the order's vendor); others take part as guests and see only that conversation. *(As built, WHIT-1594: the link is a record link, `record` and `<resource type>:<id>`, which already took any kind, so `link_type` did not need to widen. `chat_participants.tenant_id` is the owning workspace, so the tenant predicate applies as on every chat table, and "whose staff they are" is `from_tenant_id`. The owner's staff stay `chat_members`, so team chat is unchanged for them; `chat_participants` holds the guests. A guest reads from when they joined.)* When the order closes, guests can read it for 30 days and then lose it. Photos use the existing attachment policy. Phone numbers are never shown to the other side; a call button goes through a masked-calling adapter if one is installed.

### 9.2 One notification centre

It exists (in-app, email, web push, preferences per type and channel). Added: a **native push transport** (FCM for Android, APNs for iOS) for the mobile shell, as a core transport because it carries Whity's own app (MK.23); **quiet hours** per person; and **customer** notification types (order accepted, courier near) that plugins register through `PluginNotificationsInterface`. *(As built, WHIT-1594: phones are a second way out of the existing `push` channel, not a channel of their own, so every rule a browser push follows (the workspace switch, the person's choices, quiet hours, the rate limits and digest) applies to phones unchanged. `push_devices` has no tenant: a token is the person's and gets every workspace's pushes, and it is tied to the session that registered it. Quiet hours were already per person on `profiles` (WHIT-1499), so `push_devices` has no quiet-hours columns. A conversation's guests are not members of the owning workspace, so their phones are pushed directly, with their own quiet hours.)*

### 9.3 One messaging interface

`MessageChannel` already is that interface. Added, additively: **phone one-time-code sign-in** through any channel with the `otp` capability (needed for customers and couriers, who often have no email), approved **message templates** for WhatsApp, and per-tenant **cost reporting** (section 13.3). *(Decided 11 Dec 2026, WHIT-1594: phone one-time-code sign-in lives in Whity ID, not core, so there is one phone flow. Whity ID adds verified phone numbers, sign-in by code and a `phone` scope in its own ticket (WID-61); core reads the `phone_number` and `phone_number_verified` claims where it needs them. Core builds no phone sign-in.)*

### 9.4 Migrations

2: `chat_participants` and the widened link; `push_devices` for native tokens with quiet-hours columns.

## 10. Content

### 10.1 Posts

| Table | Key columns |
| --- | --- |
| `post_types` | registered in code by plugins: `key` (`classifieds.ad`, `recipes.recipe`, `network.profile`, `jobs.opening`), fields (custom-field definitions), `has_location`, `has_price`, `expires_after_days`, `moderation` (none, pre, post) |
| `posts` | `tenant_id`, `platform_id` null, `type`, `author_profile_id`, `title`/`body` LocalizedText or one language with `lang`, `fields` json, `price_minor` null, `address_id` null, `lat`/`lng`, `state` (draft, pending, published, expired, removed), `published_at`, `expires_at` |
| `post_media` | `post_id`, `file_id`, `sort`, `alt` |
| `follows` | `profile_id`, `subject_type` (profile, workspace, post_type, tag), `subject_id` |

Posts are a core `DataType`, so lifecycle and trash come from what exists; their states use the state machine. A **feed** is a query over posts from what a person follows, plus what plugins push into it (`Contribute\FeedSourcesInterface`). Profiles become public through a `network.profile` post linked to the person, not by changing `profiles`.

### 10.2 Search across workspaces

| Table | Key columns |
| --- | --- |
| `search_documents` | `tenant_id`, `platform_id` null, `visibility` (public, platform, workspace), `type`, `ref_id`, `title`, `text` (folded, Arabic-normalised), `facets` json, `lat`, `lng`, `rank_boost`, `updated_at` |
| `search_saved` | `profile_id`, `platform_id`, `query` json, `alert` (off, daily, instant), `last_run_at` |

Sources push documents on change (listings, vendors, posts, providers). `Whity\Sdk\Search\SearchBackend` has a core **Postgres** backend (full-text with `tsvector` and trigram, plus the bounding-box distance filter) and adapters for Meilisearch or OpenSearch (Q8). Today's in-workspace search (`SearchService`) keeps working and can read from the index later. Saved searches with alerts run as a scheduled job and notify.

### 10.3 Reviews on any object

| Table | Key columns |
| --- | --- |
| `reviews` | `tenant_id` (whose object), `platform_id` null, `subject_type`/`subject_id`, `author_profile_id`, `rating` (1–5), `text`, `lang`, `verified_ref` (the order or booking that allows it), `state` (published, pending, hidden, removed) |
| `review_media`, `review_replies` | photos; one public reply from the subject's owner |
| `review_aggregates` | `subject_type`, `subject_id`, `count`, `sum`, `histogram`. Updated in the same transaction |

A platform rule decides whether only buyers may review (MK.27). Reviews of a person (a courier, a provider) show only the aggregate to customers.

### 10.4 Moderation and verification

| Table | Key columns |
| --- | --- |
| `mod_reports` | `subject_type`, `subject_id`, `reporter_profile_id`, `reason`, `note`, `state` |
| `mod_actions` | `subject_type`, `subject_id`, `action` (hide, remove, warn, block, restore), `by`, `reason`. Append-only |
| `mod_blocks` | `blocker` (profile or tenant), `blocked_profile_id`, `scope` |
| `ver_requests` | `subject_type` (profile, tenant), `subject_id`, `kind` (identity, licence, business), `files`, `state` (pending, verified, refused, expired), `checked_by` (person or adapter), `expires_at` |

One **Moderation** queue on the platform owner's Waiting for you holds reports, pre-moderated posts and verification requests. A verified subject shows a **Verified / موثّق** badge with what was verified and until when. Automatic ID checks go through `Whity\Sdk\Trust\IdentityCheck` adapters (paid). An agent may suggest an action; hiding or removing is tier 2.

### 10.5 API, events, plugins, migrations

- `/api/posts`, `/api/public/posts`, `/api/follows`, `/api/feed`, `/api/search` (with `platform` and distance), `/api/me/saved-searches`, `/api/reviews`, `/api/moderation/*`, `/api/verification/*`.
- Events: `post.published`, `post.expired`, `review.posted`, `review.replied`, `moderation.reported`, `moderation.actioned`, `verification.decided`.
- Plugins: post types, feed sources, search sources and facets, review subjects, report reasons, identity-check adapters.
- Migrations: 4 (posts and follows; search; reviews; moderation and verification).

## 11. Loyalty and campaigns

| Table | Key columns |
| --- | --- |
| `loy_programs` | `tenant_id` or `platform_id`, `kind` (points, stamps), `name`, `earn_rules` json, `tiers` json, `points_expire_days` |
| `loy_accounts` | `program_id`, `profile_id`, `balance`, `tier`, `lifetime` |
| `loy_entries` | `account_id`, `kind` (earn, redeem, expire, adjust, reverse), `points`, `subject_type`/`subject_id`, `funded_by_tenant_id`. Append-only; the balance is a projection |
| `loy_rewards` | `program_id`, `name`, `cost_points`, `gives` (a promotion rule id) |
| `referral_codes` | `profile_id`, `program_id`, `code`, `reward` |

A platform programme spans vendors; **who pays for a redeemed point** is a ledger flow (`loyalty.redeemed`) with the funder recorded on each earn (MK.29). Redeeming becomes a promotion on an order, or a reward given at the counter and recorded in the ledger without an order. Never cash, store credit or a balance of money.

**Built first, for one business** (WHIT-1522): `loy_programs`, `loy_accounts`, `loy_entries` and `loy_rewards` for one workspace, with rewards at the counter. An account belongs to a contact (`contact_id`), so a customer without a sign-in collects too, and has a `code` they say or show. The tier is worked out from `lifetime` and not kept. `platform_id` and `funded_by_tenant_id` are there and unused, and `gives` comes with promotions on orders. [Loyalty](../wiki/Loyalty.md) says how it works.

**Campaigns** use `Audience` extended to customers (a segment is rules over orders, visits, points and consent), send through the notification centre and messaging channels, and require marketing consent (section 5.3). **Journeys** (birthday, lapsed for 60 days) are flows of the flows engine (L2) with a customer trigger; until L2 exists, core ships these two as fixed scheduled campaigns.

**Wallet passes** are an adapter, `Whity\Sdk\Loyalty\WalletPassIssuer` (Apple and Google, with location alerts), paid.

### 11.1 Loyalty for plugins (WHIT-1576, WHIT-1577, SDK 1.212)

A plugin that scans a customer's code, or a till connection that gives stamps for a sale, does what the counter does, through one host service, and hears what changed through events. Nothing new is stored: it writes the same `loy_entries`, through the same lock and checks as the counter (WHIT-1522), so no migration.

**`Whity\Sdk\Loyalty\Accounts`**, a host service from the container, in the workspace the call runs in:

| Method | What it does |
| --- | --- |
| `find(string $code): ?Account` | The account a customer's code belongs to, as they say or show it (any case, spaces and dashes dropped); null when it is nobody's here |
| `get(int $accountId): ?Account` | One account as it stands |
| `forContact(int $contactId): list<Account>` | A contact's accounts, one per programme they joined |
| `join(int $programId, int $contactId): Account` | Start collecting in a live programme; the same account when they already do |
| `earn(int $accountId, int $points, string $externalRef, ?int $actingProfileId = null, string $note = '')` | Add so many stamps or points |
| `earnForSpend(int $accountId, int $amountMinor, string $externalRef, ...)` | Add what a purchase earns by the programme's rule, with what the tier adds |
| `redeem(int $accountId, int $rewardId, string $externalRef, ...)` | Hand over a reward; no order is needed |
| `reverse(string $externalRef, ?int $actingProfileId = null, string $note = ''): ?Entry` | Undo the entry that reference wrote, with a new entry; null when no entry has it |

- **Every write carries the caller's `externalRef`** (up to 128 characters; a sale's or a scan's own id). The same reference again answers the entry it made, `Entry::$repeated` true, and counts nothing: a retried job or a second tap never counts twice. A reference already used for another account or kind is refused (`external_ref`). `reverse()` is idempotent too: undoing again answers the same reversal. The ledger stays append-only; nothing is changed or deleted.
- **Who acted.** `actingProfileId` null means the plugin itself (a till, a job): the entry has no person, and it may undo any entry. A person given must hold `loyalty:write` in the workspace (`not_allowed` otherwise), the entry is theirs and in their branch, and undoing follows the counter's rule: their own for a day, anyone's with `loyalty:manage`.
- **Refusals** throw `Loyalty\LoyaltyRefused` with a stable `reason`, the same codes the API answers (`not_enough`, `not_live`, `not_given`, `undone`, `used`, `expired`, `not_undone`, `not_yours`, `archived`, `external_ref`), plus `no_workspace`, `not_found`, `not_allowed` and `invalid` (with the `field`).
- **Values**: `Account` (id, programme, kind `stamps` or `points`, contact, code, balance, lifetime, `Tier` or null, the programme's `Reward`s with whether each is ready) and `Entry` (id, account, kind, points, balance after, reference, what it undoes, when, repeated).
- `Testing\FakeLoyaltyAccounts` keeps the same promises in memory; one contract test runs against it and against core on a real database.

**Events** (in `Hooks\Events` and the event catalogue, each with its `.async` twin), told after the entry is saved, for every write (the counter, the API, agents and plugins), never for a repeated reference:

| Event | When | Payload |
| --- | --- | --- |
| `loyalty.earned` | Stamps or points were added | `tenant_id`, `account_id`, `program_id`, `contact_id`, `entry_id`, `points`, `balance`, `lifetime`, `external_ref`, `acting_profile_id` |
| `loyalty.redeemed` | A reward was handed over | the same, with `reward_id`; `points` is what it cost, below 0 |
| `loyalty.reversed` | An entry was undone | the same, with `reverses_entry_id`, `reversed_kind` and `reversed_external_ref` |
| `loyalty.tier.changed` | What was collected over time moved the customer to another tier, up or down | `tenant_id`, `account_id`, `program_id`, `contact_id`, `entry_id`, `lifetime`, `tier` and `previous_tier` (each `{from, names}` or null), `acting_profile_id` |

Listeners observe: what they return is ignored, and one that fails is logged and never undoes the entry. A correction by a manager and points running out are not told in 1.212; a plugin that mirrors a balance reads `balance` from the next event or calls `get()`.

**Not in this step**: programmes and rewards written by a plugin (the API as a person does that), the events in the webhook list people choose from (`PublicEvents`), and a platform's programmes across vendors (MK14).

Migrations: 2 (`loy_*` and `referral_codes`; `camp_campaigns` and `camp_sends`).

## 12. Reports

- **Vendor reports** are today's report sources; each new block adds sources scoped by the literal tenant predicate (orders, listings, field jobs, reviews, statements).
- **Platform reports** are report sources that read shared tables with the `platform_id` predicate (section 4.1): sales by vendor, commission, payouts, field-job times, reviews.
- **The data feed** is section 43, as decided (DF.1–DF.20). This section only adds datasets through `Contribute\FeedDatasets` once F3 ships it: `Orders`, `OrderLines`, `Payments` (intents), `LedgerLines`, `Statements`, `Payouts`, `FieldJobs`, `Reviews`. A platform owner's feed key reads the platform datasets; a vendor's reads their own. Nothing in section 43 changes.
- **Scheduled exports** (CSV or Excel to email or a signed link) are part of L10 and are not designed here.

## 13. The mobile app shell

### 13.1 What it is

One Flutter app, **Whity**, built from section 26's design, with **role modes**: customer, courier, provider, vendor staff. After sign-in the app reads `/api/me/modes`: which modes this person has, in which workspaces and platforms. Someone who is both a customer and a courier switches mode from Account.

Plugins add screens without shipping Dart (MK.31). A plugin screen is **server-driven**: the same block contract the web uses (`packages/plugin-sdk` `block()`, the renderer's blocks) plus mobile blocks the shell renders natively: map with live markers (subscribed to the realtime hub), camera for proof, barcode scan, signature, location while online. A plugin declares screens per mode through `Contribute\PluginAppScreensInterface`; the shell places them as tabs or actions. Plugins that truly need native code wait for per-client builds (section 13.2).

The shell needs from core: phone one-time-code sign-in (section 9.3), a long-lived app token with refresh (the customer area's 5-minute token is not enough), native push (section 9.2), and the realtime hub (section 8.5). The client-modules audit (28 November 2026, on hold with per-client builds) found the same gaps.

### 13.2 How it fits the business-model decision

Per-client Flutter builds and source export are on hold until the owner picks A (agency, hand over the code), B (subscription, no source) or C (subscription, code as a paid upgrade). The shell avoids depending on that choice:

- **The shell itself** is one codebase in Whity's own repository, built once. That works under A, B and C.
- **White-label builds** (the client's name, icon, colours, bundle id and store account, no code changes) are configuration of the same binary, made by a build pipeline. They work under B and C as they are, and under A they are what is handed over.
- **What waits for the decision:** whether a client's build may carry **client-only native modules**, who owns the store account and signing keys, and whether source is exported. `flutter/whity_tokens` has no licence file today and must be relicensed (the audit proposes MIT) before any closed app imports it.

So the shell's first milestone (Whity's own app with role modes and server-driven plugin screens) does **not** need the decision; white-label store builds need only "who owns the store account" (Q3).

### 13.3 Running costs plugins declare

`Contribute\PluginRunningCostsInterface`: a plugin declares the meters it adds (map calls, messages, ID checks, push) with a unit and an optional price-book entry (section 44's `prop_price_entries` style), and records usage through `Usage::record()`. A **Costs** page per workspace and per platform shows them. This is what the needs file's costs page was.

### 13.4 Migrations

1: `app_tokens` (long-lived app sessions with refresh rotation), with the mode cache.

## 14. The plugin SDK guarantees

What a vertical plugin can count on, all additive in SDK 1.x (MK.32). Items marked **new** come from this section.

| A plugin can | How |
| --- | --- |
| Have its own tables, migrations, routes, background and scheduled jobs | Exists: `PluginMigrationRunner`, routes, `PluginJobsInterface`, `PluginScheduledJobsInterface` |
| Have staff screens, customer screens | Exists: `PluginFrontendInterface`, `PluginCustomerScreensInterface` |
| Have app screens per role mode | **New**: `PluginAppScreensInterface` |
| Add order, field-job and post states | **New**: `Contribute\StateMachineExtensions` |
| Add money flows to the ledger | **New**: `Contribute\LedgerFlowsInterface` |
| Add field-job types and assignment strategies | **New**: `Places\FieldJobTypes`, `Places\AssignmentStrategy` |
| Add post types, feed and search sources, review subjects | **New**: `Content\PostTypes`, `FeedSourcesInterface`, `Search\SearchSources`, `ReviewSubjects` |
| Add platform rules, sign-up questions, platform screens | **New**: `PlatformRulesInterface`, `PlatformScreensInterface` |
| Be a gateway, payout rail, map provider, search backend, identity check, wallet pass issuer, messaging channel | **New** interfaces; `MessageChannel` exists |
| Listen to and emit events | Exists: `sdk/src/Hooks/Events.php`; **new** events listed per block, each with an `.async` twin in the webhook catalogue |
| Declare running costs | **New**: `PluginRunningCostsInterface` |
| Declare consent purposes | **New**: `ConsentPurposesInterface` |

Every new interface ships with a contract test in `tests/Sdk` and a fake implementation, so a vertical's tests run without the outside service. No plugin calls core classes outside the SDK (the client-modules audit found four that do); the verticals of this section must not.

## 15. Milestones, and how today's modules move

### 15.1 Milestones

In the needs file's order. Sizes are rough: **S** about a week, **M** two to three, **L** four to six, **XL** more, for one lane. Each is useful on its own.

| # | Milestone | Useful on its own because | Size | Needs | Migrations (about) |
| --- | --- | --- | --- | --- | --- |
| **MK0** | This spec and register rows | – | – | – | 0 |
| **MK1** | Platform layer: platforms, vendors, sign-up and approval, rules, categories, the `platform_id` predicate and guard, platform console screens | A franchise or a group of shops can run under one owner and see each one's status | L | – | 2 |
| **MK2** | One customer: `platform_customers`, consents, My orders across vendors (bookings and invoices first), export | A customer of several workspaces sees everything in one place | M | MK1 | 1 |
| **MK3** | State machine service; catalogue, opening hours, promotions engine | A single shop publishes a menu with add-ons and hours, with coupons | L | – | 2 |
| **MK4** | Cart, checkout and orders (single vendor first, then several) | Example Bakery takes orders for pickup | L | MK3, MK5 | 2 |
| **MK5** (built, WHIT-1518) | Payment gateway interface, intents, capture later, cash; Whity Pay as the first gateway; booking deposits on intents | Any workspace takes card or cash; a booking deposit can be a hold | M | – | 1 |
| **MK6** | Jordanian card gateway and CliQ adapters | Local payments (paid plugins) | M each | MK5, Q2 | 0 |
| **MK7** | Platform ledger, commission rules, statements, payout runs, commission invoices | The money path of a marketplace | L | MK1, MK4, MK5 | 2 |
| **MK8** | Places: addresses, map provider (straight line, OSM), zones and fees | Delivery fees and areas for one shop | M | – | 1 |
| **MK9** | Movers, field jobs, assignment, proofs; realtime hub (Mercure) and chat on it | Delivery and home visits | L | MK8 | 2 |
| **MK10** | Conversations on any object across workspaces; native push; phone sign-in by code | Customer, vendor and courier talk about an order | M | MK1 | 2 |
| **MK11** | Posts, follows, feed; search index across workspaces; saved searches | Classifieds, recipes, profiles | L | MK1 | 2 |
| **MK12** | Reviews, moderation, verification | Trust on any platform | M | MK11 (search ranks by rating) | 2 |
| **MK13** | Mobile shell with role modes and server-driven plugin screens | Whity's own app for customers and couriers | XL | MK1; better after MK9 and MK10 | 1 |
| **MK14** | Loyalty, referrals, campaigns; wallet-pass adapter | A coffee loyalty app is configuration | M | MK2, MK7 for cross-vendor funding | 2 |
| **MK15** | Data-feed datasets for orders, ledger and payouts; running-costs page | Power BI over a marketplace | S | MK7, section 43 F3 | 0 |

About 22 migrations and one SDK minor per milestone, each asked for from the orchestrator before its PR, in merge order. MK3, MK5 and MK8 can start in parallel with MK1; MK13 can start once MK1 exists.

### 15.2 How today's verticals move onto the blocks without breaking

Nothing is moved in the same PR that adds a block. Each move is its own PR after the block is in, keeps every existing route and SDK call working, and changes no screen until it is checked.

| Module | What moves | How it stays unbroken |
| --- | --- | --- |
| **Appointments** (section 39) | Deposits become payment intents (a deposit can be a hold, MK5); "anyone" and walk-in assignment can use an assignment strategy; home visits become field jobs of type `visit` linked to the booking (MK9); reviews of staff and services (MK12). | `PluginBookingPaymentInterface` stays and calls `PaymentGateway`; `calendar_bookings` is unchanged; a booking only gains `payment_intent_id` and `field_job_id`. FTA rates and resources are untouched. |
| **CRM** (section 42) | A platform's customers appear as contacts in each vendor only per section 5.3; deals can link to a platform vendor application (the platform's own sales); conversations on deals use the widened link. | `contacts`, deals and leads keep their tables and routes; nothing is created in a vendor's CRM without consent. |
| **Inventory** (section 31) | Listings sit on items and variants; checkout reserves stock through the existing `reserved` column; P5 sales orders are built as `ord_orders` (Q5). | Items, stock and purchase orders are unchanged; `inv_orders` keeps purchase orders. |
| **Accounting** (section 32) | Statements post one summary entry into vendor books; commission invoices go out as `acc_invoices` with JO-GST-16 and JoFotara; payment intents create `acc_payments` when captured. | The ledger, chart and invoices are unchanged; the platform ledger is a sub-ledger beside them, never in them. |
| **Proposals** (section 44) | Nothing is forced. An accepted proposal phase may create an order (fulfilment `service`) for instalments; field jobs log provider time to the core time log (P1); the price book is reused for running-costs declarations (section 13.3). | `prop_*` tables stay the catalogue for priced services; listings are for goods and fixed-price services; the two never merge. |
| **Customer area** (section 41) | Gains My orders, addresses and loyalty tabs, and cross-vendor history for a platform's customer. | Existing tabs and `PluginCustomerScreensInterface` are unchanged. |
| **Messages and team chat** | Linked conversations accept guests; chat moves from polling to the realtime hub. | Polling stays as the fallback; old links (`board`, `meeting`, `record`) keep working. |

## 16. Questions for the owner (answered 2 December 2026)

The owner answered **"Accept all (Recommended)"** on 2 December 2026, so each recommendation below is the decision; the alternatives are kept for the record.

1. **Is the platform layer core or paid?**
   **Recommended:** **core and free**, like everything else (BM.13): a platform is volume, so it pays through seats (vendor staff count as seats in their own workspaces) and volume (a per-order or per-vendor meter on Whity Cloud). The paid parts are the adapters it uses (gateways, maps, SMS).
   Alternatives: a paid **Platform** add-on on Whity Cloud (self-hosted stays free, as open core requires); or core, with vendors above a number (say 10) counted as a paid volume tier.
2. **Which Jordanian card gateway first?**
   **Recommended:** decide after a two-week check of fees, holds (authorise and capture later), refunds, saved cards, payouts, sandbox, and onboarding time for a new merchant, between the two named in code, **PayTabs** and **MyFatoorah**, plus **HyperPay** and **Network International (N-Genius)**; the first to pass all of capture later, partial refund and a working sandbox wins.
   Alternatives: PayTabs now, because the code already names it; or the gateway the first paying client already uses.
3. **Does the mobile shell need the business-model decision first?**
   **Recommended:** **no for MK13**: build Whity's own app with role modes and server-driven plugin screens now, which fits A, B and C. **Yes** before any client-branded store build, for one question only: who owns the store account and signing keys. Client-only native modules and source export wait for the full decision.
   Alternatives: wait for the business model before any mobile work; or build white-label store builds now with the client owning the store account, and decide source later.
4. **Can customer data be shared across workspaces, and on what consent?**
   **Recommended:** the table in section 5.3: a vendor gets what it needs to fulfil **its own** orders without a consent box (as the platform's terms say), for 30 days after closing; marketing use needs consent **per vendor**; the platform owner sees its platform's customers for support; other vendors see nothing; customers export and withdraw from Account.
   Alternatives: one consent at platform sign-up that shares with every vendor (simpler, weaker for privacy); or nothing shared at all, every message passing through the platform (vendors cannot call a customer).
5. **One order table?**
   **Recommended:** a new `ord_orders` for everything a customer buys, and inventory's planned sales orders (P5) built on it, with `inv_orders` staying purchase orders.
   Alternatives: extend `inv_orders` with kind `sale` as section 31 planned, and add the marketplace columns there; or two tables, sales orders and marketplace orders, kept apart.
6. **Who takes the customer's money on a platform?**
   **Recommended:** **the platform owner** is the seller of record for platform orders: one payment, the ledger splits it, statements and payouts pay vendors. This needs the platform owner's own legal footing (taking money for others can need a licence), which the spec flags and Whity does not provide.
   Alternatives: **each vendor** takes its own payment through its own gateway, and the platform invoices commission monthly (no payouts, more checkouts for a multi-vendor cart); or **split payments** at gateways that support them (only some do).
7. **Realtime: Mercure?**
   **Recommended:** **Mercure**, built into FrankenPHP, with long polling as the fallback.
   Alternatives: a separate websocket server (Soketi or Centrifugo) as another container; or keep polling at shorter intervals.
8. **Search: Postgres first?**
   **Recommended:** **Postgres full-text and trigram** in core, with Meilisearch as a free first-party adapter when a platform outgrows it.
   Alternatives: Meilisearch in the default stack from day one; or OpenSearch.
9. **Maps: which adapters are paid?**
   **Recommended:** straight-line distance in core; the **OpenStreetMap** adapter free (it calls the installer's own servers, not an outside paid service); **Google Maps** paid.
   Alternatives: both adapters paid; or both free, as they only call the installer's own keys.
10. **Can a workspace sell on more than one platform?**
    **Recommended:** **one platform per workspace** in the first version; a second platform means a second workspace (it has its own @handle anyway).
    Alternatives: many platforms per workspace from the start, which makes every shared table's visibility a set, not one id.
11. **Where does the platform console live?**
    **Recommended:** in the platform owner's workspace, as a **Platform** item in Operations, shown only when the workspace owns a platform; never in tenant 0's operator console.
    Alternatives: a separate app area at `/platform`; or inside the operator console on installs that run one platform.

## 17. Register rows (decided)

Rows MK.1–MK.32 are in the decision register, section "Marketplace building blocks (decided 2 December 2026)".

## 18. Asks for the brand team

No cards exist. Until they arrive, screens follow section 21. One ask goes to `brand-asks/brand-ask-marketplace.md`: the platform console (vendors, applications, rules, money), the vendor sign-up page, a listing editor with add-ons, cart and checkout (web and phone), an order's timeline with live tracking, the courier app's job screen with proof, the moderation queue, a review card, the Verified badge, and the mobile shell's mode switcher, each in English and Arabic, light and dark.

## 19. Not in scope

- Any vertical: delivery, classifieds, home services, recipes, professional network, rentals and loyalty apps are plugins built on these blocks.
- A stored customer balance or wallet in core (section 7.5).
- Payments licensing advice; the platform owner's legal footing is theirs (Q6).
- Per-client native modules and source export (section 13.2).
- Scheduled exports and a report builder (L10).
- Plan names and prices (`[plan name]`, `[price]`).
