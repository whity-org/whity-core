# Export and deletion: the plan for M3 and M4

**Status: decided on 22 December 2026 ("Accept all", section 8). Nothing here is built yet.** The design is section 36, 4.5 and 4.6 (MW.5, MW.6, "Accept all" on 22 November 2026). This plan says how to build it safely, and where the code has shown that the design needs a change. Tickets: WHIT-1367 (M3) and WHIT-1368 (M4).

## 1. In short

- **One list drives both.** Every place a workspace's data lives gets one entry that says how it is exported and how it is deleted. CI fails when a table has no entry.
- **Export first.** It only reads, so it proves the list is complete before anything deletes with it.
- **Closing changes no data.** Everything stops because the workspace is marked Closing, not because rows were switched off. Keep the workspace removes the mark.
- **The purge goes table by table, can stop and carry on, and checks itself.** The workspace counts as deleted only when a scan of the live database and of the file storage finds nothing left except a short, named list.
- **Should deleting be offered before the export? No.** See section 7.

**What the code showed that the design didn't say:**

| Finding | What it means |
| --- | --- |
| Seven ledgers refuse deletes while the workspace's `tenants` row exists (stock, accounting, deal moves, published proposal options, price checks, state changes, loyalty points). The design keeps that row as a tombstone | Without a change to those triggers, a purge that keeps the row can't delete them. This needs a migration (4.4) |
| `StorageDriverInterface::put()` takes the whole file as a string | A 2 GB export can't be stored that way. Storage needs a way to write from a stream, or the export comes in parts (3.3) |
| Plugins hear about a deletion only through a hook they may ignore, and their tables have no foreign key to `tenants` | A plugin can leave data behind without anyone knowing. The purge has to look for itself (5) |
| A plugin can declare a table "global" that still holds workspace data. Whity Pay does: `whity_pay_customers` (by `subject_ref`) and `whity_pay_workspace_hooks` (by `tenant_id`) | The declaration can't be trusted for deletion. The scan reads the real columns |
| A workspace with its own storage falls back to the installation's when its plan loses that entitlement | Its files can be in two places. Both are checked |
| `backup-db.sh` copies the database, not the files. It deletes its local copies after 14 days and leaves remote copies to the bucket's own rule | How long a copy lives depends on those rules (4.6) |
| Restoring a backup brings a deleted workspace back | Restoring needs a step that deletes it again (4.6) |

## 2. Where a workspace's data lives

Counted on `develop` on 22 December 2026.

