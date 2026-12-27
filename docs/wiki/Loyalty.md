# Loyalty

A workspace gives its customers stamps or points, and rewards for them (WHIT-1522, design section 45 §11, register MK.29). Rewards are handed over at the counter, with no order. They are things or services, never cash, store credit or a balance of money.

Related: [PERMISSION_SYSTEM](PERMISSION_SYSTEM.md) · [AUDIT_TRAIL](AUDIT_TRAIL.md) · [API keys](API-Keys.md) · [Plugin SDK Reference](Plugin-SDK-Reference.md)

## Who can do what

| Permission | What it lets someone do | First given to roles that hold |
| --- | --- | --- |
| `loyalty:read` | See programmes, who collects and what they have | `contacts:read` |
| `loyalty:write` | Add stamps and points, hand over rewards, undo their own entries for 24 hours | `contacts:read` |
| `loyalty:manage` | Set up programmes and rewards, correct a balance, undo anyone's entry, turn the name check off or on | `settings:write` |
| `loyalty:referrals:view` | See referrals, their figures and the referral report | `loyalty:read` |
| `loyalty:referrals:manage` | Change the referral rules, give or refuse perks that wait | `loyalty:manage` |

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

A customer who thinks someone saw or copied their code gets a new one with `POST /api/v1/customer-area/{handle}/loyalty/code`, up to three times a day. All their cards here change at once, the old codes find nobody, and what they have stays. A card saved in a phone's wallet is updated. It is kept in the activity log, without the code.

## The name check before a reward

A code shows whose card it is, not who holds it. So before a reward is handed over, the counter says **Ask for their name**. Staff let the customer say it, compare it with the name and the last 3 digits of the mobile on the screen, and press **It matches**. Those are for the staff member's eyes; "Are you Emad?" would give the answer away.

- **On unless turned off**, under Sales › Loyalty › Programmes. Turning it off or on needs a person with `loyalty:manage` and is kept in the activity log. An installation-wide value never turns it off for a workspace. An AI app or an API key can't change it.
- **Only a person checks a name.** The activity log keeps who did, for each reward. While the check is on, an AI app, an API key or a plugin's background work can't hand over a reward.
- **Adding stamps and points never needs it.**
- **The customer is told in the app** each time a reward is used on their card, if they have a sign-in. No email, text message or push.
- **It works because staff ask.** Whity can't hear the answer, so show new staff how it goes.

## The screens

| Where | What it is for |
| --- | --- |
| Sales › Loyalty (`/sales/loyalty`) | Who collects, and **Find a customer** by code, name or mobile. Someone new is added to Contacts there |
| A customer (`/sales/loyalty/customers/{contact}`) | The counter: add stamps or points, hand over a reward, undo, correct a balance |
| Programmes (`/sales/loyalty/programs`) | Set up programmes and their rewards, make them live, pause or end them |
| Reports (`/sales/loyalty/reports`) | How it is doing, for any dates up to a year, and the same table as Excel or PDF |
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

## The reports

Seven report sources, so each also prints as a PDF and saves as Excel like the other reports in the workspace. They need `loyalty:read`; the one by staff member needs `loyalty:manage`.

| Source | A row for each | Figures |
| --- | --- | --- |
| `loyalty_programs` | Programme | Joined, customers, came back, given, rewards, used, expired |
| `loyalty_days` | Day and programme, the latest first | The same. A day when nothing happened has no row |
| `loyalty_branches` | Branch and programme | Customers, given, rewards, used |
| `loyalty_staff` | Staff member and programme, by name | The same. Staff are never ranked |
| `loyalty_rewards` | Reward, also when nobody took it | What it costs, how many were handed over, what was used for them, the last time |
| `loyalty_customers` | Customer who joined between the dates | Times collected, rewards and what they have, all since they joined |
| `loyalty_expiring` | Customer whose next stamps or points expire between the dates | The last day, how many, and what they have |

`from` and `to` are days in the workspace's time zone, at most a year apart. Left out, they are this month until today, and for `loyalty_expiring` the next 30 days.

- **Undone entries count nowhere**, and corrections (`adjust`) aren't counted as given or used.
- **Came back** is a customer who was there and had collected or used something before the dates, or before that day in the report by day.
- **The branch** is the one the staff member worked in then. An entry from an API key has no branch and no person.
- **There are no sales figures.** Loyalty doesn't keep what a customer spent: an amount typed at the counter only works out the points. Sales are in Money.

For a screen, `GET /api/v1/reports/{source}/rows` answers any report's columns, rows and number of matching rows, with the source's own permission.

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
| `needs_check` | Nobody asked the customer their name yet; `name` and `mobile_end` are for the person at the counter. Send it again with `"checked": "name"` once it matches |
| `person_only` | An AI app or an API key asked for something only a signed-in person does: hand over a reward while the name check is on, send `checked`, or change the check |
| `not_live` | Nothing can be added to this programme now |
| `not_given` | The reward was removed, or its programme is a draft or ended |
| `undone`, `used`, `expired`, `not_undone` | The entry can't be undone |
| `not_yours` | Only someone with `loyalty:manage` can undo it |
| `archived` | The contact is archived and isn't collecting yet |
| `external_ref` | The reference was used for something else |

`GET` and `PATCH /api/v1/loyalty/settings` read and change `redeem_check`: `name` or `off`. Only a signed-in person changes it.

## Referrals

A customer invites a friend; when the friend buys for the first time, both get a perk (WHIT-1551, design section 45 §11). It is off until someone with `loyalty:referrals:manage` sets it up in Sales › Loyalty › Referrals.

