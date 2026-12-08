# 43 · The data feed: Power BI, Excel and other BI tools read Whity over OData

**Status: decided by the owner on 2 December 2026 (WHIT-1467): "Accept all (Recommended)", every question in section 12 as recommended.** On 1 December 2026 the owner asked "how can we integrate Power BI and similar standards into our reporting engine". This section answers that with one open standard instead of a connector per vendor.

The register rows are DF.1–DF.20 (section "The data feed").

## 1. What exists today (origin/develop, 2 December 2026)

- **Report sources** (`src/Core/Report`).
  - `ReportSourceInterface` is a key, a label, typed columns (`ReportColumn`: text, number, date, datetime, boolean), `rows()`, `total()` and `requiredPermission()`.
  - A source runs its own query, with a literal `tenant_id` predicate that the tenant guard reads. It returns rows, never SQL.
  - Visibility goes in the `WHERE` clause, using the caller's capability closure and OU reach. The permission is the one that already governs the data on its own screen; there is no separate `reports:*` vocabulary.
  - `QueryableReportSource` adds declared query keys (`from`, `to`, `as_of`, `ou_id`).
  - `ReportSourceRegistry` holds core sources and contributed sources.
- **Sources today.**
  - `documents` (core).
  - The money reports, through `MoneyReports`, which implements the SDK's `WorkspaceReports` (SDK 1.183, WHIT-1461, #2613). Each one is wrapped as a `WorkspaceReportSource`.
  - The CRM pipeline reports (`Whity\Sdk\Crm\PipelineReports`, section 42 §9) have their own screens and CSV export. They are not yet a registered source.
