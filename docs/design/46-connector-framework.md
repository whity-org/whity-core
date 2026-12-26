# 46 · The connector framework (X5, WHIT-1583)

**Status: spec for WHIT-1583, built in the same pull request.** It is milestone X5 of section 46 (§6.1 and §5), on the decisions CN.1–CN.7 and the owner's business model of 21 November 2026: core and its framework are free; each connector that calls an outside product (HubSpot, Odoo, QuickBooks, Google and Outlook calendars) is a paid plugin built on it.

Core owns everything that is the same for every connector. A connector plugin only says which sign-in it needs, reads one page of changes, writes one record, and turns the other system's fields into Whity's and back.

## 1. What it reuses

| Need | Reused from |
| --- | --- |
| Secrets at rest | `EncryptedSecretStore` (the instance key ring), listed in `SecretLocations` so a key rotation re-encrypts them |
| The queue, retries and the worker | `QueueService`, `JobRunner`, `queue:work`; `schedule:run` queues what is due |
| Rate limits | `RateLimitStoreInterface` over the shared store, the same counters the API uses |
| Safe outgoing calls | `Http\Outbound\HttpClient` with `AddressPolicy::publicOnly()` for any address a person typed (as webhooks, X2) |
| The Connections page, `connections:manage` | Settings › Connections from X1 and X2 (§9). The permission is new here, granted like `webhooks:manage` |
| Plugin registries switched off per workspace | The `Gateways` pattern: `offer()`, and `PluginWorkspaceGate` so a plugin off in a workspace offers nothing there |
| Waiting for you | An inbox source, as `WebhooksInboxSource` |
| Audit | `connection.*` actions in `AuditSentences`, area security |

## 2. Data model (migrations 424–426)

**424 `connections`**: one row per workspace and connected account.

| Column | Holds |
| --- | --- |
| `tenant_id`, `provider`, `plugin` | Whose, which connector (its key) and which plugin offered it |
| `name` | What people call it, by default the product's name and the outside account |
| `profile_id` | The person it acts as: whoever connected it or signed in again last. Writes in Whity are theirs, and the log names the connection |
| `status` | `connecting`, `preview`, `active`, `paused`, `needs_sign_in`, `failing`, `disconnected` |
| `auth_kind` | `oauth2` or `api_key` |
| `secret_encrypted` | One encrypted JSON: access and refresh tokens, or the typed key and its fields. Never returned, never logged |
| `token_expires_at`, `scopes` | When the access token runs out; what was granted |
| `account_id`, `account_label` | The outside account (a HubSpot portal, an Odoo database), shown in words |
| `oauth_state_hash`, `oauth_verifier_encrypted`, `oauth_started_at` | The sign-in under way: only the hash of `state`, the PKCE verifier encrypted, 15 minutes to finish |
| `settings` | JSON: which sync jobs are on, and who leads for each record type (`whity`, `outside`, `newest`) |
| `preview` | JSON: the first-sync counts a person accepts (§6.1 rule 2) |
| `last_error`, `attention_since`, `last_sync_at` | What a person reads on the page |

`connections:manage` is added and granted to the roles holding `settings:write` (Owner and Admin), as `webhooks:manage` was.

**425 `external_links`** (section 46 §5): workspace, connection, `record_type`, `whity_id`, `external_id`, `external_version` (the outside change mark last read or written), `whity_version` (the Whity change mark after the last write by this connection, which is how echoes are stopped), `last_direction`, `last_seen_at`. Unique both ways for each connection and record type. The existing `external_ref` columns stay for their own job.

**426 `connection_sync_jobs` and `connection_sync_log`**

- `connection_sync_jobs`: one row per connection and declared sync job: its `cursor` (opaque text the connector gave back), `next_run_at`, `attempts`, `waiting_until` (rate limited or backing off), `last_run_at`, `last_success_at`, `last_error`.
- `connection_sync_log`: what happened, for admins: a run with its counts (read, created, updated, linked, skipped, failed), a record that could not sync with its outside id and the connector's sentence, a sign-in, a pause. Kept 30 days, pruned daily as webhook deliveries are.

