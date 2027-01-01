# 58 · Home workspaces

**Status: decided, 1 January 2027. Nothing is built.** The owner accepted every choice in section 9; they are also in `00-decision-register.md`. Building starts after the file upload work (WHIT-2336).

The ask (owner, 1 January 2027): make this "a whity native feature since people should be able to use whity" for their home, "specific to a type of workspaces call it personal or home... so that people get workspaces for their companies as members or owners and a home workspace free of charge to track personal home needs from finance maintenance etc".

## 1. In short

- **A workspace has a kind:** Company (every workspace today) or **Home**.
- **Home is free of charge.** It has no trial and no card.
- **Same Whity, different rooms.** A Home shows Money, Pools, Debts, House, Calendar, Files and Chat. It doesn't show customers, invoices, sales, payroll or staff tools.
- **One account.** The switcher lists a person's Home beside the companies they own or work in.
- **Company and home never mix.** A company's owners, admins and agents get no access to a member's Home, and can't see that it exists.

## 2. What exists today (develop 4dd15d9e0)

| Area | Today | What a Home needs |
| --- | --- | --- |
| Kind of workspace | None. `tenants` has no kind | A kind, set when the workspace is made |
| Creating | `WorkspaceCreator`: the first owned workspace is on the default plan, later ones start a paid trial (`AdditionalWorkspacePlan`) | A Home must never start that trial |
| Limit | `WorkspacesTowardsLimit` counts unpaid owned workspaces towards `workspaces.max_owned_per_person` | A Home must not use up a company's place, or make the next company a paid one |
| Menu | `HiddenNavIds` hides pages for the whole installation | A menu by kind, per workspace |
| Money | Accounting: a ledger, bills, expense claims, reports, for companies | A short payment form, and pools |
| Workspace apps | A manifest's expressions read only the current record | Totals across payments, so a no-code app can't do this |
| Repeats and reminders | No repeating bills and no date trigger for automations | Both, for bills and maintenance |

## 3. Starting a Home

- `/workspaces/new` asks first: **For a company** or **For my home**. Sign-up asks the same.
- For my home asks for a name and a currency, and nothing else. The person lands on Home with one next step: "Add what you have now".
- **An existing workspace can become a Home.** Only an owner can do it, and only when it isn't on a paid plan. Whity first lists what will leave the menu. Nothing is deleted: hidden records stay and come back if the owner changes the kind again.
- Turning a Home into a company follows the company rules for plan and limit from that day.

## 4. Money

### 4.1 A payment is the base

Everything is worked out from payments. Nobody types a balance, except the amount they start with.

| Field | Needed | Notes |
| --- | --- | --- |
| Amount | Yes | The Home's currency |
| Kind | Yes | Money out (default), money in, moved between places, set aside in a pool |
| What for | Yes | A pool or a monthly line |
| Paid from | Yes | A place: cash, a bank account, a card |
| Who paid | Yes | Filled with the signed-in person |
| Date | Yes | Filled with today |
| Detail, shop, receipt, note | No | |
| Split | No | One payment over several lines; the parts must add up to the amount |

**Stages:** Planned, Paid, Cancelled. A planned payment keeps its guess when it is paid, so the plan and the real amount can be compared. A planned one past its date shows as Late. Planned payments never change a balance.

**Places hold no secrets.** A place has a name and a kind. Whity doesn't ask for account or card numbers, connect to a bank or move money.

### 4.2 Pools

Money set aside for something that isn't paid every month: rent paid quarterly, health, repairs, a pet, a trip.

- **Balance** = starting amount + set aside − paid from the pool.
- **Average** = paid from the pool over the last 12 full months ÷ 12. With less than 12 months of history, it divides by the months there are and says so.
- **Suggested each month** is the larger of:
  1. the average, plus what is missing from the cushion spread over 12 months;
  2. for each planned payment, in date order: (all planned up to that date − balance) ÷ months left, never below zero.
- **Cushion** = the largest single payment in the last 12 months, unless the person sets one.
- Whity suggests, and the person decides. Pools can't hold more than the places do: if they would, Home says by how much.

*Invented example:* a pool holds 100. A bill of 400 is planned in 3 months. The suggestion is (400 − 100) ÷ 3 = 100 a month.

### 4.3 The month

One page: money in, monthly lines, pools, debts, and what is left. Each line shows planned, paid and remaining. A new month copies the lines, not the payments.

