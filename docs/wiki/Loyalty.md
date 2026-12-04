# Loyalty

A workspace gives its customers stamps or points, and rewards for them (WHIT-1522, design section 45 §11, register MK.29). Rewards are handed over at the counter, with no order. They are things or services, never cash, store credit or a balance of money.

Related: [PERMISSION_SYSTEM](PERMISSION_SYSTEM.md) · [AUDIT_TRAIL](AUDIT_TRAIL.md) · [API keys](API-Keys.md) · [Plugin SDK Reference](Plugin-SDK-Reference.md)

## Who can do what

| Permission | What it lets someone do | First given to roles that hold |
| --- | --- | --- |
| `loyalty:read` | See programmes, who collects and what they have | `contacts:read` |
| `loyalty:write` | Add stamps and points, hand over rewards, undo their own entries for 24 hours | `contacts:read` |
| `loyalty:manage` | Set up programmes and rewards, correct a balance, undo anyone's entry | `settings:write` |

## A programme

- **Stamps or points.** It can't change between them later.
- **How they are earned.** Staff add so many, up to the most that can be added at once (10 stamps or 1,000 points unless you change it). A points programme can also count what a customer spends, for example 2 points for each $1.00: staff type the amount.
- **Rewards**, each with what it costs. "Every tenth coffee free" is a reward that costs 9 stamps.
- **Tiers**, up to 6, by how many someone ever earned. A tier can earn more on a purchase, for example 150%.
- **A last day.** Each stamp or point lasts so many days, to the end of that day in the workspace's time zone. What expires first is used first.

| Status | Customers see it | Adding | Rewards |
| --- | --- | --- | --- |
| Draft | No | No | No |
| Live | Yes | Yes | Yes |
| Paused | Those who collect | No | Yes |
| Ended | No | No | No |

A change counts from now on. What someone was given keeps the last day it had, and a reward already handed over keeps its name.

## A customer

The customer is a contact, so someone without a sign-in collects too. Their first stamp joins them. Each has a code of 8 letters and digits to say or show at the counter; staff also find them by name or mobile.

A customer who signs in to the customer area at `/@handle` sees what they have, what expires next, the rewards that are ready and what happened lately. They can join a live programme there. They never see staff names or notes. The workspace can hide or move the tab in Settings › Customer area.

A contact who collects can't be deleted by undoing the import that made them (409, `in_loyalty`). Archive them instead: they keep what they have.

## The screens

| Where | What it is for |
| --- | --- |
| Sales › Loyalty (`/sales/loyalty`) | Who collects, and **Find a customer** by code, name or mobile. Someone new is added to Contacts there |
| A customer (`/sales/loyalty/customers/{contact}`) | The counter: add stamps or points, hand over a reward, undo, correct a balance |
| Programmes (`/sales/loyalty/programs`) | Set up programmes and their rewards, make them live, pause or end them |
| A contact's page | What they have in each programme, with a link to the counter |
| Rewards in the customer area (`/@handle/loyalty`) | What the customer has, their code, what is ready, and Join |

A request from the counter that got no answer is sent again with the same `external_ref`, so pressing the button twice counts once.

## The ledger

`loy_entries` is append-only: a database trigger refuses to change or delete an entry while its workspace exists. The balance, the total ever earned and what expires next are worked out from the entries and kept on `loy_accounts` to read quickly. An entry keeps who wrote it and the branch they worked in then, so a report by branch stays right when someone moves. An entry from an API key has no branch.

| Kind | What it is |
| --- | --- |
| `earn` | Added at the counter |
| `redeem` | A reward handed over |
| `adjust` | A correction by someone with `loyalty:manage`, with the reason. It doesn't count towards a tier |
| `reverse` | Another entry undone. Each can be undone once |
| `expire` | Past its last day, written by the hourly job `core.loyalty.expiry` |

Every write locks the customer's account, works out what they have from the entries, and only then writes. So two people handing over the same reward at once hand it over once: the second is told how many are missing. What is past its last day can't be used, also before the job has written it.

Undoing something earned takes back those same points, so it is refused when they were used (`used`) or have expired (`expired`). Undoing a reward gives back what it took, with the last day it had.

## The API

Under `/api/v1/loyalty`, all in the OpenAPI file with the tag `loyalty`. An [API key](API-Keys.md) with the Sales area reaches it, and agents have the `core.loyalty` tools.

```http
POST /api/v1/loyalty/earn
{"program_id": 3, "contact_id": 41, "points": 1, "external_ref": "till-2-000187"}
```

Send your own `external_ref` with every write: the same one again answers 200 with the entry it made, and counts once. A refusal has a `code` to act on:

| Code | Why |
| --- | --- |
| `not_enough` | They have fewer than the reward costs; `balance` and `cost` say how many |
| `not_live` | Nothing can be added to this programme now |
| `not_given` | The reward was removed, or its programme is a draft or ended |
| `undone`, `used`, `expired`, `not_undone` | The entry can't be undone |
| `not_yours` | Only someone with `loyalty:manage` can undo it |
| `archived` | The contact is archived and isn't collecting yet |
| `external_ref` | The reference was used for something else |

## What is not here yet

Rewards as a promotion on an order, programmes across a platform's vendors, birthday and other offers, referrals, and cards in a phone's wallet. For the last one the SDK has the contract, `Whity\Sdk\Loyalty\WalletPassIssuer`, and core calls no issuer yet.