| Place | What is there | Export | Deletion |
| --- | --- | --- | --- |
| **Core tables with `tenant_id`** (324 in `TenantOwnedTables`) | Nearly everything: people's memberships, contacts, documents, chat, calendar, stock, sales, accounting, settings, keys, jobs, usage | By the list in 3.2 | Deleted, except those kept in 4.5 |
| **Core tables that belong to a workspace through a parent** | `role_permissions` and `plugin_role_approvals` (through `roles`), `email_sign_in_codes` (through `forms`), `platform_plans`, `platform_rules`, `platform_categories`, `platform_customers` (through `platforms`) | With the parent | Go with the parent; the scan checks them by joining to it |
| **Rows that name this workspace from inside another one** | `chat_participants.from_tenant_id`, `loy_entries.funded_by_tenant_id`, `platform_vendors`, `platform_applications`, `platform_subscriptions`, `two_factor_recovery_requests.first_approver_tenant_id`, `native_sign_in_codes.provider_tenant_id` | Not included, except this workspace's own vendor record | Section 4.4, step 5 |
| **The workspace's own row** | `tenants`: names, handle, branding address | Yes | Becomes the tombstone |
| **People** | `profiles`, `profile_emails`, sign-in methods, devices | Name and work address of its staff, as the workspace sees them | **Never.** An account belongs to the person |
| **Files** | `tenants/{id}/…` in the storage driver: documents, form uploads, chat attachments, photos, visit files, branding, plugin files. `stored_files` lists most of them; branding and plugin files are not in it | Yes, from the storage listing, not only from `stored_files` | The whole prefix, in the installation's storage |
| **The workspace's own bucket** (`tenant_storage_config`) | The same prefix, in storage the customer owns | Yes | Ours to clean up only if they ask (question 3) |
| **Search** | No index. Search reads the tables | n/a | Nothing to clear |
| **Queue and schedules** | `jobs`, `scheduled_jobs`, `event_outbox`, `webhook_deliveries`, `notification_deliveries`. All have `tenant_id` | No | Not run while Closing; then deleted |
| **Counters** | `shared_store`: rate limits, usage counters, chat focus. Keys, not rows with a workspace. All expire | No | Left to expire; the longest lifetime is checked and written down in M4 |
| **Memory of running workers** | Permissions and settings kept per request or for a short time | No | Permission cache cleared; workers check the state on every request |
| **Live updates** | Mercure keeps nothing | n/a | Open connections closed when Closing starts |
| **Sessions and tokens** | `sessions`, `api_keys`, `mcp_tokens`, `mcp_connected_apps`, `feed_keys`, calendar links, public links | No | Members' sessions end when Closing starts; keys are refused then and deleted at the end |
| **Other companies' systems** | Subscription at the payment provider, OAuth access at connected services, webhooks registered there, push addresses | A list of what is connected, without keys | Renewal stopped; OAuth access handed back where the service allows it. What they hold stays with them, and the page says so |
| **Logs and error reports** | Ids, sometimes an address | No | Expire by the operator's own setting |
| **Backups** | Whole-database copies | n/a | Age out (4.6) |
| **Plugin tables** | Any table a plugin created | Section 5 | Section 5 |
| **Copies made by people** | Downloads, emails, synced calendars, the data feed's readers | n/a | Outside Whity; the page says so |

**The list in code.** `WorkspaceData` maps every core table to one of `delete`, `with parent`, `keep` (with a reason) or `clear a column`, plus how it is exported or why it is not. `WorkspaceDataTest` builds the schema from the migrations and fails when a table with `tenant_id`, or a column ending in `_tenant_id`, has no entry. `TenantOwnedTables` is already held to the migrations in the same way.

## 3. M3: Download everything

### 3.1 How it works for the owner

1. An owner presses **Download everything** on the workspace's page. Only owners can, because the copy holds more than any single role sees. They confirm it's them first, as for handing over ownership.
2. A background job builds it. The page shows "Preparing your copy" and can be left.
3. The owners get a notification and an email with a link to the page, never to the file itself. The file is downloaded through an address that checks the owner is signed in.
4. It is deleted after 7 days. One export runs at a time per workspace, and at most one a day.
5. Asking for it and downloading it are both in the audit log, and the other owners are told.

### 3.2 What is in it

| Folder | Holds |
| --- | --- |
| `README.txt` | What each file is, in English and Arabic, and what was left out and why |
| `data/*.json` | One file per kind of record, one record per line, with the ids that link them |
| `tables/*.csv` | What people open in a spreadsheet: contacts, bookings, quotes, orders, invoices, items, stock levels, the accounting books |
| `files/` | Files under readable names, with a list that ties each to its record and its checksum |
| `documents/` | The issued PDFs, exactly as issued |
| `plugins/{plugin}/` | Each plugin's part |
| `manifest.json` | Core version, date, and the number of records per kind and the checksum of each file |

**Left out, and the README says so:**

- **Secrets:** every password, key, token, hash and encrypted value. The list is by column and allows what is named, so a new column stays out until somebody adds it.
- **Working data:** jobs, sessions, drafts of messages, presence, delivery attempts, counters.
- **What the owner may not read today** (question 1): direct messages they are not in, and reviewers' private notes. The README gives the number left out.
- **Private chats** (design section 51, WHIT-1742): conversations of the kind `private` with their messages and files, and the tables `private_chats` and `private_chat_people`. They are other people's words, and the owner can't read them in Whity, so they stay out like direct messages, with their number given. The export names what may leave: conversations with customers and public team channels. Every other kind of conversation, one added later too, stays until somebody decides on it. Deletion takes them all: every one of these tables has a `tenant_id`.
- **Other workspaces' data:** a platform's vendors and customers beyond what its owner already sees, and other workspaces' names in shared chats beyond what the chat shows.
- **Whity's own invoices** are included as PDFs. The payment provider's references are not.