- **What each side gets.** Stamps or points in the chosen programme (they must match what it collects), a loyalty reward's worth of them, a discount coupon (a percentage or an amount, through the [coupon SDK](Plugin-SDK-Reference.md), only for someone with a sign-in), or nothing.
- **The code.** Each customer has one code, shown under Rewards in their area with Share, Copy link and a QR code, and on their loyalty page at the counter. The link is `/@handle/r/CODE`. A code can last for ever or for set days; a new one is made when it runs out.
- **Joining.** The friend opens the link, then joins the area with Whity ID or signs up by email: the code goes along. At the counter, staff type the code on the new customer's loyalty page.
- **Qualifying.** The friend's first paid sale invoice at or above the least amount, in the settings' currency, within the days allowed after joining. Later purchases give nothing more.
- **Giving.** *Give both perks at once*, *Ask someone here first* (the referral waits in the Inbox and on the Referrals page, with Give perks and Refuse), or *Only record it*. Each perk is written once: the ledger entries carry the referral as their subject and the workspace as the one who pays.
- **Taking back.** A credit note that leaves the invoice under the least amount, or a bounced cheque, takes both perks back: what is left of the points, and both coupons.

### What it refuses

Every refusal is logged with its reason and shown in plain words. An unknown, an expired and a revoked code all answer `bad_code`, so nobody learns which codes exist.

| Reason | When |
| --- | --- |
| `off` | Referrals are off |
| `bad_code` | No such live code here |
| `self` | The same contact, sign-in, email or mobile as the customer who invited |
| `staff` | The code belongs to someone who works here |
| `phone_taken` | Another customer already has the friend's mobile |
| `already_customer` | The friend has a paid sale invoice already |
| `already_referred` | Someone else invited them first |
| `too_late` | They bought after the days allowed |
| `monthly_cap` | The customer who invited reached the most for this month (counted in the workspace's time zone) |
| `declined` | A person refused it |

Typing codes at the counter is limited to 60 an hour for each person, and opening links to 30 an hour for each address.

### API and plugins

Under `/api/v1/loyalty/referrals`: `settings` (GET, PATCH), the list (`?status=waiting` for those that wait), `summary`, one referral, `approve`, `reject`, `contacts/{id}/code` and `attach` for the counter. The customer area has `GET /referral` and the public `POST /referral/open`. The report `loyalty_referrals` gives a row a month and saves as PDF and Excel.

Plugins read referrals through `Whity\Sdk\Loyalty\Referrals` and hear `referral.qualified` when a friend buys (SDK 1.211). Core still decides who qualifies and gives the perks.

## The card in a phone's wallet

A customer can keep their card in Apple Wallet or Google Wallet, where it shows what they have now. Core has no wallet of its own: a plugin makes the cards, with the workspace's own Apple certificate and Google account. Without one set up, customers see no button.

- **Adding it.** Rewards in the customer area shows Add to Apple Wallet on an iPhone, iPad or Mac, and Add to Google Wallet on other devices. `POST /api/v1/customer-area/{handle}/loyalty/wallet` with a `code` of their own and a `wallet` answers the address to open.
- **Keeping it right.** After every entry, and when the programme's name, levels or rewards change, the job `core.loyalty.wallet` tells the plugin. The counter never waits for a wallet. The job reads the balance when it runs, so the latest one wins whatever the order. It tries again when a wallet doesn't answer.
- **Ending a programme** marks its cards as no longer valid. If it is made live again, customers add the card again.
- **Phones call back** at `/api/v1/public/wallet-cards/{workspace}/{issuer}/…`, without a session. The plugin checks the card's own secret.

For the plugin's side see `Whity\Sdk\Loyalty\WalletPassIssuer` in the [SDK reference](Plugin-SDK-Reference.md). Core sends no shop locations yet, so a phone doesn't show the card by itself near a shop.

## Plugins

A plugin that scans a customer's code, or a till connection that gives stamps for a sale, uses the host service `Whity\Sdk\Loyalty\Accounts` (SDK 1.212). It writes the same ledger as the counter, with the same checks:

```php
$loyalty = \Whity\app(\Whity\Sdk\Loyalty\Accounts::class);
$account = $loyalty?->find($scanned);            // the code as the customer shows it
$loyalty?->earnForSpend($account->id, 5099, 'till-2-000187');
$loyalty?->reverse('till-2-000187');             // the sale was refunded
```

- **Every write carries the plugin's own reference** and counts once: sending it again answers the same entry, and undoing again answers the same reversal.
- **A reward needs the name check.** Show the person at the counter `$account->contactName` and `$account->mobileEnd`, and after they asked, call `redeem(…, checked: Accounts::CHECKED_NAME)` (SDK 1.278). Without it the plugin gets `needs_check`. Pass the signed-in person whose request it is as `$actingProfileId`; without one, or from a job, a key or an AI app, it gets `person_only`. `$account->needsCheck` is false where the workspace turned it off.
- **A person given as acting** must hold `loyalty:write`, and undoes their own for a day, anyone's with `loyalty:manage`. Without one the plugin acts as itself.
- **Events.** After every entry, whoever wrote it, plugins hear `loyalty.earned`, `loyalty.redeemed`, `loyalty.reversed` and `loyalty.tier.changed`, each with its `.async` twin, with the balance and lifetime after it. A repeated reference tells nothing. The [hook system](HOOK_SYSTEM.md) lists what each one carries.

Design section 45 §11.1 has the whole contract. In tests, `Whity\Sdk\Testing\FakeLoyaltyAccounts`.

## What is not here yet

Rewards as a promotion on an order, programmes across a platform's vendors, and birthday and other offers. For referrals, a friend who joins with a sign-in button on the `/join` page isn't linked yet: the code goes along with the area's Join and with the email form, and staff can still type it at the counter.
