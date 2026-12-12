# Marketplaces

One workspace can run a **platform** that other workspaces sell on (design section 45, WHIT-1519). The workspace that runs it is its **owner**; the ones that sell on it are its **vendors**. A vendor keeps its own workspace, stock, money and customers. This page is how the platform and its vendors work, for operators and for whoever calls the API.

Related: [TENANT_ISOLATION](TENANT_ISOLATION.md) · [PERMISSION_SYSTEM](PERMISSION_SYSTEM.md) · [HOOK_SYSTEM](HOOK_SYSTEM.md) · [Plugin-Development](Plugin-Development.md) (Step 12p)

## The rules that hold everywhere

- A workspace owns one platform at most, and is a vendor of one at most. The owner may sell on its own.
- The owner sees a vendor's name, @handle, status, plan, commission, categories and what it sent to join. Nothing else of its workspace, and never its internal id.
- A vendor sees its own place and the platform's terms for it. Never another vendor.
- Only a person joins, accepts an invitation, or leaves. An agent or a service account can't. An agent can suggest a decision about a vendor, and a person approves it.
- Whity's own workspace (tenant 0) has no platform.

## Where people do it

| Screen | Who | What it is for |
| --- | --- | --- |
| Operations › **Platform** (`/platform`) | the owner's people with `platform:read` | Vendors, Plans, Categories, Rules, Reports and Settings. It is in the menu once the workspace has a platform |
| Settings › **Selling on a platform** (`/admin/settings/platform`) | a workspace's people with `platform:membership` | invitations, its place, paying for its plan, and leaving. A workspace with no platform starts one from here, under Your own platform |
| `/@<handle>/sell` | anyone | the platform's public page, in the owner's brand. Its button signs in if needed and opens the application, which says which workspace applies |
| Inbox, under Selling on platforms | both | applications and invitations that wait for a decision |

Screens that plugins add come after the platform's own tabs, each with its own permission.

## Start one

`POST /api/v1/platform` makes a draft; `PATCH` it with `status: live` to open it. A platform is found at its owner's @handle: `GET /api/v1/public/platforms/{handle}` is its public page, and it answers 404 until the platform is open and while it is paused.

`join_mode` says who gets in:

| Value | What happens |
| --- | --- |
| `closed` | by invitation only |
| `approval` | a workspace applies, and a person decides |
| `open` | a workspace joins at once the first time. One that left, was refused or was removed waits for a person |

`signup_form_id` is one of the owner's published forms. What a workspace answers is a submission in the OWNER's workspace, and the application links to it. While the form is not published, nobody can apply.

## Where a vendor stands

`invited → approved`, or `applied → approved | refused`, then `approved ⇄ suspended`, and `left` from any of them.

- `approve` and `refuse` take the `application_id` the person read. If the vendor has taken it back and sent another, the answer is `409 wrong_status` and nothing happens.
- An invitation carries `terms`. Accepting sends them back, and `409 terms_changed` means the owner changed them since.
- Refusing, suspending and removing need a reason, and the vendor reads it. Whoever applied or accepted for the vendor gets a notification and an email.
- Both wait on Waiting for you: applications for people with `platform:vendors`, invitations for people with `platform:membership` in the invited workspace.

## Rules, plans and commission

Rules are only ever added, each from a moment on, so a past order keeps the rule of its day. `PUT /api/v1/platform/rules/{key}` sets one, now or up to a year ahead, and `…/history` is every value it has had. Core has one, `commission.default`, in basis points (1000 is 10%); plugins add theirs.

The commission of a vendor is its own, else its plan's, else the platform's. A plan has a price, an interval, a commission and limits such as `listings.max`. Its price stays as it is once a vendor has been on it: archive the plan and add another. A vendor's limit sits beside its workspace's own plan, and the lower one counts.

## Paying for a plan

A vendor pays for its plan on the payment provider's page, and the money is the OWNER's. It needs a payment plugin that can sell for a workspace (`Billing\SellerCheckout`, SDK 1.200) and an owner that plugin can pay. Without both there is no payment step, and `payment` is null everywhere.

- The owner puts a vendor on a plan; a person of the vendor pays. `POST /api/v1/platform/membership/payment` answers the page to go to, and `…/payment/refresh` asks the provider what is true after coming back.
- `payment` says `due`, `paid` or `past_due`, until when, whether it renews and whether the vendor can pay now. Both sides see the same. Not paying takes nothing away by itself: the owner decides what to do.
- Nothing is charged because the owner changed something. On another plan, or when the vendor leaves or is removed, the old one stops renewing and what was paid stays paid until its end. A suspended vendor keeps its plan and its payments.
- If the provider can't be reached at that moment, the vendor still leaves. The plan shows in `still_charged` until it is ended, which happens when the provider tells us about it, a person refreshes, or on the daily check (03:00 UTC, by the queue worker). That check also catches a notification that never came.
- A workspace that still pays a platform, or is still paid by vendors, has that ended before it is deleted. If that fails, it is not deleted. With no payment plugin left there is nobody to ask: the workspace is deleted and the log says so.