### 3.3 How it is built

- The job reads in one repeatable-read transaction per kind, in pages, always with this workspace's id. It uses the same tenant guard as every other query.
- It writes to a temporary file and then into storage from a stream. **Storage needs `putStream()`** on both drivers (S3: multipart upload). If that is not wanted, the export comes in parts of at most 500 MB.
- The temporary file needs free disk of about the size of the export. The job checks first and says plainly when there isn't enough.
- If a file is missing in storage, the export carries on, lists it in the README and says so on the page. It never pretends to be complete.
- If a plugin's part fails, the same.

**Tests.** Two workspaces filled in every table: the export of one holds none of the other's marker text, including names, addresses and file names. Every record count in the manifest equals a direct count. Known secrets planted in every secret column never appear in the ZIP.

## 4. M4: Deleting

### 4.1 Four states

`active` → `closing` → `purging` → `deleted`

- **active → closing:** an owner, with the typed handle and an identity check.
- **closing → active:** any owner, with **Keep the workspace**.
- **closing → purging:** only the daily job, only after 14 days, and only if nothing blocks it. The database checks this too: a trigger on `tenants` refuses `purging` before `deletion_purge_at`.
- **purging → deleted:** only when the checks in 4.7 pass. There is no way back from `purging`.

### 4.2 What blocks a deletion

**At the start, the page says what to do first:**

| Blocks | Because |
| --- | --- |
| It is the System workspace | It holds the installation |
| It runs a platform that other workspaces sell on | Deleting it would delete their vendor records and their customers' sign-ups. Close the platform first |
| A customer's payment or refund is still in progress | The money would arrive with no record of it |
| Documents or invoices are being sent to a tax authority right now | They must end as accepted or refused |
| The operator switched owner deletion off, or the installation can't create workspaces | On a single-workspace installation this would delete the whole installation. The design has the setting on by default; this plan turns it on only where people can create workspaces (question 4) |

**Doesn't block, but is said clearly:** other members, upcoming bookings, unpaid invoices to Whity, open conversations, other owners (they are told at once and can cancel), licences for the apps that end with the plan.

**At the end, the purge waits and the operator is alerted when:**

- a plugin refuses through `tenant.deleting`;
- an installed or removed plugin left a table with workspace data that nobody has described (section 5);
- file storage can't be reached;
- the subscription could not be ended.

The workspace then stays Closing and the job tries again the next day. The owners' page says it is taking longer.

### 4.3 Closing, and how Keep the workspace restores everything

**The rule: Closing adds one mark and changes no other row that Keep would have to put back.** One class, `WorkspaceLifecycle`, answers whether a workspace is open, and these ask it:

| Asked by | While Closing |
| --- | --- |
| Sign-in, switching, refreshing a session | Owners only. Others see who to ask |
| The payment wall | Reads for owners; writes refused, except Keep and Download everything |
| Public pages, booking, forms, chat, join, quotes | "This page is no longer available" |
| API keys, MCP, connected apps, data feed, calendar links, devices | Refused |
| Queue workers and the scheduler | Jobs wait and are not counted as failed. Export, emails about the deletion, and billing still run |
| Webhooks out, connector syncs, inbound messages | Stopped. Inbound gets a clear refusal, so the sender can try again |
| Counters of owned workspaces and handles | Still counted and still held |

**Keep the workspace** takes the mark away, turns renewal back on, tells the owners and members, and writes it to the audit log.

**What Keep can't bring back,** said on the page before the owner starts:

- Members sign in again.
- Emails and routines that were due in between are not sent late. They carry on from the next time.
- Messages refused in between arrive only if the sender's system tries again.
- Invitations and links whose time ran out stay expired.
- Renewal can't be turned back on if the paid period ended in between. The owner subscribes again.

