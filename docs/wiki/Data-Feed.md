# Data feed

How Power BI, Excel, Tableau and other reporting tools read a workspace's figures, live, over OData v4 (WHIT-1469, WHIT-1470, design section 43). Nothing is copied out until a tool asks, and a tool sees only what its key's person may see.

Related: [REST API reference](REST-API-Reference.md) · [API keys](API-Keys.md) · [PERMISSION_SYSTEM](PERMISSION_SYSTEM.md) · [AUDIT_TRAIL](AUDIT_TRAIL.md)

## Make a feed key

Settings › Connect a tool › New key. It needs `feed:use`, which Owner, Admin and Accountant hold. Choose:

- **A name**, such as "Finance Power BI".
- **The datasets:** all you can read, or a list.
- **How long it lasts:** 90 days or a year. Only owners and admins can make a key that never expires.

The key starts with `wfk_` and is shown once; only its hash is stored. A workspace has at most 25 active keys.

A key reads as its person, with the permissions they hold at the moment of each request. If they lose a permission, the key loses it too. If they leave or are suspended, it stops. Owners see and revoke every key; everyone else sees and revokes their own.

An owner or admin can turn the feed off for the workspace: every key stops at once, and none is deleted.

## Connect a tool

The feed's address is `https://<your Whity address>/odata/v1/`, the same for every workspace: the key says which workspace it reads.

| Tool | Where |
| --- | --- |
| Power BI Desktop, and the Power BI service | Get data › OData feed. Choose **Basic**: user name `key`, password the feed key. Scheduled refresh in the service needs no gateway. |
| Excel (Windows and Mac) | Data › Get data › From OData feed, then Basic as above. |
| Tableau, Qlik Sense, LibreOffice Calc | Their OData connector, with Basic. |
| A script | `Authorization: Bearer wfk_…` |

```bash
curl -u key:wfk_… "https://your-workspace.example/odata/v1/Invoices?\$select=invoice_number,issue_date,total,currency&\$filter=issue_date ge 2026-01-01"
```

Never put the key in the address: such a request is refused, because addresses end up in logs. Plain HTTP is refused before the key is read.

## Datasets

`GET /odata/v1/` lists what a key may read, and `GET /odata/v1/$metadata` describes each one: its columns, their types, its key, and an English and Arabic label for each column. Column names are stable English identifiers whatever language the person uses, so a report keeps working after a language switch.

| Dataset | One row per | Needs |
| --- | --- | --- |
| `Invoices` | sales invoice or credit note | `invoices:read` |
| `InvoiceLines` | invoice line | `invoices:read` |
| `Payments` | payment | `payments:read` |
| `Contacts` | customer or supplier | `contacts:read` |
| `Accounts` | account in the chart of accounts | `accounting:read` |
| `Branches` | branch or department | `accounting:read` |

More datasets join as their modules do; `$metadata` always lists the ones a deployment serves.

Values:

- **Money** is a decimal in normal units with the row's own currency decimals, next to a `currency` column. The feed never adds different currencies together.
- **Dates** are `Edm.Date`; times are `Edm.DateTimeOffset` in UTC.
- **Deleted rows** stay for 90 days with `deleted` set to `true`, so an incremental refresh sees them go.

## What a request may ask

| Option | |
| --- | --- |
| `$select` | Any columns. |
| `$filter` | `eq`, `ne`, `gt`, `ge`, `lt`, `le` joined with `and`, on the columns `$metadata` marks filterable. |
| `$orderby` | The key or `updated_at`, ascending. Sort anything else in the tool. |
| `$top` | Up to 5,000. |
| `$count` | Yes, and `GET /odata/v1/{Dataset}/$count`. |
| `$skip`, `$expand`, `$apply`, `$search`, `$compute`, writes | No: the answer is `501` with a sentence saying what to do instead. |

A page has at most 5,000 rows. A full page ends with `@odata.nextLink`, which the tools follow on their own; its cursor is signed and cannot be edited.

For an incremental refresh, filter on `updated_at gt <the last refresh>`.

## Limits

60 requests a minute and 2 at once for a key; 600 a minute for a workspace. A workspace's plan can also cap the rows read in a day (`feed.rows.per_day`); after that, the feed answers again after midnight in the workspace's time zone. Over a limit the answer is `429` with `Retry-After`, which Power BI honours. Five wrong keys in a minute lock the caller's address out for 15 minutes.

## Refusals

A refusal is OData's own shape:

```json
{ "error": { "code": "FeedOff", "message": "This workspace has turned its data feed off. An owner can turn it back on in Settings, Connect a tool." } }
```

| Status and code | Meaning |
| --- | --- |
| `401 Unauthorized` | no key, or one that has expired, been revoked, or whose person has left |
| `403 Forbidden` | the key's person can no longer connect reporting tools |
| `403 FeedOff` | the workspace has turned its feed off |
| `403 HttpsRequired` | plain HTTP |
| `400 KeyInAddress` | revoke the key: it is in a log by now |
| `400 BadRequest`, `501 NotImplemented` | a query option the feed does not do; the message says which |
| `429 TooManyRequests`, `DailyVolumeReached`, `TooManyAttempts` | wait for `Retry-After` |
| `404 NotFound` | the feed is turned off on this server (`FEED_ENABLED=false`), or no such dataset for this key |

## Managing keys from a program

The pages behind Settings › Connect a tool are listed in the [REST API reference](REST-API-Reference.md#the-data-feed-a-reporting-tool-reads-whity). They need a signed-in person; no API key or agent can make or see a feed key.

## Audit

Making and revoking a key, and turning the feed on or off, are recorded, and so is a key's first request each day. Each key keeps when it was last used, by which tool, and its requests and rows per day.
