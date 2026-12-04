# 46 · Connecting Whity to CRMs, ERPs and other business systems

**Status: decided by the owner on 3 December 2026 (WHIT-1490): "Accept all", every question in section 11 as recommended.** The register rows are CN.1–CN.7. Built so far: API keys (WHIT-1497) and webhooks (WHIT-1505). On 3 December 2026 the owner asked for Whity "to work with all industry standards... CRMs, ERPs, etc".

The answer has three layers, built in this order:

1. **An open platform in core, free.** API keys, webhooks and outside ids. Any system, or a tool such as Zapier, Make or n8n, can then connect without waiting for Whity to build a connector.
2. **Standard files in core, free.** The formats that accountants, banks and other systems already exchange.
3. **Connectors as paid plugins.** Ready-made two-way links to named products, all built on one shared framework.

## 1. What exists today (origin/develop, 3 December 2026)

| Part | State | Where |
| --- | --- | --- |
| REST API | About 970 paths in `openapi.json`, permission-checked and kept to one workspace. Its only security scheme is a JWT bearer token. | `public/openapi.json`, `src/Api` |
| Events | A durable event log with an outbox, retries and dead letters. CRM, quotes, invoices, payments, stock, orders, bookings, documents and proposals all write to it. | ADR 0013, `src/Core/Events`, `sdk/src/Hooks` |
| Data feed for BI tools | Read-only OData v4 with feed keys; money datasets are live. | Section 43 |
| Import | One import engine for contacts, items, opening stock, supplier prices and proposal options. | `src/Core/Import`, section 34 §6 |
| MCP | Agents reach the API with Whity ID OAuth tokens. | ADR 0015, `src/Mcp` |
| Calendar | `.ics` files and links. | `src/Core/Calendar/Ics.php` |
| E-invoicing | An extension point for tax authorities, with no connector on it yet. | `Contribute\WorkspaceEInvoicing`, AC.22 |
| Outside ids | One `external_ref` each on invoices, payments, orders, deals, leads and time entries. Contacts and items have none. | migrations 321, 350, 351, 374, 378, 381 |
| Sync contract | Change feed, versions and conflict detection, used by Whity Desktop for plugin tables. | `sdk/src/Sync` |

## 2. The gaps

| Gap | What it blocks | Here |
| --- | --- | --- |
| No long-lived credential for the API | Every integration. Feed keys only read the data feed. | §3 (WHIT-304) |
| No outgoing webhooks | Other systems must poll to learn about a new deal or a paid invoice. ADR 0008 chose webhooks in June; they were never built. | §4 (WHIT-302) |
| No outside id on contacts and items, and only one per record elsewhere | Two systems cannot agree on which record is which | §5 |
| No shared connector framework | Each connector would invent its own sign-in, mapping, retries and error screen | §6 |
| No UBL, SAF-T or bank statement files | Accountants, tax offices and banks | §7 |
| No SCIM or SAML | Companies that manage staff in Entra ID, Okta or Google Workspace | §8 (WHIT-215, WHIT-208) |

## 3. API keys (core)

- **Two kinds.** A **personal key** acts as the person who made it. A **service key** belongs to the workspace and survives that person leaving; it acts through a service account with its own role.
- **Same rules as feed keys** (DF.11–DF.14). Only a hash is stored. The key is shown once, is sent as Bearer and never in an address, and expires after 1 year by default. "Never" is for owners and admins.
- **Scopes narrow, never widen.** A key lists areas (contacts, sales, money, stock, calendar, documents) with read or read and write. Each call needs both the scope and the person's or role's permission at that moment.
- **Never reachable with a key:** sign-in and security settings, members and roles, keys themselves, billing, and the operator console.
- **Safe repeats.** `POST` accepts an `Idempotency-Key` header and returns the first result again for 24 hours.
- **Limits.** Per key and per workspace, answered with `429` and `Retry-After`. Calls count on the API meter (BM.17).
- **A published contract.** `/api/v1` and a smaller public reference made from `openapi.json`. Only routes marked public carry the promise: additive changes only, and 12 months' notice before removal. The other routes stay internal.

