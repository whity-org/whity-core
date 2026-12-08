# The menu, opening hours and coupons

A workspace can publish what it sells: a menu with photos, sizes and add-ons, its opening hours, a public page in its own brand, and coupons. It is core and free (design section 45, MK3). A customer can read the page; ordering from it comes with MK4.

## Where it is in the app

**Operations › Menu** (`/catalogue`), for anybody with `catalogue:read`:

| Tab | |
|---|---|
| Items | Search, filter by section or state, and mark something sold out or back on sale from its row. Choose one section to change its order. **Sections** names and orders the headings |
| Add-ons | The groups of choices, with a switch to turn one choice off for today |
| Coupons | With `promotions:read`: make, change, stop and remove coupons and offers. Days are the shop's own, and the last day counts to its end |
| Opening hours | The shop's, or a branch's when there are any |
| Menu page | Turn the public page on (`settings:write`), copy its link and show its QR code |

An item's own page has its words, price, add-ons and photos, the times it is sold, and its history.

## Listings

A **listing** puts an inventory item, or one variant of it, on sale. Stock, units, SKUs and costs stay in the inventory and are never copied. A listing adds what a customer needs:

| | |
|---|---|
| Name and description | The item's own, unless the listing has its own words, in English and Arabic |
| Price | In whole minor units of one currency, fixed when the listing is made. It starts as the item's sale price when the currencies match. A variant with its own sale price keeps it |
| Section | The menu's headings, in the order you put them |
| Sold by | The unit, or weight (for an item counted in a unit with decimals) |
| Smallest and largest | How much one customer may take |
| When it runs out | Ask the customer, send something similar, or refund. Orders use it (MK4) |
| Photos | Up to 10, with a description for people who can't see them |
| Add-ons | Groups of choices, shared between listings: "Milk: choose one". A choice may cost more, may take stock from an item, and can be turned off for today |
| Hours | Optional: breakfast only until 11:00 |

Adding a listing without choosing an item makes one, which also needs `inventory:write`.

### States

| State | On the public page |
|---|---|
| Draft | No |
| Live | Yes |
| Sold out | Yes, marked; it can't be chosen |
| Hidden | No |

Every step and who took it is in the listing's history. A step goes through the core state machine, so a plugin can refuse it with a reason or add states of its own. Deleting a listing takes it off every list and keeps its history; the inventory item stays.

A listing isn't shown to customers when its item is no longer for sale, or when the plugin that prices it is off.

## Opening hours

One table, `opening_hours`, holds the hours of the workspace, of a branch (organizational unit) and of a listing.

- **Weekly hours**: any number of ranges a day. A range that closes at or before it opens ends the next day, so 18:00 to 02:00 works.
- **Dates**: a date replaces that weekday's hours whole, with its own ranges or closed all day, and a short note such as "Eid holiday".
- **No hours at all means always open.** A branch with none of its own has the workspace's.
- **Time zone**: the branch's, else the workspace's.

## Coupons and offers

| Kind | |
|---|---|
| Code | Something people type, such as `WELCOME10`: 3 to 32 letters and digits, in capitals or not |
| Automatic | Everybody gets it, without a code |
| Free delivery | With a code or without |

A code or an automatic offer takes a percentage or an amount off. Any of them can be:

- for some listings or sections only; with neither chosen, for everything;
- only from a total, only for a customer's first order, or only between two moments;
- limited, to a number of uses by everybody together, by each customer, or both;
- paused, and started again.

**Which one counts.** On one order at most one takes money off and one pays for delivery: whichever takes most off. A typed code wins a tie. An offer never takes off more than what it is for costs.

**Limits hold when many people order at once**: the promotion is locked while a use is counted. A use belongs to what was bought (an order, or a plugin's booking), so the same one never counts twice, and cancelling frees it. Who a customer is comes from their account, their contact, or a confirmed phone number or email address, which is kept only as a hash.

A coupon's kind and currency never change after it is made. Removing one leaves what it already took off.

### Coupons given to one customer

A plugin or a core feature can give one person a coupon of their own: a referral's thank-you, an apology, a birthday (SDK 1.204, WHIT-1552). It is a code coupon like any other, with three differences:

- **Only its customer can use it.** For anybody else its code answers as one that doesn't exist.
- **What earned it makes one at most.** The same referral never gives two coupons, even after the first was taken back.
- **It can be taken back**, for a refund or a mistake. From then on it takes nothing off; what it already took off stays.

The customer sees theirs under Rewards in their area, with the code to type when they pay, what it takes off and until when. They are not in the list of coupons and offers, which they could fill: people with `promotions:issued:read` see who was given which, what earned it and whether it was used (`GET /api/v1/catalogue/promotions/issued`). To pause or remove one, change it as a coupon.

These are the workspace's own. The operator's promotions on Whity's plans are another list (`/api/promotions`, `plans:manage`); both use the same rules for when one counts (`PromotionRules`).

## The public page

`/menu/<@handle>` shows what is live and sold out, by section, with the workspace's name, logo and colour, whether it is open now and when it opens next. It needs no sign-in. It is **off** until somebody with `settings:write` turns on `catalogue.menu_page_enabled`, and the workspace needs an @handle. Turned off, unknown and suspended workspaces all answer the same 404.

## Permissions

| | |
|---|---|
| `catalogue:read` | See the menu, its categories, add-ons and hours |
| `catalogue:write` | Change them, and take a listing live, off, or mark it sold out |

Migration 409 gave them to every role that already read or changed the inventory.

| | |
|---|---|
| `promotions:read` | See coupons and offers, and how much they were used |
| `promotions:write` | Make and change them |

Migration 410 gave them to every role with `catalogue:read` and `catalogue:write`.

| | |
|---|---|
| `promotions:issued:read` | See the coupons given to customers, who has which and whether it was used |

Migration 419 gave it to every role with `promotions:read`.

## API

| Method and path | |
|---|---|
| `GET`, `POST /api/v1/catalogue/listings` | The list, with search and filters; add one |
| `GET`, `PATCH`, `DELETE /api/v1/catalogue/listings/{id}` | |
| `POST /api/v1/catalogue/listings/{id}/status` | Take a step: `{"to": "live"}` |
| `GET /api/v1/catalogue/listings/{id}/history` | |
| `POST`, `PATCH`, `DELETE /api/v1/catalogue/listings/{id}/photos[/{photo_id}]` | |
| `/api/v1/catalogue/categories`, `/api/v1/catalogue/addon-groups` | List, add, change, delete |
| `GET`, `PATCH /api/v1/catalogue/settings` | The public page's switch and link, the currency, plugins' pricing rules, the states |
| `GET`, `POST /api/v1/catalogue/promotions`, and `GET`, `PATCH`, `DELETE` on one | Coupons and offers |
| `GET /api/v1/catalogue/promotions/issued`, and `GET` on one | Coupons given to one customer; filter by `profile_id`, `source_type`, `state` |
| `GET`, `PUT /api/v1/opening-hours/{type}/{id}` | `workspace/0`, `ou/12`, `listing/7`. `PUT` replaces the whole set |
| `GET /api/v1/public/menu/{workspace}` | No sign-in; `{workspace}` is its @handle, without the @ |

Agents reach the same through the `core.catalogue` toolset, and API keys through the scope areas `catalogue` and `promotions`.

## For plugins

`Catalogue\Listings`, `Hours\OpeningHours`, `Promotions\Promotions`, pricing rules, conditions, events and states: [Plugin-Development](Plugin-Development.md), steps 12m to 12o.
