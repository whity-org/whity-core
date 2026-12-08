# Webhooks

Whity tells another program as soon as something happens in a workspace (WHIT-1505, design section 46 §4). To post into a chat channel from outside, use a channel's own address instead: Chat › a channel › What programs post here.

Related: [API keys](API-Keys.md) · [Hook System](HOOK_SYSTEM.md) · [AUDIT_TRAIL](AUDIT_TRAIL.md)

## Make one

Settings › Connections › New webhook. It needs `webhooks:manage`, which roles that hold `settings:write` (Owner and Admin) get. Choose:

- **The address**, from the other program: `https://`, on the public internet, without a password or a `#` part.
- **What it is told about.** You can choose only events about records you can see.
- **What is sent:** what happened and a link to the record, or the whole record too.

The secret is shown once. Then press **Send a test**: it sends a `webhook.test` at once and shows what came back.

A webhook works as a person, at first the one who made it. It sends only what that person may see at that moment. If they lose the permission or leave, it is paused and nothing more goes out. Whoever changes its address, its events or what it sends becomes that person.

A workspace can have 20 webhooks.

## What is sent

A `POST` with a JSON body:

```json
{
  "type": "deal.won",
  "timestamp": "2026-12-04T09:30:00Z",
  "data": {
    "workspace_id": 12,
    "record": "deal",
    "id": 345,
    "url": "https://your-workspace.example/api/v1/crm/deals/345"
  }
}
```

Read the record at `url` with an [API key](API-Keys.md). With "The whole record too", `data.details` holds what that address answers; it is left out when the record can't be read any more.

`GET /api/v1/connections/webhooks/events` lists every event with a JSON Schema of its body and an example:

| About | Events |
| --- | --- |
| Sales | `contact.created`, `contact.updated`, `lead.created`, `deal.created`, `deal.won`, `deal.lost`, `quote.sent`, `quote.accepted`, `quote.declined`, `proposal.sent`, `proposal.phase_accepted`, `proposal.phase_declined` |
| Money | `invoice.issued`, `invoice.paid`, `bill.recorded`, `bill.paid` |
| Stock and buying | `item.low`, `purchase_order.approved`, `purchase_order.received` |

New fields can be added to a body, and new events to the list. Ignore what you don't know.

## Check that it came from Whity

Deliveries follow [Standard Webhooks](https://github.com/standard-webhooks/standard-webhooks/blob/main/spec/standard-webhooks.md), so its libraries work as they are. By hand, in PHP:

```php
$id = $_SERVER['HTTP_WEBHOOK_ID'];
$time = $_SERVER['HTTP_WEBHOOK_TIMESTAMP'];
$body = file_get_contents('php://input'); // the body exactly as it came, before any parsing
$key = base64_decode(substr($secret, strlen('whsec_')));
$ours = 'v1,' . base64_encode(hash_hmac('sha256', "$id.$time.$body", $key, true));

$real = false;
foreach (explode(' ', $_SERVER['HTTP_WEBHOOK_SIGNATURE']) as $theirs) {
    $real = hash_equals($ours, $theirs) || $real;
}
if (!$real || abs(time() - (int) $time) > 300) {
    http_response_code(401);
    exit;
}
```

The signature header can hold more than one signature: for 3 days after **Replace secret**, everything is signed with the old secret and the new one.

## Answer

Answer with any `2xx` within 10 seconds, and do slow work afterwards.

- **The same delivery can come twice.** `webhook-id` is the same each time, so keep the ones you have handled.
- **Deliveries can come out of order.** Go by `timestamp`, or read the record.

| Answer | What Whity does |
| --- | --- |
| `2xx` | Done |
| `410` | Pauses the webhook at once |
| Anything else, a redirect, no answer, or a certificate that isn't valid | Tries again: after a minute, 5 minutes, 30 minutes, 2 hours, 5 hours, then further apart, for 3 days |

If nothing at all got through in those 3 days, the webhook is paused. A paused webhook waits in the Inbox of everyone who holds `webhooks:manage`. Nothing is sent while it is paused, and what happens meanwhile is not sent later. Each delivery that was given up can be sent again from its page.

The page lists what was sent in the last 30 days, with every attempt, the code that came back, and **Send again**.

## For the operator

Deliveries wait in their own table (`webhook_deliveries`), not among the jobs. Two processes are needed, and the shipped compose files run both:

- `events:relay` writes down what to send.
- `queue:work` sends it, one delivery at a time, whenever no job is waiting.

If many webhooks or slow receivers hold each other up, give them a worker of their own. More than one can run at once:

```bash
php public/index.php queue:work --queue=webhooks
```

`schedule:run` removes what is older than 30 days every night (`core.webhooks.prune`).

Whity sends only to addresses on the public internet, checked again on every attempt, and follows no redirects. To reach programs on your own network, name its ranges for the app and for `queue:work`:

```bash
WEBHOOKS_ALLOWED_NETWORKS=10.20.0.0/16,192.168.4.0/24
```

Leave it empty where people you don't know can make a workspace: it lets every workspace reach those addresses.

Secrets are encrypted with the server's key ring (`webhook_subscriptions.secret_encrypted` and `previous_secret_encrypted`).

## Agents and API keys

Agents can read the list and the log, with each address's host only. They can't make, change, test or pause a webhook. API keys reach none of it.

## Audit

Making, changing, pausing, resuming and deleting a webhook, and replacing its secret, are recorded. So is a pause by Whity itself, with the reason. The address is recorded by its host only.