All four tables are tenant-owned. The worker's unpredicated reads (what is due across workspaces, the prune) carry `@tenant-guard-ignore`, as the job queue and webhooks do.

## 3. Sign-in

- **OAuth 2.0, authorization code with PKCE (S256).** Core makes `state` (random, its hash kept) and the verifier, sends the person to the connector's authorize address, and finishes on the web app's page `/admin/settings/connections/oauth`, which hands `code` and `state` to the API under the person's own session. Core exchanges the code, keeps the tokens encrypted, and refreshes the access token when it has under 2 minutes left. A refresh the other side refuses (`invalid_grant`, 400 or 401) sets `needs_sign_in`; anything else is tried again later.
- **The OAuth app is the plugin's.** A connector gives its client id and secret from its own plugin secrets at the moment of sign-in. On app.whity.dev that is the operator's app; a self-hosted install registers its own. The redirect address is `{FRONTEND_URL}/admin/settings/connections/oauth`.
- **API keys and other typed fields** (Odoo needs an address, a database, a user and a key). The connector lists the fields; the person types them; they are stored encrypted as one secret. An address a person typed is only reached through `AddressPolicy::publicOnly()`.
- **Every sign-in is checked** by asking the connector who the account is before anything is saved as connected.
- **Disconnect** revokes the token where the connector has a revoke address (best effort), wipes the secret and keeps the data and links (§6.1 rule 6). Deleting a disconnected connection removes its links and log.

## 4. The sync engine