The provider knows each one as `platform-<id>-vendor-<id>-plan-<id>`, never `tenant-…`, so it can't touch the vendor's own plan on the installation.

## Conversations on an order, across workspaces

The customer, the vendor and the courier of an order talk in one conversation (design 45 §9.1, MK10, WHIT-1594). It belongs to the workspace that owns the order. That workspace's staff see it in Chat as a chat linked to the record. Everyone else is a **guest**: a customer, or staff of another workspace (a vendor on the same platform, a courier company).

- A plugin opens it with `Whity\Sdk\Chat\ObjectConversations` (`open()`, `addGuest()`, `removeGuest()`, `close()`, `find()`), in the workspace the call runs in. A thing is a registered resource type and an id, such as `acme_orders:order` and `42`. One conversation per thing.
- A guest reads and writes it at `GET/POST /api/me/conversations…`, whichever workspace they are signed in to. Their own guest row is the whole check. They see that one conversation, from when they joined: never what staff wrote before, held agent lines or staff-only events.
- Guests see names, workspaces and roles, never an email or a phone number.
- When the order closes, guests read for 30 days and write nothing more. Staff keep the chat as before.
- Each new line is pushed to the guests' phones through the Whity app, but not to the line's author. A guest's quiet hours hold it, and nothing goes once the conversation is closed. See [Web push notifications](Web-Push.md#the-whity-phone-app).
- Table: `chat_participants` (migration 436). `tenant_id` is the owner, `from_tenant_id` the workspace a guest works for (null for a customer). `chats.closed_at` marks a closed conversation.

## Customers of a platform

Someone who becomes a customer of a vendor (or of the owner) is also a customer of the platform, once (`platform_customers`, MK2). The owner lists them with `GET /api/platform/customers` (`platform:read`); a vendor never sees that list.

What a business may do with a person's details is the person's choice, kept in `customer_consents`: one row per answer, never changed, with the version of the words they agreed to.

- `marketing` is asked per vendor and per platform. A yes to the platform is not a yes to a vendor, and the other way round.
- `profile_share` is asked by the platform only.
- `fulfil` is not a choice: a vendor can always reach someone with a booking that is open or ended under 30 days ago.
- Plugins add their own purposes with `ConsentPurposesInterface` and read answers through the `Customers\Consents` service. `allows()` answers for the workspace it runs in; `allowsOnPlatform()` answers only in the owner's workspace.

The person sees their platforms, their bookings and invoices from every business, and their consents under `/api/me/…`, and downloads everything as one file from `GET /api/me/export`. A session confined to one workspace sees that workspace only.

## Permissions

| Permission | For |
| --- | --- |
| `platform:read` | the owner's side, read only |
| `platform:vendors` | inviting, deciding about and changing vendors |
| `platform:rules` | the platform itself, rules, plans, categories, and a vendor's own commission |
| `platform:money` | the platform's money, when it comes (MK7) |
| `platform:membership` | the vendor's side: joining, accepting, paying and leaving |

## Events

`platform.vendor.applied`, `approved`, `refused`, `suspended`, `left` and `platform.rule.changed`, and the veto `platform.vendor.approving`. All of them run in the owner's workspace, whoever acted. A plugin that objects stops an approval with `409 vetoed` and its reason; on an open platform the vendor then waits for a person. A plugin that breaks while checking counts as an objection, so a fault never lets anyone in. If it stays broken, turn it off for the owner's workspace.

`customer.joined_platform` runs in the owner's workspace when someone becomes a customer of the platform. `customer.consent.changed` runs in the workspace that was asked, which is the owner's for a platform answer. Both have an `.async` twin.

## For whoever writes core code

`Platforms`, `PlatformVendors` and the others in `src/Core/Platform/` are the only writers. An owner's query goes through `OwnedPlatform` and carries `platform_id`; the isolation guard accepts that on the tables in `PlatformSharedTables` only, and only in statements of fixed text. Read "The platform predicate" in [TENANT_ISOLATION](TENANT_ISOLATION.md) before adding one. `InWorkspace` runs something in another workspace and always comes back; it is for what the owner hears about and for the sign-up form, nothing else.