- **Plugins can contribute reports.** They do this through `Whity\Sdk\Contribute\WorkspaceReports` (`keys`, `label`, `permission`, `queryKeys`, `sheet`). A `ReportSheet` is made of `ReportTable`s: sectioned, already-aggregated statements such as a profit and loss, not raw rows.
- **Output today.** `ReportsApiHandler` serves `GET /api/reports`, `POST /api/reports/{source}/document` (a printed document) and `GET /api/reports/{source}/spreadsheet` (an Excel workbook), all with a session. Money reports also export to PDF and Excel (#2613). CRM lists export CSV.
- **Credentials that exist.**
  - The browser session.
  - Whity ID OIDC for people.
  - MCP OAuth tokens from Whity ID (`src/Mcp/Auth`).
  - Plugin service tokens, which are client-credentials JWTs from the trusted issuer (`ServiceTokenVerifier`, server to server).
  - The desktop app's loopback PKCE code exchange for a core token (owner decision B, 25 November 2026).
  - There is **no** long-lived, revocable, read-only credential that a person can paste into an outside tool.

## 2. The gaps

| Gap | Here |
| --- | --- |
| A BI tool cannot read Whity without someone exporting a file by hand each time | Yes: the feed (sections 4–6) |
| Report sources return at most `limit` rows, with no paging | Yes: paging (section 5.3) |
| Most data is reachable only as screens or aggregated sheets, not as row-level facts | Yes: datasets (section 4) |
| No credential a person can give an outside tool safely | Yes: feed keys (section 6) |
| A warehouse copy for large customers (Fabric, Snowflake, BigQuery) | Later (section 9) |
| SAF-T, the standard audit file for accountants and tax offices | Later (section 9) |
| Showing Power BI dashboards inside Whity | Not planned (section 9) |

## 3. Why OData v4

OData v4 is an OASIS and ISO/IEC standard (ISO/IEC 20802). The tools Whity's customers use read it without anything to install:

| Tool | How it connects |
| --- | --- |
| Power BI Desktop and the Power BI service | Get data › OData feed. Scheduled refresh in the cloud works with Basic authentication and needs no gateway. |
| Excel (Power Query), on Windows and Mac | Data › Get data › From OData feed. |
| Microsoft Fabric dataflows | OData connector. |
| Tableau | OData connector. |
| Qlik Sense, SAP Analytics Cloud, LibreOffice Calc | OData connectors. |
| Google Sheets and Looker Studio | No native OData. These read the CSV links (section 7.3). |

**Rejected alternatives:**
- **A certified Power BI connector:** a `.mez` built with the Power Query SDK. Before Microsoft certifies it, the cloud service can refresh it only through an on-premises gateway, and certification takes months. It serves one vendor. It could come later as an extra (section 9).
- **Direct database access:** a read replica, or Postgres credentials for the customer. This gives up the tenant guard, permissions, OU reach and the "rows, never SQL" rule. Rejected.
- **GraphQL:** BI tools do not read it.
- **Only CSV links:** no types, no paging, no incremental refresh. Kept as the fallback for Google tools (section 7.3), not as the main path.

## 4. Datasets

### 4.1 What a dataset is

A dataset is one OData entity set: flat, row-level, typed rows with a stable key. BI tools model facts and dimensions, and they join and aggregate on their own side. So the feed's main content is **row-level facts and dimensions**, not the aggregated statements the Reports screen prints.

The dataset contract is a report source plus three things the current interface lacks:
- **A stable key column.** OData needs one, and incremental refresh needs it.
- **Keyset paging.** This means `rows()` with an "after this key" cursor instead of only a `limit`.
- **A change column:** `updated_at`, so a tool can ask for only what changed since its last refresh.

This becomes `FeedDataset extends QueryableReportSource` in `src/Core/Report`. The tenant predicate, permission and OU reach rules are unchanged: the dataset still runs its own literal query.

### 4.2 The first datasets (proposed; Q2)

**Facts:**

| Dataset | Rows | Permission (existing) |
| --- | --- | --- |
| `Invoices` | One per invoice: number, date, due date, customer, branch, currency, net, tax, total, paid, status | `invoices:read` |
| `InvoiceLines` | One per line: invoice, item, quantity, unit price, tax rate, net | `invoices:read` |
| `Payments` | One per payment: date, customer, method, currency, amount, allocated | `payments:read` |
| `Bills` and `BillLines` | The supplier side, the same shape | `bills:read` |
| `JournalLines` | One per ledger line: date, account, branch, debit, credit, currency, source | `accounting:read` |
| `Deals` | One per deal: pipeline, stage, owner, value, currency, chance, expected close, won or lost, closed at | `deals:read` (with `crm.own_deals_only`) |
| `DealMoves` | One per stage change: deal, from, to, at, by | `deals:read` |
| `Leads` | One per lead: source, status, owner, created, converted | `leads:read` |
| `Bookings` | One per booking: service, staff, start, status, attended, contact | `calendar:read` |
| `Quotes` | One per quote: number, date, customer, total, status, accepted at | `quotes:read` |

**Dimensions:** `Contacts` (customers and suppliers), `Accounts` (the chart of accounts), `Branches` (OUs), `Items`, `Staff` (names only, no pay or personal data), `Pipelines` and `Stages`.

Later, as the modules land: `TimeEntries` (section 44, P1), proposals, inventory movements, and form submissions per form.

### 4.3 Aggregated reports as datasets

Each money report and each plugin `WorkspaceReports` report is also offered as a dataset, flattened. A `ReportSheet`'s tables become rows with `section`, `line`, `label` and one column per figure. The report's query keys (`from`, `to`, `as_of`, `ou_id`) become required filters (section 5.2). This lets a Power BI page show the same profit and loss the Money screen shows. It is a convenience: row-level facts stay the recommended way to model.

### 4.4 Plugins

A plugin's `WorkspaceReports` reports appear automatically, flattened as in section 4.3, under the plugin's namespace (`whity_pay.Subscriptions`). A plugin that wants to offer row-level datasets needs a new SDK point, `Whity\Sdk\Contribute\FeedDatasets` (additive, SDK 1.x). The contract has keys, labels, typed columns, a key column, a change column, paged rows and a permission. It is the SDK half that `ReportSourceInterface` deliberately held back. Three questions kept it out of the SDK: how sources are ordered against each other, what happens when one of several fails, and how pagination works across them. A feed answers all three: each dataset is its own entity set with its own paging and its own errors. Proposed for the same milestone as paging (section 10, F3).

## 5. The OData surface

### 5.1 Addresses

```
https://<workspace host>/odata/v1/                  service document (the datasets this key may read)
https://<workspace host>/odata/v1/$metadata         CSDL: types, keys, columns, labels
https://<workspace host>/odata/v1/Invoices          a dataset
https://<workspace host>/odata/v1/Invoices?$filter=date ge 2026-01-01&$select=number,date,total
```

- **Workspace and host:** the workspace comes from the key (section 6), never from the address. On app.whity.dev, `app.whity.dev/odata/v1/` serves the key's workspace.
- **Responses:** JSON only (`application/json;odata.metadata=minimal`). Atom/XML is not offered; every listed tool reads JSON.
- **Version:** `/v1` is the feed's own version. Columns are only added within v1. A rename or removal needs v2, and v1 stays served for twelve months alongside it.

### 5.2 What a request may ask

| Option | Supported | Notes |
| --- | --- | --- |
| `$select` | Yes | Any declared columns. |
| `$filter` | Partly | Pushed down into the dataset's query: `eq`, `ne`, `gt`, `ge`, `lt`, `le`, `and` on declared filterable columns (dates, branch, status, owner, pipeline, currency, `updated_at`). Anything else is refused with `501 Not Implemented` and a plain message naming the column. A dataset declares its filterable columns in `$metadata` with the OData Capabilities vocabulary (`FilterRestrictions`), so Power BI folds only what will work. Never assembled into SQL: each filter maps to a declared query key the dataset binds as a parameter. |
| `$orderby` | Key and `updated_at` only | Paging is keyset, so other orders would make pages unstable. Tools sort on their side. |
| `$top`, `$skip` | `$top` yes; `$skip` refused | Server-driven paging replaces `$skip` (section 5.3). |
| `$count` | Yes | The dataset's `total()`, with the same predicate. |
| `$expand`, `$apply`, `$search`, writes | No | The feed is read-only, and joins happen in the tool. |

**Aggregated reports:** a dataset built from a report (section 4.3) requires its query keys. Asking without them returns `400` with the missing names. They are given as `$filter` on `from`, `to` and `as_of`, or as plain query parameters (`?from=2026-01-01&to=2026-12-31`). Power BI keeps plain parameters as part of the feed address.

### 5.3 Paging and refresh

- **Page size:** at most 5,000 rows. A full page carries `@odata.nextLink` with an opaque cursor: the last key, signed with the deployment's key so it cannot be edited into another tenant's range. The tools follow it on their own.
- **Incremental refresh:** Power BI's incremental refresh, and any tool, can ask `$filter=updated_at gt <last refresh>`. Each fact dataset has an index on `(tenant_id, updated_at, id)`, added in the dataset's milestone.
- **Deletions:** each fact dataset has a `deleted` boolean column and keeps a deleted row (with its key and `updated_at`) for 90 days, so an incremental refresh sees the delete. Rows that are voided or archived appear with their status, not as deletions.

### 5.4 Limits

- **Rate:** 60 requests a minute and 2 concurrent requests per key; 600 requests a minute per workspace. Over the limit, the answer is `429` with `Retry-After`. Power BI honours it.
- **Volume:** 2 million rows a day per workspace on Free and Team; 20 million on Business and dedicated. This is volume, which the business model allows to be priced (Q4). Over it, the answer is `429` until midnight in the workspace's time zone, with a message saying so.
- **Size:** a request that would run longer than 30 seconds is cut at the last full page, with a `nextLink`.

### 5.5 Values

- **Money:** a decimal in normal units with the row's own currency decimals (JOD 312.000 is `312.000`, USD is `312.00`), plus a `currency` column. Never minor units. Mixed currencies are never summed by the feed.
- **Dates and times:** ISO 8601. Dates are `Edm.Date`. Times are `Edm.DateTimeOffset` in UTC, plus a `*_local` text column in the workspace's time zone where a person would read it (booking start).
- **Numbers and codes:** Western digits. Booleans are `true` and `false`.
- **Column names:** stable English identifiers (`invoice_number`), whatever the person's language, so a Power BI model keeps working after a language switch. The Arabic and English labels go in `$metadata` as `Core.Description` annotations, and the "Connect a tool" page lists both.
- **People:** names, never profile ids, except as the key of the `Staff` dimension. No email, phone or personal data on staff. Customer email and phone appear only in `Contacts` and only with `contacts:read`.

## 6. Feed keys: how a tool signs in

### 6.1 The credential

A **feed key** is a long-lived, read-only secret issued to one person in one workspace.
- **Format:** `wfk_` plus 40 random characters (base32). Only its SHA-256 is stored.
- **Shown once:** the key is shown when it is made, with a Copy button, and never again.
- **Acts as its person:** every read uses the person's current permissions and OU reach at the time of the request, not at the time the key was made. Lose a permission, and the key loses it too.
- **Datasets:** limited to the datasets the person picks when making it (all they may read, or a list).
- **Expiry:** 90 days, 1 year (the default) or never. "Never" is offered only to owners and admins (Q3).
- **Ends when the person goes:** a key stops working when its person leaves the workspace or is suspended.
- **Auditing:** each key records its last use (time, IP hash, tool's user agent) and a daily request and row count. Making, using for the first time each day, and revoking a key are written to `audit_log`.

**Table `feed_keys`** (tenant-owned): `id`, `tenant_id`, `profile_id`, `name` (the person's label: "Finance Power BI"), `key_hash`, `prefix` (first 8 characters, shown to recognise it), `datasets` (JSON list or `*`), `expires_at`, `last_used_at`, `last_used_ip_hash`, `last_used_agent`, `revoked_at`, `revoked_by`, `created_at`.
**Table `feed_usage_daily`:** `tenant_id`, `feed_key_id`, `day`, `requests`, `rows`.
Two migrations.

### 6.2 How tools send it

- **HTTP Basic:** user name `key`, password the feed key. Power BI (Basic), Excel, Tableau and Qlik all offer Basic, and the Power BI service refreshes it in the cloud without a gateway.
- **Bearer:** `Authorization: Bearer wfk_…`, for scripts.
- **Never in the address:** a key in the query string is refused, because addresses end up in logs and browser history.
- **HTTPS only:** plain HTTP is refused before the key is read.
- **Failed attempts:** five failures from one IP in a minute lock that IP out of the feed for 15 minutes (the login throttle's pattern).

### 6.3 Why not Whity ID

Power BI and Excel can sign in with OAuth only to Microsoft Entra, or through a custom connector (section 3). A Whity ID sign-in would therefore need the custom connector and a gateway. Feed keys are what every tool can use today. A Whity ID–backed "Organizational account" path can be added with a certified connector later, without changing the datasets.

### 6.4 Who may make keys

A new permission, `feed:use` ("Connect reporting tools such as Power BI or Excel"), is granted by default to Owner, Admin and Accountant. Without it, the person has no "Connect a tool" page. Owners see every key in the workspace and can revoke any of them. A person sees and revokes their own keys.

The workspace setting `feed.enabled` is on by default. Turning it off stops every key at once, without deleting them.

## 7. Screens

### 7.1 Settings › Connect a tool (`/settings/data-feed`)

A list page (section 21):
- **Columns:** name, made by (avatar and name), datasets, expires, last used ("Power BI, 2 hours ago"), and requests today.
- **Main button:** New key.
- **Empty state:** "Connect Power BI, Excel or another tool to your workspace's figures. They read them live and refresh on their own. Nothing is copied out until a tool asks." The action is New key.

**New key** is a side sheet:
- **Fields:** name, datasets (All I can see, or Choose), expiry.
- **After Create:** the sheet shows the feed address with Copy, the key with Copy and the line "Copy it now. You won't see it again.", and step-by-step instructions with screenshots for Power BI Desktop, the Power BI service (scheduled refresh), Excel on Windows, Excel on Mac and Tableau. These are tabs in the sheet.

**A key's page:**
- **Usage:** a 30-day chart of requests and rows.
- **Datasets it can read today:** the person's current permissions, so a lost permission shows here.
- **Actions:** Revoke (an outline button that confirms, because revoking cannot be undone; the tool stops at its next refresh) and Rename.

### 7.2 Reports

- **The Reports page:** gains one line at its foot: "Use these figures in Power BI or Excel → Connect a tool".
- **Each report and list:** gains "Copy feed address" in its ⋯ menu, which copies the dataset's OData address with the current filters, for people who already have a key.

### 7.3 CSV links for Google Sheets and Looker Studio

These tools cannot read OData, but Sheets' `IMPORTDATA` and Looker Studio's CSV connectors can read a CSV address. Each dataset therefore also answers at `/odata/v1/Invoices/$value.csv`, with the same filters and paging limits. A CSV address must carry its key, and keys in addresses are refused (section 6.2).
- **Signed CSV links:** a person makes a signed link for one dataset with fixed filters. The link is tied to their key, can be revoked from the key's page, and expires with the key.
- **Q5** asks whether to offer signed links at all, or leave Google tools to a later connector.

### 7.4 Phone

The Connect a tool page is read-only on a phone: the list, the key's usage, and Revoke. Making a key on a phone is allowed, but the instructions say the tool runs on a computer.

### 7.5 Arabic and right to left

The page, the sheet and the instructions are in both languages. The address, the key, the column names, numbers and dates stay left to right in both. The Power BI and Excel screenshots are of the English interfaces, labelled as such. The Arabic interfaces of those tools are not shown (Q6).

## 8. How it fits what exists

- **Tenant isolation:** every dataset is a report source with a literal `tenant_id` predicate (the tenant guard). Each gets rows in `CrossTenantRejectionRealEngineTest`, and the cursor is signed (section 5.3).
- **Permissions:** existing ones only, plus `feed:use` for making keys. A dataset needs exactly the permission its own screen needs.
- **Agents and MCP:** MCP's search-and-call server is unchanged. The MCP report tools may name the feed address in their answers ("this is also in your Power BI feed as `Invoices`"). Agents cannot make or see feed keys.
- **Audit and security:** key events go to `audit_log`. The feed is covered by the security readiness checks: rate limits, no key in addresses, and HTTPS only.
- **Self-hosting:** the feed is on in self-hosted installs too. `FEED_ENABLED=false` in the environment turns it off for the whole deployment.
- **Customers and the customer area:** customers never get feed keys. The feed is for the workspace's own people.

## 9. Later, and not planned

- **Warehouse export (later, an outside integration):** a scheduled push of each dataset as Parquet (or CSV) files to the customer's own storage: S3, Azure Blob / Fabric OneLake, Google Cloud Storage or R2. It is incremental by `updated_at`. This is for customers who model in Fabric, Snowflake or BigQuery. Under the 21 November business model it is an outside integration, so a paid plugin (Q1).
- **A certified Power BI connector (later, an outside integration):** a Power Query connector with Whity ID sign-in, submitted to Microsoft for certification. It is worth doing only once enough customers use Power BI to justify certification. A paid plugin or a free extra (Q1).
- **SAF-T (later, core):** the OECD Standard Audit File for Tax, an XML file of the ledger, invoices and payments for a period, which auditors and some tax offices ask for. It belongs with the accounting core (section 32), alongside JoFotara. It is not a feed: it is a file the accountant downloads. Proposed as its own small section when accounting reaches A9.
- **Showing Power BI reports inside Whity (not planned):** embedding needs Power BI Embedded capacity from the customer and adds little over opening Power BI. Not planned.

## 10. Build plan

| Milestone | Holds | Migrations |
| --- | --- | --- |
| F1 | The `FeedDataset` contract, keyset paging, the signed cursor and `$metadata` generation. The first datasets: `Invoices`, `InvoiceLines`, `Payments`, `Contacts`, `Branches`, `Accounts`. | `updated_at` indexes and deletion tracking for those tables (1) |
| F2 | Feed keys: tables, Basic and Bearer, rate and volume limits, `feed:use`, the Connect a tool screens and instructions, audit | `feed_keys`, `feed_usage_daily` (2) |
| F3 | The other datasets in section 4.2, aggregated reports as datasets (section 4.3), and the SDK point `FeedDatasets` | indexes (1) |
| F4 | Signed CSV links (if Q5 is yes), "Copy feed address" on reports and lists, the MCP mention | 0–1 |

**F3 as built (WHIT-1554, SDK 1.203, migration 418):**
- **Datasets:** `Bills`, `BillLines`, `JournalLines`, `Deals`, `DealMoves`, `Leads`, `Activities`, `Pipelines`, `Stages`, `Bookings`, `Quotes`, `Items` (one row per variant, so it joins `item_id` on invoice and bill lines) and `Staff` (gated on `users:read`, names only). With `crm.own_deals_only` on, the CRM datasets narrow as the Sales screens do. A deleted activity is answered as deleted for 90 days.
- **Reports (§4.3):** one row per cell rather than one column per figure, because a report's columns are known only once it has run and `$metadata` must not change between requests: `line`, `row_label`, `figure`, `figure_label`, then `amount` (with `currency`), `number`, `date` or `text`. A tool pivots `figure` back into columns. Money reports are `Money<Report>` (`MoneyProfitAndLoss`); a plugin's `WorkspaceReports` reports are `Report<Report>`.
- **Plugin datasets (§4.4):** OData names cannot hold a dot, so a plugin's set is `<namespace>_<Name>` (`loyalty_plus_Rewards`) rather than `loyalty_plus.Rewards`. A set is listed only while the plugin is on in the workspace.
- **Not yet:** the `*_local` booking time in the workspace's zone (§5.5). Times are UTC, which every listed tool converts.

About 4–5 migrations and one SDK minor (F3). Numbers and the SDK minor come from the orchestrator before each PR, in merge order. F1 and F2 can be built in parallel. F2's screens depend on F1's `$metadata` only for listing datasets.

**Proven end to end** in CI with a headless OData client: read `$metadata`, page through `Invoices`, filter on `updated_at`, and refuse a key from another workspace. Before F2 merges, checked by hand in Power BI Desktop and Excel against a local stack.

## 11. Register rows (decided; DF.19 and DF.20 record Q2 and Q5)

- **DF.1** Whity's data reaches BI tools through one read-only OData v4 feed, not vendor connectors.
- **DF.2** A dataset is a report source with a key column, a change column and keyset paging. It keeps the literal tenant predicate, the existing permission and OU reach.
- **DF.3** Row-level facts and dimensions first. Aggregated reports are also offered, flattened.
- **DF.4** Plugin reports appear automatically. Row-level plugin datasets come through `Contribute\FeedDatasets` (SDK 1.x).
- **DF.5** `$filter` is pushed down only on declared columns. Anything else gets 501. Never assembled into SQL.
- **DF.6** Server paging of at most 5,000 rows, with a signed cursor. No `$skip`.
- **DF.7** Incremental refresh by `updated_at`. Deletions are visible for 90 days.
- **DF.8** Money is decimal in normal units with a currency column. Never minor units, never mixed sums.
- **DF.9** Column names are stable English identifiers. Labels in both languages go in `$metadata`.
- **DF.10** Staff appear by name only, with no personal data.
- **DF.11** Feed keys: per person and per workspace, read-only, hashed, shown once, acting with the person's current permissions.
- **DF.12** Keys are sent by Basic or Bearer, never in the address, and only over HTTPS.
- **DF.13** Expiry defaults to 1 year. "Never" is for owners and admins only.
- **DF.14** `feed:use` is needed to make keys. Owners see and revoke all keys.
- **DF.15** Rate and volume limits per key and per workspace. Volume is priced by plan.
- **DF.16** Settings › Connect a tool, with step-by-step instructions per tool.
- **DF.17** The feed is in core and free, on every plan and when self-hosted. The warehouse export and a certified connector are outside integrations.
- **DF.18** SAF-T belongs with accounting, as a file, not in the feed.

## 12. Questions for the owner (answered 2 December 2026: Accept all)

Each has a recommended answer first.

1. **Core or paid.**
   - **Recommended:** the OData feed is core and free on every plan and when self-hosted. It is an open standard, not one vendor's product. The warehouse export and a certified Power BI connector are paid plugins (outside integrations).
   - Alternative: the whole feed is a paid plugin.
   - Alternative: the feed is free, and the connector and warehouse export are free too.
2. **Which datasets first.**
   - **Recommended:** the money facts first (`Invoices`, `InvoiceLines`, `Payments`, plus the `Contacts`, `Branches` and `Accounts` dimensions), then CRM and bookings in F3.
   - Alternative: CRM first, because it is newest.
   - Alternative: everything in section 4.2 at once.
3. **Keys that never expire.**
   - **Recommended:** allowed for owners and admins only, with a 1-year default for everyone.
   - Alternative: never allowed (at most 1 year).
   - Alternative: anyone with `feed:use`.
4. **Volume limits by plan.**
   - **Recommended:** 2 million rows a day on Free and Team, 20 million on Business and dedicated, shown on the pricing page as "Reporting feed: 2M / 20M rows a day".
   - Alternative: one limit for all plans.
   - Alternative: no limit, only the rate limit.
5. **Google Sheets and Looker Studio.**
   - **Recommended:** signed CSV links per dataset, tied to a key and revocable.
   - Alternative: no CSV links (Google tools wait for a later connector).
   - Alternative: CSV links with the key in the address, with a warning.
6. **The instructions' screenshots.**
   - **Recommended:** English interfaces of Power BI and Excel, labelled, in both the English and Arabic pages. The brand team makes them (section 13).
   - Alternative: Arabic interfaces too.
   - Alternative: text-only instructions.
7. **Who may make keys by default.**
   - **Recommended:** Owner, Admin and Accountant.
   - Alternative: Owner and Admin only.
   - Alternative: anyone with a read permission on at least one dataset.

## 13. Asks for the brand team

- **Instructions:** step-by-step screenshots for Power BI Desktop, the Power BI service scheduled refresh, Excel on Windows, Excel on Mac and Tableau, in the light and dark themes of the instructions sheet.
- **Empty state:** an illustration for the Connect a tool empty state.
- **Usage chart:** a small usage chart style for the key's page, from the chart tokens.