**Customers' bookings.** The design says customers with upcoming bookings get one email but not clearly when. This plan sends it at the end, because an email at the start could not be taken back. A booking that falls inside the 14 days is the owner's to handle, and the page lists them first (question 2).

**As built** (M4d):

- Off by default everywhere: `workspaces.self_delete` ships as `off`. `auto` follows "people create their own workspaces", for later.
- The payment plugin stops and starts renewal through `RenewalControl` (SDK 1.245). A plugin without it still works; the page then asks the owner to cancel the subscription first. Ending the subscription for good is the plugin's, in `tenant.deleting`, and it can refuse there.
- Plugins hear that a workspace is closing or was kept (`workspace.deletion_scheduled`, `workspace.deletion_cancelled`). There is no separate event for the end: `tenant.deleted.async` is it.
- The emails can't be turned off. Members and customers are told nobody's name.
- Keeping it needs no identity check, because it only puts back what was there.
- The operator's Delete goes the same way: 14 days closed, and asked again while it is closing, it is deleted within the hour. It works from the System workspace only, asks "Confirm it's you" for each of the two steps, and no agent, connected app or API key reaches it.
- Keeping a workspace is noted outside the database, under `kept-workspaces/`. A backup from the days it was closing brings the request back; the purge sees that note and never carries it out. If the note could not be written, the workspace is kept all the same and the operator's activity log says so.
- A request whose date had passed more than two days before the worker first looked waits until the operator deletes it again. That happens after a restore, or when the worker stood still.
- Rows of other workspaces. A delete names the workspace, but a foreign key with `ON DELETE CASCADE` or `SET NULL` reaches any row that points there. `tests/Integration/workspace-links.txt` lists every such key, and a new one fails a test until it is added. By six of them a row of another workspace can point at this one, and is meant to go with it: a place, an application or a subscription on the platform it ran, the answers of such an application, and the notifications and paired phone of a browser session that was in this workspace. A row that points at it by any other key stops the deletion before anything is gone.
- A column named `*_tenant_id` that nobody has answered for stops it too, when a row of another workspace names this one there.

### 4.4 The purge, step by step

The daily job takes one workspace at a time, under a database lock, so two workers never purge at once.

1. **Ask.** Check 4.2 again. Dispatch `tenant.deleting`. Compare the database's real tables with the described ones. Nothing has changed yet, so any refusal is harmless.
2. **End billing** for good and end the licences.
3. **Point of no return.** In one transaction: `closing → purging`, end remaining sessions, and dispatch `tenant.deleted`, where plugins delete their own rows. If a listener throws, everything rolls back and the workspace stays Closing.
4. **Files.** List `tenants/{id}/` **with its closing slash**, so workspace 4 never matches 42, and delete each. This runs before the storage settings are deleted.
5. **Rows that name it elsewhere.** Other workspaces keep their own history. In their chats the person stays under their name and "Deleted workspace" replaces the workspace's. Points it funded keep the points and lose the link. Its place on a platform goes with it, as migration 406 has it.
6. **Tables,** children before parents, in batches of a few thousand rows. The order comes from the foreign keys and is checked in CI. Every statement is made by one function that always adds `WHERE tenant_id = :id`; it refuses id 0 and any workspace that isn't `purging`.
7. **Check** (4.7). Anything found goes back to step 4. After three rounds it stops and alerts the operator.
8. **Tombstone.** The names become "Deleted workspace", the logo and address are cleared, the handle goes to `tenant_handle_history` for 90 days, state `deleted`. `workspace.deleted` and `tenant.deleted.async` are sent, with the id only.

It can be stopped at any point and carries on, because each step only deletes what is still there. Nobody can see a half-purged workspace: from `purging` on it answers like one that doesn't exist.

**The seven ledgers.** Their triggers allow a delete only when the `tenants` row is gone. The migration changes the test to "gone, or `purging`". They stay closed to everything else, and 4.1's trigger decides when a workspace can become `purging`.