### 4.4 Repeating payments

Weekly, monthly, every N months or yearly. Each makes one planned payment ahead of time and never marks it paid.

**Bills that come after the month.** Water and electricity are often billed once the month is over. A payment can say which month it is **for**, apart from the day it was paid. Compare and average by the month it is for; balances go by the day it was paid. A pool filled every month pays the bill when it arrives.

### 4.5 Debts, both ways

Who, how much, which way, and an optional date. A repayment is a normal payment linked to the debt. **Owed back to me** covers a bill paid for somebody else or for a company the person owns. The first version doesn't link to the company's workspace, so neither side sees the other.

### 4.6 Income from several sources

Each money in names its source. A source may carry a split, for example half to debts and half to pools, offered as a suggestion on each payment.

## 5. House

- **Things:** name, room, kind, state (have, need, looking for, idea), price, bought on, warranty until, receipt and manual.
- **Maintenance:** what, how often, last done, next due, who does it, cost. Marking it done makes the payment and sets the next date.
- **Reminders:** a repeating job and a warranty remind before the date, in the Inbox and by the person's usual notices.
- A thing on the need list can become a planned payment.

## 6. People and privacy

- **Roles:** Owner, Adult (sees and changes everything) and Helper (adds payments and ticks maintenance, sees no balances). A person is invited, as today.
- **Operators** see that a Home exists, its kind and its size, never amounts or names of records, in any list, report or support screen.
- **Agents** are off in a new Home. If turned on, they propose and a person accepts, as everywhere.
- No public page, booking, sign-up page or customer area. Its handle doesn't resolve for the public.
- Export and delete work as in section 36.
- **No financial advice.** Whity adds up and compares. It never recommends an investment.

## 7. Building it

- `tenants.kind`: `company` (default) or `home`, with a check. Read through one class, so no feature tests the text itself.
- Home is a core module with its own tables: places, pools, payments, payment parts, repeats, debts, things and maintenance. All are keyed by `tenant_id`, with amounts in minor units.
- **Not built on the ledger.** A household payment isn't a double entry, and the chart of accounts, periods and tax would all have to be hidden. Export to CSV keeps a way out.
- Balances are worked out on the server from payments, in one place, used by the page, the API and exports.
- The server refuses company-only routes in a Home and Home routes in a company. Hiding the menu is not the protection.
- Money routes need a permission of their own, and it isn't given to API keys by default.

## 8. Order

| Step | What a person can do after it |
| --- | --- |
| HM-1 | Make a Home, or turn an existing workspace into one. Free, with its own menu |
| HM-2 | Write payments and see what is in each place |
| HM-3 | Pools, the month and repeating payments |
| HM-4 | Debts, owed back and income splits |
| HM-5 | Things, maintenance and reminders |
| HM-6 | Import from a spreadsheet; the phone app |

HM-1 to HM-3 are the first useful version. All of it stays behind an installation switch, off until the owner turns it on. Migration and SDK numbers are asked for when each step is ready.

**Done means, for every step:** tests on the real database, including that one workspace can't read another's Home; English and Arabic; light and dark; computer and phone.

## 9. Decisions

| # | Decision | Choice | Status |
| --- | --- | --- | --- |
| HM.1 | A kind of workspace | Company or Home | Decided, 1 January 2027 |
| HM.2 | Price | Home is free of charge | Decided, 1 January 2027 |
| HM.3 | Name | Home (المنزل), not Personal: several people can share it | Decided, 1 January 2027 |
| HM.4 | How many | One owned Home per person, outside the company limit. Joining others' Homes isn't limited | Decided, 1 January 2027 |
| HM.5 | People in a Home | Up to 6, free | Decided, 1 January 2027 |
| HM.6 | Existing workspaces | An owner can turn one into a Home; nothing is deleted | Decided, 1 January 2027 |
| HM.7 | Money | Its own simple payments, not the accounting ledger | Decided, 1 January 2027 |
| HM.8 | Roles | Owner, Adult, Helper | Decided, 1 January 2027 |
| HM.9 | Operators | Never see a Home's contents | Decided, 1 January 2027 |
| HM.10 | Agents | Off until an owner turns them on | Decided, 1 January 2027 |

## 10. Not in this version

Bank connections, moving money, market prices for gold or shares, tax, several currencies in one Home, and a link between a Home and a company's books.