- **One job name**, `core.connectors.sync`, with `{connection, job}`. The idempotency key `connector-sync-{connection}-{job}` keeps one queued at a time. `schedule:run` queues each job that is due (every 15 minutes by default, never under 5).
- **Pages.** A run asks for at most 10 pages. Each page's writes, links and new cursor commit in one transaction, so a run cut off half way repeats at most one page, and that repeat writes nothing new: the outside version on the link says it was seen.
- **Cut off** (WHIT-2036). A run whose worker was gone counts as a failed run and is tried again after the usual pause. A new record is noted in `connection_sync_sending` (migration 502), committed, before the call goes out, and the note goes in the transaction that keeps the link. What is left after a cut may have arrived, so nothing sends it again by itself, later edits included. Only our own reference coming back links it; the same name or email is no proof, and when two come back with the reference, together or later, neither stays linked and the page says so. Otherwise it waits on the connection's page, where a person looks in the other product and presses Send it again. The rest of the sync goes on. No answer (a timeout, a 5xx) is tried again under the same reference, three times at most; then the record waits for a person too, and the ones behind it go on. A linked record's change is set aside after three, with **Try again** on the page; its next edit goes out too. Where a record with the same email came in, the page names it, and **It's already there** links the two after the product says it still has it (`Connectors\FindsRecord`). **Leave it, don't send** settles any of them: the record is never sent by itself then, later edits included. All three are for people only and in the audit log. A record archived in Whity leaves the list, and is unsure again if it returns.
- **Idempotent writes.** In: an outside id already linked updates that record, only when its outside version changed; one not linked is matched by the mapper's match fields (an email for a contact) or made, then linked. Out: a record whose link already carries its present Whity version is skipped; a write the outside system answered is linked with what it said.
- **No echoes** (§6.1 rule 5): a change that came from a connection is not sent back to it, by `whity_version`.
- **Matching before sending**: after the first sync is accepted (or the cursors are reset), an outbound job waits until every inbound job for the same kind of record has read the other side once, so a record both sides already have is matched and linked, not created twice.
- **Who leads** (§6.1 rule 1), per record type: `whity` (outside changes to a linked record are not applied), `outside` (Whity's changes to a linked record are not sent) or `newest`. Money is never `newest`.
- **Nothing is deleted across systems** (rule 3): a record gone on the other side is unlinked and logged.
- **Retries with backoff**: 1, 5, 15 and 60 minutes, then every 6 hours. After 8 failures in a row (about a day) the connection is `failing` and waits in Waiting for you; it still tries every 6 hours.
- **Rate limits on the queue.** A connector declares calls per window for one connection, and may declare one for the whole product across all workspaces (an app-wide limit such as HubSpot's). Each page counts as one call. When a bucket is empty the job is put back for the seconds left; a 429 from the other side does the same with its `Retry-After`. Nothing waits inside a worker.
- **Errors in words.** A connector throws `ConnectorException` with a sentence a person can act on. Anything else is logged as "The other system's answer couldn't be read" with the exception's class only, so a token in a message never reaches the log.
- **First sync preview** (rule 2): a new connection is `preview`. Its first run reads what would come in and counts what would be matched, made and skipped, writes nothing, and keeps no cursor. Nothing syncs until a person accepts.

## 5. The Plugin SDK (1.214, additive; the reference in 1.280, `FindsRecord` in 1.283)

```php
final class HubSpot implements PluginInterface, Contribute\PluginConnectorsInterface
{
    public function getConnectors(): array { return [new HubSpotConnector(...)]; }
}
```

| Type | Says |
| --- | --- |
| `Contribute\PluginConnectorsInterface` | `getConnectors(): list<Connectors\Connector>` |
| `Connectors\Connector` | `key()`, `label()` (en, ar), `signIn()`, `syncJobs()`, `rateLimit()`, `account()`, `pull()`, `push()` |
| `Connectors\FindsRecord` | Optional: `find()` one record by its id |
| `Connectors\OAuth2SignIn` | Authorize, token and revoke addresses, scopes, client id and secret, PKCE on |
| `Connectors\ApiKeySignIn` | The fields a person types, each with en and ar labels and whether it is secret |
| `Connectors\SyncJob` | Key, record type (`contact` in 1.214), direction (`in` or `out`), how often, its `Mapper`, who leads by default |
| `Connectors\Mapper` | `toWhity()`, `toOutside()`, `matchFields()` |
| `Connectors\Connection` | What a call gets: workspace, connection, account, `accessToken()`, `credential()`, `http()` |
| `Connectors\Page`, `OutsideRecord`, `OutboundRecord`, `Pushed`, `Account`, `RateLimit` | Values |
| `Connectors\ConnectorException` | `signInNeeded()`, `rateLimited()`, `temporary()`, `refused()` (this record only) |
| `Testing\FakeConnection` | A `Connection` in memory for a connector's own tests, with `RecordedHttpClient` |

A connector never writes a core table, never sees another workspace's connection, and never sees a token it did not ask for through `Connection`.

The Whity side of a record type is core's (`WhityRecords`): 1.214 ships `contact`, written through the contacts service as the connection's person. Deals, items, invoices and the rest are added as the connectors that need them are built, each an additive minor.

## 6. Screens, permissions and agents

- **Settings › Connections** gets **Connected products** above API keys: what the workspace's plugins offer, and each connection's state in words ("Working. Last synced 2 minutes ago").
- **A connection's page**: its state, the account, the jobs and when each ran, the first-sync preview with Accept, Sync now, Pause and Resume, Sign in again, Disconnect, the records a stopped sync may have sent, and the log.
- **Permissions**: `connections:manage`. Agents may read a connection and its log; they cannot connect, sign in, accept, sync, pause or disconnect, and never see a secret. API keys reach none of it.
- **Waiting for you**: a connection that needs a new sign-in or keeps failing, once, for the people holding `connections:manage`.

## 7. Not in X5

- The field mapping screen and choosing custom fields: the connector's defaults are used until the HubSpot connector (X6) needs the screen.
- "Also in HubSpot" on a record's page and `GET /api/v1/contacts?external=hubspot:123`.
- Record types other than contacts.
- The "Needs attention" list per record: X5 has the log's failed records instead.

## 8. Open questions

None needs the owner before X5 is built; each below follows section 46 and is noted so it can be changed.

1. **Whose name is on a synced change?** The person who connected, with the connection named in the log. Section 46 §9 says the connection is the author; a connection is not a person in Whity yet.
2. **The sync log is kept 30 days**, as the webhook delivery log.
3. **The OAuth app belongs to the plugin**, so self-hosted installs register their own app with each product.