**The old operator route.** `DELETE /api/tenants/{id}` uses the same purge, so an operator can't leave half a workspace behind either. An operator may skip the 14 days only for a workspace that is already Closing.

### 4.5 What stays, and why

| Stays | Why |
| --- | --- |
| The tombstone row | The rows below point at it, and its id is never used again |
| `audit_log` and its seals | Evidence. The seals are one chain across all workspaces, so removing a row would break it for everybody |
| `invoices`, `invoice_lines`, `payment_transactions`, `promotion_redemptions` | Whity's own sales records to this customer |
| `affiliate_referrals` and commissions | Money owed to somebody else |
| `licensed_devices`, `device_activation_codes`, `device_activation_redemptions` | Tied to what was sold. The device's name is cleared |
| `tenant_handle_history` | 90 days, then deleted |

The workspace's **own** books and invoices to its customers are deleted. In many countries the business must keep those for years, so the page says it plainly: "You may have to keep your invoices and books by law. Download them first."

### 4.6 Backups

- On app.whity.dev, backups can hold a deleted workspace's data for up to 36 days after it is deleted. On a self-hosted server, the operator's own backup rules apply. (Owner, 22 December 2026.)
- The page and the last email say "Backup copies may still hold this workspace until whoever runs this site deletes them". They name a number of days only when the operator has set `workspaces.backup_days`, which counts every copy of a backup.
- **After a restore** the deleted workspace is back. The purge therefore also writes each deleted id and date to a small file in the installation's storage, outside the database. The restore guide gets a step, `whity-cli workspace:purge --again`, that deletes them again before the site opens. It works from the list, and only for ids on it.

### 4.7 How we know it is complete and touched nothing else

**On every purge, on the live database:**

1. Read the real schema (`information_schema`), not our list. For every table with `tenant_id` or a column ending in `_tenant_id`, count this workspace's rows. All must be zero, except those in 4.5.
2. Count the rows that hang on a parent, by looking for ones whose parent is gone.
3. List the file prefix again. It must be empty.
4. Repeat an hour later, for a worker that was still writing.
5. Keep the report (tables, counts, times; no content) in the audit log. The owners' last email says it is done only after this.

**In CI, with two workspaces filled in every table:**

1. **Nothing else changes.** Take a hash of every row and every file of workspace B. Purge A. Every hash is the same. B has the next id with the same first digits (4 and 42), the same people, the same contact addresses and file names, and shares a chat, a platform and loyalty points with A.
2. **Every table is filled.** The test fails if a table has no row for A before the purge, so a new table can't pass by being empty.
3. **No cascade crosses over.** For each foreign key that deletes or clears, the test checks that parent and child belong to the same workspace, or that the pair is on the short list in section 2.
4. **Stopping.** Kill the job after every step and run it again: same result.
5. **Refusing.** Purging an `active` workspace, workspace 0, or one before its date is refused by the code and, separately, by the database.
6. **Keep.** Hash everything, close, keep, hash again: only the audit log, the sessions and the notifications differ.
7. All of it on PostgreSQL. SQLite doesn't have the same triggers.

**First use.** A `--dry-run` that prints the counts, tried on a restored copy of a backup. Then one test workspace of ours on app.whity.dev. Only after that is the button shown to owners.

## 5. What plugins must do

| Must | How |
| --- | --- |
| **Say which tables hold workspace data** | `PluginTablesInterface::getOwnedTables()`, which exists. A table with a workspace in it is `SCOPE_TENANT`. The SDK's linter will refuse `SCOPE_GLOBAL` for a table with a `tenant_id` column |
| **Say how, when there is no `tenant_id`** | For a table such as `whity_pay_customers`, which names the workspace another way, listen to `tenant.deleted` and delete there |
| **Clean up outside** | In `tenant.deleting`: stop what charges money, and refuse if it can't be stopped. In `tenant.deleted.async`: hand back access at other services |
| **Add to the export** | `Contribute\WorkspaceExportPart` |
| **Keep files in the plugin file store** | They are then under the workspace's prefix and go with it |
| **Not delete on Closing** | Nor when the plugin is switched off. `onWorkspaceDisabled()` already says so |

