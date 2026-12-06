# Taking customers' payments

A workspace asks its customers for money through a payment provider (a *gateway*) or in cash, and sees what became of it (WHIT-1518, design section 45 §7). It is about a workspace's own customers. What a workspace pays for Whity is [Monetization & Metering](Monetization-and-Metering.md).

Related: [Plugin SDK reference](Plugin-SDK-Reference.md) · [Hook System](HOOK_SYSTEM.md) · [AUDIT_TRAIL](AUDIT_TRAIL.md)

## Set it up

Money › Settings › Ways to pay. Cash is built in. A plugin adds each other gateway and has its own page for the provider's keys. Then:

1. Turn the gateway on.
2. Give the provider the address shown under it, for its notifications. When none is shown, the plugin's own page has it. It holds a key that says which workspace it is for; the provider's signature is what proves a notification is real.
3. Choose which gateway takes the booking deposits, and whether they are taken when the customer books or reserved until the visit.

| Permission | For | Given at the upgrade to roles that hold |
| --- | --- | --- |
| `payments:read` | Seeing payments | as before |
| `payments:write` | Asking for a payment, taking reserved money, marking cash as paid, cancelling | as before |
| `payments:refund` | Refunds | `payments:write` |
| `payments:settings` | Ways to pay | `settings:write` |

Agents can read payments and change nothing. A refund, a setting and "I dealt with it" need a signed-in person, so an API key can't do them.

## Where a payment is

| State in the API | On screen | Meaning |
| --- | --- | --- |
| `created` | Starting | Being set up with the provider |
| `requires_action` | Waiting for the customer | They have the link and haven't paid |
| `authorised` | Reserved, or Cash to collect | The provider holds the money, or cash was agreed |
| `captured` | Paid | The money was taken |
| `partly_refunded`, `refunded` | Partly refunded, Refunded | |
| `voided` | Cancelled | Nothing was taken |
| `failed`, `expired` | Not paid, Ran out of time | |

A customer has 7 days to pay a link, unless the request says otherwise (`expires_at`).

**Needs you.** Some payments wait for a person, and are in their Inbox: the customer paid another amount or currency, paid too late, the provider let the reserved money go, or a refund went wrong. Money like that is never counted toward what it was for. So do a reservation that ends within a day, and a refund the provider hasn't confirmed for an hour.

## Refunds

Money › Takings › a payment › Refund, for all of it or part. The request carries a `request_key`: the same key is the same refund, however often it is sent. When the provider doesn't answer, Whity asks again with the same key for 20 hours. After that a person looks at the provider and says here what happened.

When a provider can't refund from Whity, refund it there and record it here. A refund made at the provider shows up by itself if the provider tells us.

## Booking deposits

With a gateway chosen for deposits, a booking's deposit is a payment for the booking.

- **Paid when they book.** Cancelled in time, it waits for someone to press Refund. Nothing is refunded by itself.
- **Reserved until the visit.** Taken when they come, miss it or cancel late. Let go when it is cancelled in time; that moves no money, so it needs no press. A booking that ends later than the provider can hold the money, less a day, is paid when they book. One moved that far is taken a day before the reservation ends. It goes on the booking's invoice once it is taken.
- **Paid after its time was let go.** The booking is made if the time is still free. If not, reserved money is let go, and money already taken waits for a person.

With none chosen, the payment step a plugin gives (`PluginBookingPaymentInterface`) works as before, and its deposits are only on the booking. A deposit stays with the one it was paid with when the choice changes.

## The API

`/api/v1/payments/intents` lists and creates payments. `/{id}` has `capture`, `void`, `check`, `refunds` and `dealt-with`. `/api/v1/payments/gateways` has the ways to pay. All are in the OpenAPI document. Amounts are in minor units: JOD 5.000 is `5000`.

```json
POST /api/v1/payments/intents
{ "gateway": "fake", "amount_minor": 12500, "currency": "JOD", "description": "Wedding cake", "capture": "later" }
```

Send the customer to `pay_url`. Coming back from there proves nothing, so wait for `payment.captured` or read the payment. Without a `return_url` they land on `/paid`, which says only thank you.

Payments recorded by hand, against invoices and in the books, are still `/api/v1/accounting/payments`. A payment taken here is not posted to the books by itself yet.

## Events

`payment.authorised`, `payment.captured`, `payment.failed` and `payment.refunded`, each with an `.async` twin, are in the [hook catalogue](HOOK_SYSTEM.md). They are sent once, after the change is saved.

## What has to run

`schedule:run` queues `core.payments.sweep` every 5 minutes, and `queue:work` runs it. It ends links nobody paid, takes or lets go of reserved deposits, asks providers about payments we haven't heard of, and asks again for refunds without an answer.

## Writing a gateway

A plugin implements `Contribute\PluginPaymentGatewaysInterface` and returns one `Payments\PaymentGateway` per provider:

| Method | Does |
| --- | --- |
| `key()`, `label()` | A name that never changes (`cash` is taken), and what people read in English and Arabic |
| `isReady($tenantId)` | Whether the workspace set up its keys |
| `capabilities($tenantId)` | Holds and for how many days, partial capture and refund, refunds, redirect or push payment, currencies |
| `createIntent()`, `capture()`, `void()`, `refund()`, `status()` | One call to the provider each. Pass on the idempotency key |
| `receive($tenantId, $rawBody, $headers)` | Verifies the signature over the body as it came, and returns what happened |

What to get right:

- **Never put card details through Whity.** The customer pays on the provider's page.
- **Throw the right exception.** `PaymentGatewayException::refused()` when the provider said no, `unreachable()` when you don't know. Core repeats only the second, with the same key.
- **Report what was paid**, the amount and the currency, not what was asked for.
- **Nothing in a message is shown to people.** It goes to the log.
- A gateway with a notification address of its own passes each one to the `Payments\GatewayNotifications` host service, and sets `ownNotifications` so that people aren't given a second address.

Test it with `Testing\PaymentGatewayContractTestCase`, and test what uses payments with `Testing\FakePaymentGateway`.
