# Plugin SDK reference: services, contribution points, errors

One map of the `whity/plugin-sdk` surface (SDK 1.124). It covers what a plugin **calls** (host services), what it **declares** (contribution points), and what it **implements** for the host (providers). Each interface's docblock is the full contract. This page tells you which one to open.

`tests/Sdk/SdkSurfaceContractTest.php` fails when an SDK interface is named on no wiki page, so a new contract arrives with its line here or on its own page.

See also: [Plugin-Development](Plugin-Development.md) (the walkthrough), [HOOK_SYSTEM](HOOK_SYSTEM.md) (every event), [Plugin-SDK-Coverage](Plugin-SDK-Coverage.md) (what is covered and what is missing), and [Plugin-SDK-Streamline-Proposal](Plugin-SDK-Streamline-Proposal.md) (where this surface is going).

## Host services: what a plugin calls

Resolve each one with `\Whity\app(X::class)` in a route handler, an MCP tool handler or a job. The host implements them; a plugin never does.

**Which workspace.** There are three rules today:
- **current**: the workspace the request or job runs in. No argument can name another one, and without one the call throws.
- **argument**: the call takes `int $tenantId`. Pass the workspace the host authorized the call in (the request's, or `McpToolContext::$tenantId`), never one a caller supplied.
- **deployment**: the call is not about one workspace.

### Start here: `PluginContext` (1.124)

One entry point for everything that acts as your plugin (decision D3):

```php
$ctx = \Whity\app(\Whity\Sdk\PluginContext::class)->for($this);   // a Context\PluginScope
$ctx->settings()->get('sync_interval');
$ctx->secrets()->set('api_key', $key);       // Secrets\WorkspaceSecrets: no workspace argument
$ctx->files()->put('exports/march.csv', $csv, 'text/csv');
$ctx->documents()->issue($request);
$ctx->documentFiles()->switchOn($request);                          // 1.285: only the person themself, signed in; switchOff($profileId) ends it
$ctx->documentFiles()->pdf($profileId, $documentId);                // 1.285: Documents\DocumentFiles, read what that person may see
$ctx->printing()->receipt($request, $receipt, 'sale-1042');          // 1.291: Printing\Printing, a receipt or labels on a printer an admin allowed; $request's person prints, null in a job inside PluginActor::act()
$ctx->notify()->toRole('order.shipped', $roleId, $notice);
$ctx->jobs()->enqueue('catalog.sync');
$ctx->audit()->record('order.refunded', 'order', $orderId);
$ctx->http(AddressPolicy::publicOnly())->send('GET', $urlSomeoneTyped, []);
$ctx->themes()->current()['light']['primary'] ?? null;   // 1.125: Theme\WorkspaceTheme, read-only
$ctx->skin()->colour('primary');                                      // 1.238: Skin\WorkspaceSkin, the live look for emails and documents
$ctx->dates()->arabicMonths()->date($day);                          // 1.262: I18n\WorkspaceDates gives I18n\ArabicMonths, كانون الأول or ديسمبر by the workspace's country
$ctx->dates()->today();                                             // 1.273: the workspace's date, in its timeZone(); never count today in UTC
$ctx->database()->select('northwind_orders', ['status' => 'open']);   // 1.151: Database\WorkspaceTables, held to the workspace
$ctx->log()->warning('Provider answered late', ['ms' => 4200]);    // 1.152: Log\PluginLog, scrubbed
$ctx->errors()->report($caught);                                    // 1.152: Log\ErrorReporter, scrubbed
$ctx->contacts()->findByField('northwind.supplier_code', 'DK-0042');   // 1.161: Contacts\WorkspaceContacts
$ctx->contacts()->createUnlessExists($data, 'northwind.supplier_code', $profileId);   // 1.293: the contact that has the code, or a new one
$ctx->sales()->create($order, $profileId, 'till-981');              // 1.293: Sales\SalesOrders, the reference is your plugin's own
$ctx->timeOff()->byExternalRef('northwind.leave:123');                 // 1.161: Calendar\WorkspaceTimeOff
$ctx->away()->at($profileId, $nowUtc);                              // 1.161: Delegation\WorkspaceAway
$ctx->bookings()->confirmPaid($bookingId, $paymentRef);             // 1.161: Calendar\WorkspaceBookings
$ctx->calendar()->switchOn($request);                               // 1.285: only the person themself, signed in; switchOff($profileId) ends it
$ctx->calendar()->between($profileId, $from, $to);                  // 1.285: Calendar\WorkspaceCalendar, one person's calendar for a sync plugin
$ctx->liveUpdates()->changed('results', $examId);                   // 1.223: Live\LiveUpdates, open screens refetch
$ctx->workspaceId();                          // null outside a workspace
$ctx->removingData();                         // 1.285: in down(), true only when an uninstalled plugin's data goes for good
```

- **Declare what you use (1.151).** With `Contribute\PluginCapabilitiesInterface` the context gives only the services you list (`Context\Service`) and `database()` reaches only your listed tables; anything else throws `Context\ServiceNotDeclared` or `Database\TableRefused`. `log()`, `errors()` and `dates()` need no declaration.

- **The workspace comes from the context (D2).** Every store acts in the workspace the request or job runs in, and none takes a workspace, so none can name another. Since 1.161 that includes contacts, time off, away and bookings: `$ctx->contacts()`, `timeOff()`, `away()` and `bookings()` are the services below without their `$tenantId` argument. Prefer them; the explicit services stay for host code and move to `Whity\Sdk\Host\` when 2.0 comes.
- **A missing service fails when you use it.** A service this host doesn't provide throws `Context\ServiceUnavailable` (an `SdkException`) when you ask for it, not when you load.
- **The context is bound at every entry point** (web, CLI, `queue:work`, `events:relay`): since WHIT-1247 each one boots the web kernel's own wiring, so a job or an async listener reaches every service a route does. `tests/Core/Plugin/PluginServiceBindingsTest` checks this.

### Your plugin's own stores: `->for($this)` (deprecated 1.124)

These are the factories `PluginContext` uses. They keep working through SDK 2.0.x and go in 2.1 ([plan](Plugin-SDK-2.0-Plan.md)). Pass the plugin itself; an object the host didn't load is refused. Everything a store holds is kept apart per plugin and per workspace.

| Factory → store | What for | Workspace | Since |
|---|---|---|---|
| `Settings\PluginSettings` → `Settings\PluginSettingsStore` | Read and set the settings you declared (`get`, `all`, `set`, `reset`). Keys are bare. | current | 1.88 |
| `Secrets\PluginSecrets` → `Secrets\SecretStore` | API keys and signing secrets: encrypted, never read back on screens or in the API. | argument | 1.60 |
| `Storage\PluginFiles` → `Storage\PluginFileStore` | Uploads and exports under plain relative paths (`put`, `get`, `exists`, `list`, `delete`). `Storage\PluginFileController` serves them, and stores the file a form sends as the field `file`. | current | 1.63 |
| `Documents\PluginDocuments` → `Documents\PluginDocumentStore` | Issue documents recorded as yours, then QR verification URLs and tracking for those documents only. | current | 1.63 |
| `Notification\PluginNotifier` → `Notification\Notifier` | Notify a person, a role or a unit with a notice type you declared. Preferences apply; a type with `emailDefault` also goes by email (SDK 1.141). | current | WHIT-1030, WHIT-1250 |
| `Jobs\PluginJobQueue` → `Jobs\JobQueue` | Enqueue your own jobs (idempotency key, delay) and read their `JobStatus`. | current | WHIT-1031 |
| `Jobs\PluginActor` | A queued or scheduled job writes as the plugin itself: `act($this, $role, fn (int $me) => …)` hands you the id to pass as `actingProfileId`. It has exactly the permissions of that role of yours in the workspace (yours, and the core ones an operator approved); history and audit show the plugin. Refusals throw `PluginActorRefused`. In tests, `Testing\FakePluginActor`. | current | 1.215 |
| `Audit\PluginAudit` → `Audit\AuditTrail` | Record and read your audit entries. The host attributes actor, IP and workspace. | current | WHIT-1032 |

### Core data and actions

| Service | What for | Workspace | Since |
|---|---|---|---|
| `Contacts\Contacts` | List, get, find by field, create and update contacts as the acting person; refusals throw `ContactRejected`. From a plugin, use `$ctx->contacts()` (`Contacts\WorkspaceContacts`, 1.161). | argument | 1.119 |
| `Catalogue\Listings` | What the workspace sells: read it, the price of one choice with its add-ons now, add and change a listing as a person with `catalogue:write`; refusals throw `CatalogueRejected`. In tests, `Testing\FakeListings`. | current | 1.196 |
| `Catalogue\Sections` | The menu's sections (`Section`): list, make, rename, move and delete them as a person with `catalogue:write`. A listing goes in one with `category_id`. In tests, `Testing\FakeSections`. | current | 1.208 |
| `Catalogue\AddOnGroups` | The shared groups of choices (`AddOnGroup`, `AddOn`): list, make, change (choices as a whole list) and delete them as a person with `catalogue:write`. A listing asks them with `addon_group_ids`. In tests, `Testing\FakeAddOnGroups`. | current | 1.208 |
| `Hours\OpeningHours` | The opening hours of the workspace, a branch or a listing as an `Hours\Schedule`: open now, closes at, opens next. In tests, `Testing\FakeOpeningHours`. | current | 1.196 |
| `Promotions\Promotions` | What the workspace's coupons and offers take off a basket; count a use, free it when it is cancelled; refusals are `PromotionRejected`. `Promotions\PromotionCondition` is a condition of your own. In tests, `Testing\FakePromotions`. | current | 1.197 |
| `Promotions\CouponIssuer` | Give one customer a coupon of their own (`NewCoupon`), once per what earned it; `revoke()` it for a refund, `find()` it. In tests, `Testing\FakeCouponIssuer`. | current | 1.204 |
| `Loyalty\Referrals` | Customer [referrals](Loyalty.md#referrals): whether they are on, a customer's code to share, and who a customer invited or was invited by (`Loyalty\Referral`). Reads only; core decides who qualifies and gives the perks. Listen to `referral.qualified` for a friend's first purchase. In tests, `Testing\FakeReferrals`. | current | 1.211 |
| `Loyalty\Accounts` | What a customer collects: `find()` an account by its code, `earn()` and `earnForSpend()`, `redeem()` a reward (with `checked`, once someone asked the customer their name; SDK 1.278) and `reverse()` by your `externalRef`, each counted once per reference; refusals are `LoyaltyRefused`. Every entry is told as `loyalty.earned`, `loyalty.redeemed`, `loyalty.reversed` and `loyalty.tier.changed`. In tests, `Testing\FakeLoyaltyAccounts`. | current | 1.212 |
| `States\StateMachines` | Read a record's states, the steps a person may take and its history, and take a step as a person who holds its permission, or as a job when the step is automatic; refusals throw `StateRejected`. In tests, `Testing\FakeStateMachines`. | current | 1.195 |
| `Customers\Consents` | Whether a customer agreed to a use of their data: `allows()` in this workspace, `allowsOnPlatform()` on the platform it owns; `fulfil` is a yes while their own order needs it. Declare your own purposes with `Contribute\ConsentPurposesInterface`. Listen to `customer.joined_platform` and `customer.consent.changed`. In tests, `Testing\FakeConsents`. | current | 1.220 |
| `Platform\Platforms` | The marketplace this workspace is on or owns, its rules as they are or were, a vendor's commission, and what its plan limits. Reads only; refusals throw `PlatformRefused`. `Testing\FakePlatforms` stands in for it in your tests. | current | 1.198 |
| `Crm\PipelineReports` | Read the pipeline's figures: open deals per stage, the forecast by expected close month and the win rate in a period, with money per currency. Reads only. | current | 1.182 |
| `Proposals\Calibration` | Read estimated against logged hours: the options with enough finished work, with a suggested default when one is due, and one proposal's accepted options. Reads only; refusals throw `ProposalsRejected`. | current | 1.188 |
| `Proposals\Proposals` | Draft a proposal from a template, an earlier one or a catalog, pick options with what they need, read its prices and phases, and send it as one quote per phase, as a person with `proposals:write`; refusals throw `ProposalsRejected`. | current | 1.187 |
| `Proposals\Catalog`, `Proposals\PriceBook` | Read the proposal catalogs, their groups, options with each published version, templates, and the provider price book with sources, checked days, stale and missing prices; refusals throw `ProposalsRejected`. | current | 1.186 |
| `Time\TimeEntries` | Log the acting person's own time against a time code (idempotent by your reference), read one person's entries between two days and the workspace's open codes, as a person with `time:log`; refusals throw `TimeRejected`. | current | 1.185 |
| `Crm\Leads` | Capture leads (idempotent by your reference, with where they came from), list and read them, convert one into a contact, a company and a deal, or mark it not a fit, as the acting person with `leads:write` (and `deals:write` for the deal). | current | 1.181 |
| `Crm\Activities` | Log notes, calls, emails, meetings and tasks on a deal or a contact, plan next steps and mark them done, as the acting person with `deals:write`; read a deal's activities. | current | 1.180 |
| `Crm\Pipelines`, `Crm\Deals` | The sales pipeline: read pipelines, their stages and lost reasons; list deals, add, change, move, win, lose and reopen them as the acting person with `deals:write`, the workspace's own-deals-only switch included; refusals throw `CrmRejected`. | current | 1.179 |
| `Calendar\TimeOff` | Put time off on a person's calendar, idempotent by your reference; refusals throw `TimeOffRejected`. From a plugin, use `$ctx->timeOff()` (`Calendar\WorkspaceTimeOff`, 1.161). | argument | 1.120 |
| `Delegation\Away` | Is a person away at a moment, and who stands in. From a plugin, use `$ctx->away()` (`Delegation\WorkspaceAway`, 1.161). | argument | 1.120 |
| `Calendar\Bookings`, `Calendar\CalendarEvents` | Confirm or release a pending booking after payment; mirror external busy events. From a plugin, settle bookings with `$ctx->bookings()` (`Calendar\WorkspaceBookings`, 1.161). | argument | 1.98 |
| `Documents\Documents`, `Documents\Templates` | Issue (one, many, preflight) and read templates as the acting person. A plugin's own documents go through `PluginDocuments`. | current | 1.56, 1.82 |
| `Render\DocumentRenderer` | Render a `FlowDocument` to PDF. | current | 1.41 |
| `Agents\Agents` | The workspace's agents and their activity. | current | 1.75 |
| `Ai\Models` | Ask an [AI model](AI-Models.md): `ask()`, `stream()` and `countTokens()` with a `ModelRequest` of `ModelMessage`s and `ModelTool`s, a tier (`best`, `balanced`, `fast`) or a model id. The workspace's key or the operator's pays; tools come back as `ToolCall`s for the agent's approvals to run. Refusals are `ModelRefused`. In tests, `Testing\FakeModels`. | current | 1.222 |
| `Mcp\McpConnections` | The workspace's MCP connections. | current | 1.79 |
| `Setup\WorkspaceSetup` | Call core routes as the acting person during a guided setup. | current | 1.108 |
| `Templates\TemplateLedger` | What applying workspace templates made, read and written by `Templates\TemplateEngine`; core keeps it in the database, `Templates\MemoryLedger` in memory for a dry run or a template's tests ([Plugin-Workspace-Templates](Plugin-Workspace-Templates.md)). | current | 1.169 |
| `Chat\ObjectConversations` | A conversation about one of the workspace's records (an order) with people from outside it: `open()` one per record, `addGuest()` its customer or another workspace's staff (a courier, a vendor), `removeGuest()`, `close()` it (guests read 30 more days), `find()` it. Guests read and write at `/api/me/conversations` ([Marketplaces](Marketplaces.md#conversations-on-an-order-across-workspaces)). Refusals are `ConversationRefused`. In tests, `Testing\FakeObjectConversations`. | current | 1.216 |
| `Chat\ChatLists` | Say that a list your plugin supplies for private chats changed: `changed('acme_classes:class', '42')` after you save, and core asks its source again within a minute. `group()` answers the list's group. Refusals are `ConversationRefused`. In tests, `Testing\FakeChatLists`. | current | 1.243 |
| `Messaging\CustomerMessages` | Send a customer a message through the workspace's channels. | argument | 1.99 |
| `Mail\WorkspaceEmails`, `Mail\BillingEmails` | Send a workspace-branded email; billing emails for a billing plugin. | argument | 1.100, 1.102 |
| `Mail\TrackedEmails` | Send a workspace-branded email with your own reference; `Contribute\PluginReturnedEmailsInterface` is called on your plugin when it comes back, with the reference and a reason code. | argument | 1.285 |
| `Rbac\PermissionResolver`, `Rbac\ResourceScope` | Ask the same permission question the host's middleware answers, and what a person reaches. | argument | 1.22, 1.74 |
| `DataType\DataTypeGuard`, `DataType\DataTypeLifecycle` | Ask whether a record of a declared data type may be referenced, and move it through its lifecycle. | argument | 1.19, 1.23 |
| `Sql\SequenceAllocator` | Gap-free counters for document numbers and the like. | argument | — |
| `Identity\LinkedPeople` | The workspaces a signed-in person is linked to, through a `Http\ServiceCall`. | per call | 1.84 |
| `Billing\PlanCatalogue`, `Billing\WorkspaceAddons`, `Billing\AccessRefresh`, `Licensing\StoreLicence` | Plans and prices, add-on grants, refresh a subject's access, a store licence's state. | deployment / argument | 1.84–1.107 |
| `Http\Outbound\HttpClient` | Call another server. Pass `StreamHttpClient` (with `AddressPolicy::publicOnly()` for URLs people type) and `Testing\RecordedHttpClient` in tests. | — | 1.114, 1.122 |

### Inventory (1.127)

Core's items, places and stock (WHIT-1232, design section 31). Through the context, in the workspace the call runs in:

```php
$inventory = $ctx->inventory();                                  // Context\InventoryScope
$match = $inventory->items()->findByBarcode($scanned);           // item, variant_id, unit
$customer = $inventory->locations()->virtual('customer');
$inventory->stock()->move(new MoveRequest(
    actingProfileId: $cashierId,                                 // must hold stock:adjust
    lines: [new MoveLine($match['variant_id'], '2', $shopId, $customer->id, unit: $match['unit'])],
    sourceType: 'sale',                                          // stored as "<your plugin>.sale"
    idempotencyKey: 'receipt-' . $receiptId,
));
```

| Service | What for | Workspace | Since |
|---|---|---|---|
| `Inventory\Items` | List, get, find by SKU or barcode, create, update and archive items with variants, units and barcodes, as the acting person (`inventory:write`, the plan's item limit). | current | 1.127 |
| `Inventory\Locations` | Real places and the virtual ones (supplier, customer, loss, found, production, consumed, opening, transit); create a place. | current | 1.127 |
| `Inventory\Stock` | Levels, available and the append-only ledger. `move()` and `reverse()` post as your plugin, idempotent by key, only through `$ctx->inventory()->stock()`; the container copy reads and refuses writes (`use_plugin_context`). | current | 1.127 |
| `Inventory\Units` | The workspace's units and exact conversions (`Inventory\Quantity`, never floats). | current | 1.127 |
| `Inventory\Operations` | Adjustments with a reason, counts and transfers, each an `Inventory\Operation` with its lines. Through `$ctx->inventory()->operations()`, bound to your plugin; the container copy reads. Above the workspace's value an adjustment or a count's differences wait for approval. | current | 1.128 |
| `Inventory\Orders` | Purchase orders: draft for a supplier contact, send (the workspace's route or approved at once), receive in parts at the order's cost, cancel. Through `$ctx->inventory()->orders()`, bound to your plugin; the container copy reads. | current | 1.129 |

| `Inventory\Lots` | Batches and serial numbers (`Inventory\Lot`): an item's, one by code, and what is expiring. Reads only. Stock coming in names its batch on the `MoveLine` (`lotCode`, `expiresOn`); stock leaving may name one, or takes the batches that expire first. | current | 1.137 |

`Context\InventoryScope` (`$ctx->inventory()`) holds the seven (`operations()` since 1.128, `orders()` since 1.129, `lots()` since 1.137). Refusals throw `Inventory\InventoryRejected` with a stable `reason`: `no_workspace`, `forbidden`, `not_found`, `invalid`, `conflict`, `vetoed`, `use_plugin_context`.

### Accounting (1.154)

Core's books (WHIT-1318, design section 32). Through the context, in the workspace the call runs in:

```php
use Whity\Sdk\Accounting\{EntryRequest, EntryRequestLine};

$books = $ctx->accounting();                                     // Context\AccountingScope
$salaries = $books->accounts()->byCode('6100');
$owed = $books->accounts()->byCode('2300');
$entry = $books->ledger()->post(new EntryRequest(
    actingProfileId: $payrollOfficerId,                          // must hold accounting:post
    journal: 'GEN',
    date: '2026-11-30',                                          // in an open month
    lines: [EntryRequestLine::debit($salaries->id, 2400000), EntryRequestLine::credit($owed->id, 2400000)],
    sourceType: 'payroll_run',                                   // stored as "<your plugin>.payroll_run"
    idempotencyKey: 'run-' . $runId,
));
```

| Service | What for | Workspace | Since |
|---|---|---|---|
| `Accounting\Accounts` | The chart in tree order, by code and by role (`receivable`, `sales_tax_output`...); `create()` adds an account your plugin owns, only through `$ctx->accounting()->accounts()`, acting as a person with `accounting:settings`. | current | 1.154 |
| `Accounting\Ledger` | Post balanced entries (minor units of the base currency) and `reverse()` them as your plugin, idempotent by key, only through `$ctx->accounting()->ledger()`; read entries and balances. The container copy reads and refuses writes (`use_plugin_context`). | current | 1.154 |
| `Accounting\Periods` | The month a date is in, whether it is open, the lock date. | current | 1.154 |
| `Accounting\Reports` | The trial balance for a range, optionally one branch. | current | 1.154 |
| `Accounting\Invoices` | Sales invoices and credit notes: `createDraft()`, `issue()` (numbered, frozen and posted, or sent for approval), `credit()`, `cancelDraft()`, and reads. Writes only through `$ctx->accounting()->invoices()`, acting as a person with `invoices:write`; drafts belong to your plugin and `externalRef` is kept under its name. | current | 1.155 |
| `Accounting\Taxes` | The tax codes, the code for an item's tax category on a date, and a line's net and tax (`compute()`). | current | 1.155 |
| `Accounting\Payments` | Money a customer paid: `recordReceived(PaymentRequest)` (posted at once, settling an invoice when named, a provider's fee to fees), `allocate()`, `recordTransfer()` (a provider's payout to the bank), and reads. Writes only through `$ctx->accounting()->payments()`, acting as a person with `payments:write`; `externalRef` (Whity Pay's payment id) records once. | current | 1.156 |
| `Accounting\Invoices` (bills), `Payments::recordMade()` | Supplier bills: `createDraft(['kind' => 'purchase', ...])` with the supplier's own `supplierNumber`, posted by `issue()`, credited by `credit()`, acting with `bills:write`; `recordMade()` pays a supplier and settles the bill named. | current | 1.157 |
| `tenant.handle_changed` | A workspace's @handle changed; the old one still leads to it for 90 days. A plugin that stored the handle updates it (design section 36). | current | 1.160 |
| `Contribute\WorkspaceAccountingExport`, `Inventory\StockPosting`, `StockPostingMove` | Export stock to a set of books: `keepsStock($workspaceId)` is asked first (false: no call at all), then `record(StockPosting)` gets each posted stock batch, with its moves' places, virtual roles, branches and values at core's moving average cost, inside the stock transaction; throw to refuse it. One is bound; core accounting is the default. | current | 1.159 |
| `Accounting\Invoice::$claimantProfileId`, `accounting.expense.claimed` | An expense claim is a bill from the person who paid; `claimantProfileId` says who. The event fires when a person files one. | current | 1.158 |
| `Contribute\WorkspaceEInvoicing` | Report issued invoices to a tax authority (JoFotara first): `country()`, `isOn()`, `submit()` answering an `EInvoiceResult`. One is bound in the container; it runs after commit and never blocks issuing. | current | 1.155 |
| `Contribute\WorkspaceMetrics`, `Metrics\Metric`, `Metrics\MetricRequest`, `Metrics\MetricValue` | Offer numbers the workspace can watch as KPIs: a key, a name and description in English and Arabic, a unit, whether more or less is better, and the permission of the data behind it. Core counts each one every night for the workspace's own week, month or quarter, keeps the values and targets, and shows the number only to people who hold the permission. Answer null when there is nothing to count; throw when it can't be counted now and the last number stays. | current | 1.221 |
| `Metrics\PeriodCalendars`, `Metrics\PluginPeriodCalendars`, `Metrics\CalendarPeriod`, `Metrics\PeriodCalendarRejected`, `Metrics\CountsByOu`, `Metric::PERIOD` | KPIs by the workspace's own periods and for a unit's tree. A metric offers `Metric::PERIOD` in `cadences()` to be counted for each period of one of the workspace's calendars (terms, semesters, fiscal years), and the request names the period (`periodId`, `periodKey`). A plugin with its own table of terms keeps a calendar in step with `\Whity\app(PeriodCalendars::class)?->for($this)->sync(...)`. A metric that also implements `CountsByOu` with `byOu()` true can be counted for a unit and every unit beneath it (`ouId`, `ouIds`). See [KPI period calendars](KPI-Period-Calendars.md). | current | 1.224 |
| `Contribute\FeedDatasets`, `Feed\Dataset`, `Feed\Field`, `Feed\Condition`, `Feed\Request` | Add row-level datasets to the workspace's data feed, which Power BI, Excel and other OData tools read: a name, labels, a permission and typed fields; `rows()` answers one keyset page of the workspace's rows for a request, `count()` how many match. Core adds `id`, `updated_at` and `deleted`, names the set under the plugin's namespace (`loyalty_plus_Rewards`) and lists it only while the plugin is on. `Testing\FeedDatasetContractTestCase` checks a dataset. | current | 1.202 |
| `Contribute\WorkspaceReports`, `Accounting\ReportQuery`, `ReportSheet` | Add money reports to the workspace's Reports: `keys()`, `label()`, `permission()`, `queryKeys()`, and `sheet()` answering a `ReportSheet` for a `ReportQuery` (dates, branch, aged basis). Listed beside core's own, printed to PDF and written to Excel like them. One is bound; it adds, never replaces. | current | 1.183 |

`Context\AccountingScope` (`$ctx->accounting()`) holds the four. Refusals throw `Accounting\AccountingRejected` with a stable `reason`: `no_workspace`, `forbidden`, `not_found`, `invalid`, `unbalanced`, `period_closed`, `conflict`, `vetoed`, `use_plugin_context`.

## Contribution points: what a plugin declares

Implement the interface next to `PluginInterface`. Each one is optional, and the host skips plugins that don't implement it. A declaration the host refuses is dropped with a logged reason, and the plugin keeps loading unless the page says otherwise. `Manifest\ManifestPlugin` answers some of them from `plugin.json`.

**Use the `Contribute\` names (1.161, D6).** Every contribution point below also exists as `Whity\Sdk\Contribute\<same name>`, the name it keeps in 2.0: `Contribute\PluginDashboardInterface`, `Contribute\PluginSettingsInterface`, `Contribute\PluginTablesInterface` (was `Tenant\`), and so on. The two names are one type (`class_alias`), so implementing either passes every check, and the old names, marked `@deprecated`, keep working through 2.0.x. Two change more than their namespace: `PluginMcpInterface` is `Contribute\PluginMcpPromptsInterface`, because it declares prompts only, and `Testing\TenantIsolationConformanceTestCase` is `Testing\WorkspaceIsolationConformanceTestCase`. `PluginHomeCardInterface` and `PluginThemeInterface` are deprecated outright and get no new name. `tests/Sdk/ContributeAliasesTest.php` fails when a new contribution point has no `Contribute\` name.

| Interface | Declares | More |
|---|---|---|
| `PluginInterface` | Name, version, routes, permissions, hooks, migrations | [Plugin-Development](Plugin-Development.md) |
| `PluginRequirementsInterface` | SDK and core constraints, plugin dependencies | sdk/README |
| `PluginDisplayNameInterface` | The name people read, `{en, ar}` | sdk/README |
| `PluginAccessInterface`, `PluginEntitlementsInterface` | How the plugin is sold (free, paid, per seat) and the entitlements it checks | [Workspace-Plugins](Workspace-Plugins.md) |
| `PluginRolesInterface`, `PluginCustomerPermissionsInterface` | Roles and their permissions; what customers may do | Plugin-Development |
| `PluginCustomerScreensInterface` (1.174) | Screens in the customer area at /@handle, on routes declared `customer` | Plugin-Development |
| `PluginFrontendInterface` | Screens: crud, action, blocks, embed | [Plugin-UI-Blocks](Plugin-UI-Blocks.md) |
| `Contribute\PluginChatListsInterface` (1.243) | Who is on a class, a course or a club, as `Chat\ChatListSource`s, so its private people and its staff may chat; core keeps a copy and owns the chats. A source that is a `Chat\ChatListInviteSource` (1.246) also lets managers invite those with no account. One that is a `Chat\ChatListFileQuestion` (1.250) can have the staff asked before a file goes to them | [design section 51](../design/51-chats-with-private-people.md) |
| `Contribute\PluginChatListLabelsInterface` (1.247) | The plugin's own words for "Private chats" and "People you can write to", in English and Arabic; Whity's own show without them |
| `Contribute\PluginLiveTopicsInterface` (1.223) | Live-updates topics and the permission needed to hear each; blocks follow them with `liveTopic` | [Plugin-UI-Blocks](Plugin-UI-Blocks.md#live-data-livetopic-refreshseconds-and-how-old-the-data-is-sdk-1223-2862) |
| `PluginDashboardInterface`, `PluginHomeCardInterface` | Dashboard setup points and widgets; the older single home card (deprecated 1.124, D5: use a `stat` widget) | [Plugin-Dashboard](Plugin-Dashboard.md) |
| `Contribute\PluginEasyModeInterface` (1.252) | Big actions and what is next on easy mode's Home, roles that start in it, or an easy mode of the plugin's own; `Easy\EasyMode` reads a person's mode | [Plugin-Easy-Mode](Plugin-Easy-Mode.md) |
| `PluginOnboardingInterface` | A guided setup | sdk/README |
| `PluginWorkspaceTemplatesInterface` | Workspace templates | [Plugin-Workspace-Templates](Plugin-Workspace-Templates.md) |
| `Contribute\PluginWorkspaceTemplateExtensionsInterface` | Pieces added to another plugin's workspace template (1.170) | [Plugin-Workspace-Templates](Plugin-Workspace-Templates.md) |
| `PluginWorkspaceLifecycleInterface` | Called when the plugin is turned on or off in a workspace | Workspace-Plugins |
| `Contribute\WorkspaceExportPart` | The plugin's data in "Download everything" (1.244) | [Plugin-Development](Plugin-Development.md) |
| `PluginInstallLifecycleInterface` | Called once when the plugin is installed and once per upgrade, after its migrations (1.152) | [Plugin-Development](Plugin-Development.md) |
| `Contribute\PluginCapabilitiesInterface` | The context services and own tables the plugin uses (1.151) | [Plugin-Development](Plugin-Development.md) |
| `Settings\PluginSettingsInterface`, `Secrets\PluginSecretFieldsInterface` | Settings, and the secret fields an admin fills | Plugin-Development |
| `Tenant\PluginTablesInterface` | The tables you own, for tenant-isolation checks | sdk/README |
| `DataType\PluginDataTypesInterface` | Records with a lifecycle and delete guards | [Plugin-Data-Types](Plugin-Data-Types.md) |
| `PluginContactFieldsInterface` | Your own fields on core contacts | sdk/README |
| `PluginDocumentsInterface`, `PluginDocumentBlocksInterface` | Template slots, field providers (`Documents\DocumentFieldProvider`), document blocks | Plugin-Development |
| `PluginEventsInterface` | Which of your own events the audit trail records | [HOOK_SYSTEM](HOOK_SYSTEM.md) |
| `Notification\PluginNotificationsInterface` | Notice types you send | Plugin-Development |
| `PluginJobsInterface`, `Jobs\PluginScheduledJobsInterface` | Jobs (each a `JobInterface`) and their schedules | Plugin-Development |
| `Health\PluginHealthProbesInterface` | Health probes | [Plugin-Operations](Plugin-Operations.md) |
| `PluginMcpToolsInterface`, `PluginMcpToolsetsInterface`, `Contribute\PluginMcpGuidanceInterface`, `PluginMcpResourcesInterface`, `PluginMcpInterface` | MCP tools, toolsets, resources, and prompts (`PluginMcpInterface` declares prompts) | Plugin-Development |
| `PluginAgentsInterface`, `PluginAgentPresetsInterface` | Agents (a persona, toolsets, where a person's grant starts) under your own root; agent presets | Plugin-Development |
| `Contribute\ListingPricingInterface` | Your own way to price a listing, such as by the day, chosen on the listing (1.196) | [Plugin-Development](Plugin-Development.md) |
| `Contribute\PromotionConditionsInterface` | Your own condition on a coupon or offer, such as only for members (1.197) | [Plugin-Development](Plugin-Development.md) |
| `Contribute\StateMachineExtensions` | States and steps on a core record, under your own namespace and permissions, as a detour on a step core has (1.195) | [Plugin-Development](Plugin-Development.md) |
| `Contribute\PlatformRulesInterface`, `PlatformSignupInterface`, `PlatformCategoryFieldsInterface`, `PlatformReportsInterface`, `PlatformScreensInterface` | What your plugin adds to a marketplace while it is on in its owner's workspace: rules the owner sets, questions for workspaces that apply, fields of a category, reports and screens (1.198) | [Plugin-Development](Plugin-Development.md) |
| `Contribute\PluginChatCommandsInterface` | Commands people type in team chat, each one of your POST routes under your own permission; the answer is shown to them only, with a button to send it (1.191) | [Plugin-Development](Plugin-Development.md) |
| `PluginInboxSourcesInterface` | Inbox sources (`Inbox\InboxSource`, `Inbox\KeysetInboxSource`) | Plugin-Development |
| `Contribute\CorePermissionRequestsInterface` | Core permissions your roles need, granted only when an operator approves them per role and workspace (1.130). Check with the host service `Contribute\CorePermissionGrants`. | this page |
| `Contribute\PluginThemesInterface` | Theme files (the format of `schemas/theme/v1.json`), each checked on load; they appear in the workspace's theme picker, where a person chooses one (1.125). Read the result with `$ctx->themes()`, a `Theme\WorkspaceTheme`. | [30-themes](../design/30-themes.md) |
| `Contribute\PluginSkinsInterface` | Skin folders, each with a `skin.json` that brands the web app: colour, fonts, component variants, shell, sign-in and words. Build one with `Skin\Skin`, check it with `Skin\SkinValidator::folder()` (1.238), or list the folder under `skins` in `plugin.json`. The product or a workspace chooses it. Read the live one with `$ctx->skin()`, a `Skin\WorkspaceSkin`. | [50-skins](../design/50-skins.md) |
| `Contribute\PluginSplashesInterface` | Ready-made splash screens (`Splash\Splash`): words in English and Arabic, a picture, one link. Offered in Settings → Splash screens where the plugin is on; a person starts a draft from one and publishes it (1.254). For a question or tour of your own after sign-in, see [Overlays](Plugin-Web-Extensions.md#after-sign-in). | [52-splash-screens](../design/52-splash-screens.md) |
| `Contribute\WorkspaceQuoteConversion` | What an accepted quote turns into: `key()`, `label()`, `canConvert()` and `convert()`, given a read-only `Sales\QuoteSnapshot` and answering a `Sales\ConversionCheck` or `Sales\ConversionResult` (1.154). Core's inventory (sales orders) and accounting (invoices) implement it. | [34-quotes-receipts-and-import](../design/34-quotes-receipts-and-import.md) |
| `PluginThemeInterface` | **Deprecated 1.125**, use `PluginThemesInterface`. One of your own GET routes that answers design-token overrides (`{"data": {"primary": "#rrggbb"}}`). The host validates every key and value and falls back to no overrides on any error. | this page |
| `Rbac\PluginResourceTypesInterface` | Resource types roles can be granted on | Plugin-Development |
| `Ou\PluginOuTypesInterface` | Kinds of organisational unit (campus, faculty, clinic), so a consumer can ask for "every unit of kind X" | this page |
| `Routing\PluginRoutingRulesInterface` | Routing rule kinds for document routes, each a `Routing\RoutingRuleResolverInterface`; one that also implements `Audience\AudienceRuleResolverInterface` promises it needs only the workspace, actor and config, so it can define a named user group | this page |
| `TimeWindow\PluginWindowTypesInterface` | Kinds of named, non-overlapping, closable period (a crop year, a term) | this page |
| `MigrationInterface` (returned by `getMigrations()`) | Migrations, with the `Schema\MigrationSchema` helpers | Plugin-Development |

## Providers: what a plugin implements for the host

A plugin hands the host an object that does the work. The host decides when to call it.

| Interface | Contributed through | Does |
|---|---|---|
| `Billing\BillingPortal` (+ `TrialCheckout`, `QuantityCheckout`, `SellerCheckout`, `RenewalControl`, `HostedCheckoutPage`, `ProvidedBy`) | `PluginBillingPortalInterface` | A billing provider. `HostedCheckoutPage` gives it a public `GET /api/billing/checkout-page` for providers whose checkout must run on the seller's own page. That page is unauthenticated, so it shows only what the provider's checkout shows and checks every reference with the provider. `SellerCheckout` (1.200) sells for a workspace, such as a platform's plan to a vendor: without it the host shows no payment step, so the money never reaches the wrong seller. |
| `Billing\LicenceSales` | `PluginLicenceSalesInterface` | Sells store licences |
| `Mail\BillingEmails` purpose | `PluginBillingEmailsInterface` | Billing emails |
| `Calendar\BookingPaymentStep` | `PluginBookingPaymentInterface` | Payment before a booking is confirmed |
| `Payments\PaymentGateway` | `PluginPaymentGatewaysInterface` (1.193) | A way to take a workspace's customers' money. See [Payments](Payments.md) |
| busy times | `PluginCalendarBusyInterface` | External busy intervals on a person's calendar |
| `Loyalty\WalletPassIssuer` | `Contribute\PluginWalletPassIssuersInterface` (1.201) | A customer's [loyalty](Loyalty.md) card in Apple Wallet or Google Wallet. `Loyalty\WalletPassServer` adds a public address for a wallet that calls back |
| `Messaging\MessageChannel` | `PluginMessageChannelsInterface` | A channel (WhatsApp, SMS) for customer messages |
| `Notification\NotificationTransport` | core's `TransportRegistry` (no plugin registration path yet) | A delivery transport for notifications |
| `Auth\ExternalAuthProvider` | core's OIDC engine (no plugin registration path yet, #1690) | A sign-in provider |
| `Sync\SyncableResource` | your own routes, with `Sync\SyncController` | Makes one of your tables offline-first and two-way syncable: idempotent create, optimistic-concurrency update and delete, tombstones and a changes feed. The table carries `SyncController::SYNC_COLUMNS` and a unique `(tenant_id, client_uuid)`. |
| `Contribute\PluginSyncResourcesInterface` | `getSyncResources()` | Names the `/api/...` paths you serve through `Sync\SyncController`, so Whity Desktop keeps that data on the person's computer and relays changes both ways (SDK 1.173). |
| `Connectors\Connector` (+ `Connectors\Mapper`, `Connectors\Connection`) | `Contribute\PluginConnectorsInterface` (1.214) | A connection to an outside product, such as a CRM or an accounting package. The `Connector` names its sign-in (`OAuth2SignIn` or `ApiKeySignIn`), rate limit and `SyncJob`s, reads one page of changes and writes one record; each job's `Mapper` turns the other side's fields into Whity's and back. Core keeps the secrets, cursors, links, retries and the log and shows it under Settings › Connections. See [46-connector-framework](../design/46-connector-framework.md) |

## Errors

Every exception the SDK defines implements `Whity\Sdk\SdkException` (1.123), so `catch (SdkException $e)` catches "the host or the SDK refused this":

`ContactRejected`, `TimeOffRejected`, `InventoryRejected`, `AccountingRejected`, `DocumentNotIssuedException`, `RenderRejectedException`, `RenderUnavailableException`, `BillingPortalException`, `HookVetoException`, `MultipartException`, `InvalidManifestException`, `ExpressionError`, `HttpFailure`.

Each still extends `\RuntimeException`, so existing catches don't change. The SDK also throws plain SPL exceptions that don't implement it: `\InvalidArgumentException` for a bad key or value, and `\RuntimeException` or `\LogicException` when there is no workspace in scope. The [streamline proposal](Plugin-SDK-Streamline-Proposal.md) suggests making these consistent in 2.0.