**What core does by itself.** After the plugin's own clean-up, core deletes the workspace's rows from every declared `SCOPE_TENANT` table, so a simple plugin needs no code. The scan in 4.7 also covers tables of disabled and removed plugins. A table with rows of the workspace that no plugin declares stops the purge before anything is deleted, and the operator is told its name. So does a table with rows and no `tenant_id`, because nobody can tell whose they are.

A plugin with no export part doesn't stop an export. The README names the plugin and says its data isn't included, and the deletion page repeats it before the owner confirms.

**First changes needed:** Whity Pay declares the two tables above correctly, listens to `tenant.deleted`, and can cancel a subscription.

## 6. Migrations, SDK and pull requests

Numbers, from the maintainers: M3 has migration 473 and SDK 1.244; M4 has migration 474 and SDK 1.245.

| | Migration | SDK |
| --- | --- | --- |
| **M3** | `workspace_exports`: workspace, who asked, state, size, file, counts, expiry | `Contribute\WorkspaceExportPart`; `putStream()` as a separate optional interface, so existing drivers keep working |
| **M4** | On `tenants`: `lifecycle`, `deletion_requested_at`, `deletion_requested_by_profile_id`, `deletion_purge_at`, with the trigger from 4.1; the seven ledger triggers; the audit trail needs none | Events `workspace.deletion_scheduled`, `workspace.deletion_cancelled`, `workspace.deleted`; cancelling as a separate optional interface beside `BillingPortal`, because adding a method to it would break every payment plugin on SDK 1.x |

| PR | What | Visible to people |
| --- | --- | --- |
| M3a | `WorkspaceData`, its test, and the two-workspace fixture that fills every table | No |
| M3b | The export job, `putStream()`, the SDK part | No |
| M3c | The button, page, emails | Yes: Download everything |
| M4a | The states and `WorkspaceLifecycle` in every place in 4.3, with nothing that sets Closing | No |
| M4b | The purge, the checks, `--dry-run`, the operator route on top of it | Operators only |
| M4c | Whity Pay: tables, clean-up, cancel | No |
| M4d | The deletion page, emails, Keep the workspace | Yes, after the first use in 4.7 |

## 7. Could deleting come before the export?

**No, not for owners.** Three reasons:

1. **The owner would have no way to keep a copy.** They would lose contacts, issued documents and books that the law may ask for later. The page can't offer "Download everything first" when it doesn't exist.
2. **The same list does both jobs.** Export uses it to read. A mistake there is a missing file that somebody notices. The same mistake in a deletion can't be put right. It should be proven on the export first.
3. **We promise that people can export everything at any time** (BM.11). Deleting first would break that promise in the worst way.

**What could come earlier, if it is needed:** operators deleting on written request, after M4b, with a database copy handed over by hand. An empty workspace, made by mistake, could also be offered earlier: no contacts, documents, files, bookings, invoices or other members. It still needs the purge, so it saves little time. This plan recommends neither until somebody asks.

Until then a person who wants out can hand the workspace over and leave, or ask us.

## 8. Decided by the owner

All five as recommended ("Accept all", 22 December 2026). In the register as MW.10 to MW.14.

1. **Direct messages and reviewers' private notes in the export.** **Left out, with the number given.** An owner can't read them in Whity today, and an export should not become a way to. (Alternative: include them and tell all members beforehand.)
2. **When customers with bookings are told.** **At the end of the 14 days, with bookings inside the 14 days listed for the owner at the start.** (Alternative: at the start, and again if the workspace is kept.)
3. **The customer's own bucket.** **We leave its files there and say so; the bucket is theirs.** (Alternative: a tick to delete them too.)
4. **Where owners may delete.** **On by default only where people can create workspaces.** The design had it on everywhere, which on a single-workspace site would let one person delete the site.
5. **A deleted workspace's audit log.** It keeps names and addresses of people. **Kept, as decided; how long is set under the retention question that is still open (CO-6).**