## 4. Webhooks (core)

- **Subscriptions** hold an address, a list of events and a secret, under Settings › Connections.
- **The format is [Standard Webhooks](https://github.com/standard-webhooks/standard-webhooks/blob/main/spec/standard-webhooks.md):** the `webhook-id`, `webhook-timestamp` and `webhook-signature` headers, signed with HMAC-SHA256, with two live secrets while one is being replaced. Receivers can use existing libraries.
- **The payload is thin:** event name, time, record type, id and a link to read the record. The receiver then reads it with its own key, so a webhook never carries more than its key may see. A subscription may ask for the full record, filtered by its owner's permissions at the time of sending.
- **Public event names** are a declared catalogue with a schema for each event, not every internal hook. Vetoing events such as `sales.quote.sending` are never published.
- **Delivery** runs from the outbox through a queue of its own, so one slow receiver cannot hold up others. It retries for 3 days with growing gaps. After that the subscription is paused and its owner told. Deliveries are at least once and may arrive out of order; the id lets the receiver drop repeats.
- **Delivery log:** 30 days of attempts with the response code, Send again, and Send a test.
- **Safe addresses:** HTTPS only, and no private, loopback or metadata addresses. This is checked when the subscription is saved and again at the moment of connecting, with no redirects followed.
- **Incoming webhooks** are the other direction: an address that posts a message to a chat channel (section 47) or starts an automation (WHIT-795).

**Built in WHIT-1505.** What the points above left open:

- A webhook works as a person. Whoever changes its address, its events or what it sends becomes that person, so nobody can have another person's records sent to an address of their own.
- A webhook whose person can no longer see what it sends is paused. Resuming it goes on as the person who resumes it.
- Nothing is sent while a webhook is paused, and what happens meanwhile is not sent later. Deliveries that were given up can be sent again one by one.
- The old secret signs too for 3 days after it is replaced. A `410` pauses at once.
- Contacts have events of their own now: `contact.created` and `contact.updated`.
- Contacts made by expenses, and a person's own profile linked to a contact, raise no event yet.

## 5. Outside ids (core)

One table, `external_links`: workspace, connection, record type, Whity id, the outside system's id, its version or change mark, and when it was last seen. It is unique both ways for each connection. One contact can then be known to HubSpot, QuickBooks and a shop at once.

The existing `external_ref` columns stay, because they make a plugin's write safe to repeat, which is a different job.

`GET /api/v1/contacts?external=hubspot:123` finds a record by its outside id. A record's page shows "Also in HubSpot" with a link.

## 6. Connectors

### 6.1 The framework (core and SDK)

A connector is a plugin that implements `Contribute\ConnectorInterface` (additive, SDK 1.x). Core owns everything that is the same each time:

| Core does | The connector does |
| --- | --- |
| The connection: OAuth 2.0 with PKCE or a key typed by the workspace, stored encrypted, refreshed and revoked | Says which sign-in it needs and which scopes |
| The schedule, the queue, rate limits, retries and cursors | Reads one page of changes; writes one record |
| Matching and `external_links` | Suggests match fields |
| The field mapping screen, with sensible defaults | Lists the outside fields, including custom ones |
| Conflicts, the sync log and the "Needs attention" list | Turns the outside error into a sentence a person can act on |

**Rules for every connector:**

1. **One side owns each field.** The person chooses per record type: Whity leads, the other system leads, or the newest change wins. Money is never "newest wins".
2. **Preview before the first sync.** It shows how many records will be matched, created and skipped, and writes nothing until a person accepts.
3. **Nothing is deleted across systems.** A deletion on one side archives or unlinks on the other.
4. **Issued invoices and posted entries are never changed by a sync.** A correction is a credit note, as everywhere else (AC.\*).
5. **No echoes.** A change that came from a connection is not sent back to it.
6. **Disconnecting keeps the data** and stops the sync.

### 6.2 Which record goes where

| Whity | CRM products | Accounting and ERP products |
| --- | --- | --- |
| Contacts (companies and people) | Accounts or companies, and contacts | Customers and suppliers |
| Leads, deals, stages | Leads, deals or opportunities, pipelines | – |
| Activities and next steps | Calls, meetings, tasks | – |
| Items, prices, stock | Products | Items, price lists, stock levels |
| Quotes, orders | Quotes | Sales and purchase orders |
| Invoices, credit notes, payments, bills | Read-only summary | Invoices, credit notes, payments, bills |
| Accounts, taxes, journals | – | Mapped once; journals go out as totals |

### 6.3 Which products first (Q3)

| Order | Product | Direction | Why, and what to know |
| --- | --- | --- | --- |
| 1 | **HubSpot** | Two-way contacts, deals and activities | A common CRM for small companies. Build on its dated API versions: HubSpot is [retiring the older versions and app types](https://developers.hubspot.com/changelog/legacy-apis-and-legacy-apps-whats-going-unsupported-and-when), so a v3 connector would be out of date soon after it shipped. |
| 2 | **Odoo** | Two-way contacts, items, orders and invoices | Its documentation covers Jordan's tax rules, and it is both a CRM and an ERP. Build on its JSON-2 API; the older XML-RPC is [deprecated since Odoo 19](https://www.cybrosys.com/blog/how-to-migrate-xml-rpc-and-json-rpc-integrations-to-json-2-in-odoo-20). Not every Odoo plan includes API access. |
| 3 | **QuickBooks Online** | Out: invoices, payments, customers. In: accounts and taxes | For companies whose accountant stays in QuickBooks. Intuit [meters calls that read data](https://developer.intuit.com/app/developer/qbo/docs/learn/limits-and-throttles), so the connector must read changes only. |
| 4 | **Salesforce** | Two-way accounts, contacts, leads and opportunities | Larger companies. Its sign-in rules for outside apps need checking before design. |
| 5 | **Xero, Zoho, Microsoft Dynamics 365** | As QuickBooks or HubSpot | On demand |
| Later | **SAP (S/4HANA, Business One), Oracle NetSuite** | Per customer | Long projects with their own consultants. The API, webhooks and OData feed serve them until a customer pays for a connector. |

**Zapier, Make and n8n come before all of these.** One small app on each, made from the public API and webhooks, covers the thousands of products that Whity will never build for. They are free, because Whity makes no outside call on the workspace's behalf: the automation tool calls Whity.

## 7. Standard files (core)

| Standard | Use | Direction |
| --- | --- | --- |
| **UBL 2.1** | Invoices and credit notes as XML. It is the format [JoFotara takes](https://www.odoo.com/documentation/19.0/applications/finance/fiscal_localizations/jordan.html) and the base of Peppol. Core writes the file; the JoFotara plugin adds Jordan's rules and sends it. | Out first, then in as a draft bill |
| **Peppol BIS Billing 3.0** | A stricter profile of UBL for Europe and the Gulf. Sending needs a certified access point, so that part is a paid plugin. | Out |
| **SAF-T** | The ledger, invoices and payments for an auditor (DF.18) | Out |
| **camt.053, MT940, OFX, CSV** | Bank statements (AC.16) | In |
| **vCard 4.0** | Contacts | Both |
| **iCalendar** | Built for bookings and events | Both |
| **GS1 barcodes, GTIN** | Items. Core has a barcode field; add GTIN check digits. | Both |
| **CSV and Excel** | Every list, with the columns the import reads, so a file exported from one workspace imports into another | Both |

**Switching to Whity:** import presets that already know the column names in the export files of HubSpot, Salesforce, Zoho, Odoo, QuickBooks and Xero. Add import kinds for leads, deals, activities, opening balances and open invoices. This is the cheapest way to help a company move, and it needs no connection to the old system.

## 8. Staff sign-in and directories

- **SCIM 2.0** (RFC 7643 and 7644): Entra ID, Okta and Google Workspace create, update and switch off staff. Groups map to roles. It is in core, because the directory calls Whity (WHIT-215). A directory can never make or remove an owner.
- **SAML 2.0** (WHIT-208): OIDC sign-in already exists. On app.whity.dev sign-in belongs to Whity ID, so SAML goes there once, and in core only for self-hosted installs.

## 9. Screens, permissions and agents

- **Settings › Connections** gathers four things: connected products, API keys, webhooks, and the data feed ("Connect a tool"). A connected product's page shows its state in words ("Working. Last synced 2 minutes ago"), what syncs, the mapping, the log and Needs attention.
- **Permissions:** `api_keys:use`, `api_keys:manage`, `webhooks:manage`, `connections:manage`. Owners and admins get them; nobody else does by default.
- **Inbox:** a connection that needs a new sign-in, a paused webhook and records that cannot sync each appear once, for the people who can fix them.
- **Agents** may read a connection's state and log. They cannot make keys, see secrets, or connect or disconnect a product.
- **Audit:** every key, subscription, connection and mapping change is recorded. A record changed by a sync names the connection as its author.
- **Arabic, and phones:** every screen in both languages and at phone width. Outside product names stay in their own letters.

## 10. Build plan

| Milestone | Holds | Migrations |
| --- | --- | --- |
| **X1** | API keys, scopes, service accounts, limits, `Idempotency-Key`, the Connections page | 2 |
| **X2** | The public event catalogue, webhooks, the delivery log | 2 |
| **X3** | The public API reference and the promise on it; Zapier, Make and n8n apps (own repositories) | 0 |
| **X4** | Import presets and the new import kinds; export with matching columns; vCard | 0–1 |
| **X5** | `external_links`, the connector framework and its SDK contract, with a fake product for tests | 2–3, one SDK minor |
| **X6** | The HubSpot connector (plugin repository) | – |
| **X7** | UBL 2.1 out, then in; bank statement files | 1 |
| **X8** | The Odoo connector, then QuickBooks Online | – |
| **X9** | SCIM; SAML in Whity ID | 1 |

X1 comes first, because the others need a credential. X2, X4 and X7 can then run side by side. X5 needs X1 and X2. F3 and F4 of the data feed (section 43) are separate and already approved.

**JoFotara** (AC.22) needs UBL from X7. If Jordanian customers need it first, X7's outgoing half moves ahead of X2 (Q4).

**Proven end to end:** CI runs a small outside system that makes a contact with a key, receives the signed webhook, checks the signature, reads the record back, and is refused another workspace's record. Each connector is also tried against the real product's developer account before release.

## 11. Questions for the owner (all accepted as recommended, 3 December 2026)

1. **Open platform first?** **Recommended: yes.** API keys, webhooks, and Zapier, Make and n8n before any named connector.
2. **What is paid?** **Recommended:** API keys, webhooks, files, import presets, SCIM and the automation-tool apps are core and free. Connectors that call an outside product are paid plugins, per workspace (BM.14, BM.16). API calls count on the meter, which only warns for now.
3. **Which products first?** **Recommended:** HubSpot, Odoo, QuickBooks Online, then Salesforce. This is a judgement about small and medium companies in Jordan and the region, not customer data. If Ala'a or Bader hear other names from prospects, those should win.
4. **JoFotara before webhooks?** **Recommended: yes, if the first Jordanian customers will issue invoices from Whity.** Otherwise keep the order above. Bader should confirm who must report and from when; the sources found were software vendors, not the tax department.
5. **Who may make API keys?** **Recommended:** owners and admins only at first.
6. **SAML in Whity ID or in core?** **Recommended:** Whity ID, so it is built once; core only for self-hosted installs that ask.

## 12. Asks for the brand team

- Settings › Connections: the list, a connected product, field mapping, the first-sync preview, and Needs attention.
- The API key and webhook sheets, including the moment a secret is shown once.
- A rule for outside product logos, following each vendor's brand terms. Until then, names only.
