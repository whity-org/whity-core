# 53 · Easy mode

**Status: approved by the owner on 23 December 2026 (WHIT-1799), from the pictures and the clickable cards: "Yes, build it".** The register rows are EZ.1–EZ.15, each with its status. One question is open: who is asked after sign-in (section 12). Easy mode is off for everybody who has not chosen it.

The owner, 23 December 2026: "In easy mode we need a toggle for dark mode/light mode", "we need the easy mode in whity native also", and about the question: "ask people clearly about easy mode and add a button to don't ask again and keep asking everytime they login unless they tick it".

**Try it:** open [`components/TplEasyMode/index.html`](components/TplEasyMode/index.html) in a browser. Everything can be pressed. The row above the screen changes the screen, the person, the language, light or dark, and computer or phone.

| The question | Home |
| --- | --- |
| ![The question on a computer](components/TplEasyMode/pictures/question-computer-en-light.png) | ![Home on a computer](components/TplEasyMode/pictures/home-computer-en-light.png) |

| Home, dark | الرئيسية، فاتح | السؤال، داكن | A page without an easy version |
| --- | --- | --- | --- |
| ![Home on a phone, dark](components/TplEasyMode/pictures/home-phone-en-dark.png) | ![Home on a phone in Arabic](components/TplEasyMode/pictures/home-phone-ar-light.png) | ![The question on a phone in Arabic, dark](components/TplEasyMode/pictures/question-phone-ar-dark.png) | ![An ordinary page in the easy frame](components/TplEasyMode/pictures/usual-phone-en-light.png) |

## 1. In short

- **A mode, not a second app.** The same addresses, the same permissions, the same data. A link opens the same thing in both.
- **One thing at a time.** Home says what is next for you, with one filled button. Under it, up to four big actions. Everything else is behind **All of Whity**.
- **Always on screen:** Home, All of Whity, Light or Dark, and **Leave easy mode**.
- **Six everyday jobs** get easy screens of their own. Every other page opens as it is today, inside the easy frame, with larger text.
- **People are asked** at each sign-in, until they tick "Don't ask me again". The question is off until an installation or a workspace turns it on (section 8).
- **Full stays the default.** Nobody is moved to easy mode unless they, or their workspace, choose it.

## 2. Who it is for

People who find business software hard and use a phone and little else. Three of them, used in the cards:

| Person | Came to | What stops them today |
| --- | --- | --- |
| The owner of a shop | say yes to a purchase, answer a customer, send an invoice | the menu, the number of cards on Home, small text |
| A receptionist in a clinic | see who is next, say who came, move a booking | the calendar grid |
| A professor | fill a form, answer a message | finding the form |

It is not for setting up a workspace, for reports or for running the platform. Those stay in full Whity, reached through All of Whity.

## 3. The frame

It replaces the sidebar, the search bar and the phone's tab bar while easy mode is on.

| | Computer and tablet | Phone (under 640px) |
| --- | --- | --- |
| Top | The product's logo, the workspace when there is more than one, Home, All of Whity, Light/Dark, Leave easy mode | The logo (its square mark beside a workspace), the workspace, Light/Dark |
| Bottom | Nothing | Home, All of Whity, Leave easy mode |

- **Light and Dark** are two labelled buttons side by side, the current one filled. A single button that says "Dark" leaves people unsure whether it is dark now or will be. It uses Whity's existing setting (`theme-mode`), so it is the same choice as in My settings, kept on this device. Someone who follows the device's setting keeps doing so until they press one.
- **Leave easy mode** acts at once and stays on the same page. A message says "You're in full Whity now", with **Back to easy mode**. After that the way back is My settings, Language and display.
- **Notices** about the workspace (maintenance, a trial that ends, two-step sign-in) still show, under the bar. The question about notifications waits for full Whity.
- **What was typed stays** when someone enters or leaves easy mode, because the page itself is not opened again.
- **The look is the workspace's:** its skin, theme, logo, fonts and words. Tokens only.

### Changing workspace

The product's logo is always there, by the same rule as in the full app's menu: it stays until the workspace may put its own in its place. For somebody who belongs to more than one workspace, the workspace's name beside it is a button with a border and an arrow. It opens a large list: each workspace's logo and name, "You are here" on the current one, and whether something waits there. One press changes the workspace and opens its Home. With one workspace the name is only a name.

It uses core's own switcher, its data and its rules, which the work on skins is improving now; easy mode only makes it large. A person's mode goes with them to every workspace.

| Changing workspace | In Arabic, dark |
| --- | --- |
| ![Which workspace](components/TplEasyMode/pictures/workspaces-phone-en-light.png) | ![Which workspace, in Arabic](components/TplEasyMode/pictures/workspaces-phone-ar-dark.png) |

### Sizes

| | Easy screens | Ordinary pages in the frame |
| --- | --- | --- |
| Text | 20px, nothing under 18px | 18px, small print 16px |
| Page title | 28px on a phone, 32px on a computer | The page's own, one step larger |
| Buttons and fields | 60px, choices 88px | 48px |
| Filled buttons | One | The page's own |
| Width | 860px for lists, 680px for one question | The page's own |

**Cards in one group are the same size** (the owner, 23 December 2026, EZ.16). The same width and the same height, lined up, on a phone and a computer, in Arabic and English. When one text is longer, every card in the group takes the tallest one's height; text is never cut. A message's preview is its first words. The same holds for a page's buttons. `EasyChoices` and `EasyButtons` do this, so a screen uses them rather than its own boxes, and a browser test measures it.

Weights stay 400, 500 and 600. Text is always the ink colour, never the muted grey. Someone with Larger text or Higher contrast on keeps them; easy mode never changes those settings, so leaving it leaves them as they were.

### Keyboard and screen reader

A "Skip to the page" link comes first. On a new page the focus goes to its title, so a screen reader reads it. Light/Dark is a radio group. Nothing depends on colour, hover or dragging. Back is a real button on every page, and the browser's own Back works too.

## 4. Home

`/dashboard`, in this order:

1. **The greeting**, with the first name.
2. **Next for you:** one thing, in a sentence, with one filled button that names what it does. A line under it says how many more are waiting and opens the list.
3. **Up to four big actions.**

When nothing waits it says "Nothing is waiting for you", with no filled button.

### What is next

The first rule that finds something wins:

| Order | What | Comes from |
| --- | --- | --- |
| 1 | Somebody waits for this person's decision or answer: urgent first, then newest (or oldest, for who chose that), as in the Inbox (M.43) | `GET /api/me/waiting`, the list behind Home and the Inbox |
| 2 | Something of theirs is within the hour, such as a booking | The calendar |
| 3 | Somebody wrote to them and has no answer | Chat |
| 4 | Something they began and didn't finish, such as a form | Forms |

An agent's proposal says which agent and for whom, and stays dashed (AG rules). Apps add their own rows (section 9).

### Which actions

An action shows only when the person may do it: the same permission that puts its page in the menu. When more than four are left, the ones this person did in the last 90 days come first, read from the records themselves (the invoices they made, the messages they sent). **Nothing new is recorded about what people press.** On the first day the order is the one in section 5. Someone can fix their own four with **Change these**, at the end of All of Whity; that comes later.

## 5. The first six jobs

There are no numbers to choose from: Whity does not record which pages people open. The six come from the places the owner already gave the phone (PW.1, M.11: Inbox, Chat, and the tiles in Create), checked against the three people in section 2. Each can be finished on a phone in under a minute, and each has somebody waiting at the other end.

| # | Job | Address | Why it is in | Steps |
| --- | --- | --- | --- | --- |
| 1 | Answer what waits for you | `/admin/inbox`, `/admin/approvals` | Work stops until it is done, and the person who can do it is often the one least at ease | The question, what matters, yes or no |
| 2 | Reply to a message | `/chat` | Daily for all three | Who wrote, the message, an answer |
| 3 | See today's bookings | `/calendar` | A receptionist's whole day; the grid is Whity's densest screen | A list by time, then one booking: came, call, move, cancel |
| 4 | Find a person | `/contacts` | The start of a call | A name, then Call, Write, or an invoice |
| 5 | Make an invoice | `/money/invoices/new` | How a shop gets paid | Who, what, check and send |
| 6 | Fill a form | `/admin/x/forms-catalog` | A professor's most common task | One question on each page |

Built in this order. The next ones, when the owner wants them: take a payment, make a booking, read and sign a document, count stock, tasks.

| Decide | Decided | Today's bookings | Before cancelling |
| --- | --- | --- | --- |
| ![A purchase to approve](components/TplEasyMode/pictures/approve-phone-en-light.png) | ![Approved, with undo, in Arabic](components/TplEasyMode/pictures/approved-phone-ar-light.png) | ![Bookings in Arabic](components/TplEasyMode/pictures/today-phone-ar-light.png) | ![Before cancelling a booking](components/TplEasyMode/pictures/cancel-phone-en-light.png) |

| Reply | One person | Fill a form |
| --- | --- | --- |
| ![Reply to a message](components/TplEasyMode/pictures/message-phone-en-light.png) | ![A contact in Arabic, dark](components/TplEasyMode/pictures/contact-phone-ar-dark.png) | ![One question of a form in Arabic](components/TplEasyMode/pictures/form-phone-ar-light.png) |

![The last step of an invoice](components/TplEasyMode/pictures/invoice-computer-en-light.png)

### Rules every easy screen keeps

- **The title is the question or the thing**, in everyday words. "Can Ahmad buy flour and butter?", not "Purchase order PO-0142".
- **One filled button**, and it is the usual next step. Before something that can't be undone, the filled button is the safe one, except where the page is itself the last check, as when an invoice is sent.
- **Undo or ask, never both, never neither.** What can be undone happens at once and the next page offers Undo, for as long as Whity's own undo lasts. What can't be undone gets a page of its own that says what will happen and who is told. No small dialogs.
- **What was typed is kept** when someone stops halfway, wherever Whity keeps drafts today.
- **Errors say what to do**, with one button. The old answer is still in its field.
- **"See the whole …"** opens the ordinary page, still in the easy frame.
- **A request shows what decides the answer:** its total first, with the currency, then up to three main fields (who it is for or from, what, by when), then who asked and when. Without a total, its amounts as they are printed; without any, the page says so. Only fields the document itself prints, so it never shows more than the person can read on it.
- **Numbers agree.** Home and a list count by the same rule and use the same words: "3 left today, the next at 10:30" is what neither came, was missed, nor is over, requests included; new messages are counted in conversations, without the muted ones; "2 things are waiting" is the one on Home and the rest beside it.
- **Nobody sees the wrong frame first.** A browser that doesn't know the person yet waits for the account's answer, three seconds at most.

## 6. All of Whity, and pages without an easy version

All of Whity is `/more`, the list the phone already has (PW.2), in large rows with search at the top: the same groups, the same permissions, then My settings and Sign out. It takes the product's name: "All of {product}" (PI.1), "كل ما في {product}".

![All of Whity](components/TplEasyMode/pictures/all-computer-en-light.png)

A page without an easy version opens at its own address, unchanged apart from the sizes in section 3. One line above it says so: "This is the full page. Home takes you back to the large buttons." Chat and a screen that asks for focus fill the window and have no line. Wide tables scroll sideways inside their own box, never the whole page. The document editor keeps the whole screen and its own way out. A plugin's screen that asks for focus keeps the whole screen until SDK 1.252, and core's frame from then on (section 9).

## 7. The question after sign-in

"How would you like to use Whity?", two choices, each with a small picture and a line, a tick box "Don't ask me again" that starts empty, and Continue.

- **Somebody who hasn't answered yet sees nothing chosen**, not even Full. Continue then says "Choose Easy or Full first.", so nobody lands in easy mode by pressing Continue. Somebody who has answered before sees their last answer chosen, so it is one press.
- **At every sign-in until the box is ticked**, on every device. Not on a reload, a new tab, a renewed session or a change of workspace.
- **It is about the person.** The answer and the tick are kept with the account and hold in all their workspaces and on all their devices.
- **It waits for Home.** Somebody who signs in from a link in an email gets their page first and is asked when they come to Home.
- **Not asked:** customers in the customer area, private people (PV), and the people who run the platform, in its system workspace.
- **Undoing the tick:** My settings, Language and display, "Ask me after I sign in". The switch shows only where a workspace asks.
- **Escape leaves everything as it was**, and asks again at the next sign-in.

| The first time | The next time |
| --- | --- |
| ![Nothing chosen, in Arabic, dark](components/TplEasyMode/pictures/question-phone-ar-dark.png) | ![The last answer chosen](components/TplEasyMode/pictures/question-again-phone-en-light.png) |

### Its place in the queue

There is one queue for the moment after sign-in (WHIT-1798, section 52), and the question brings no queue of its own. It joins with `useAfterSignIn({ id: 'easy-mode', kind: 'question', wants })`: `wants` is null while the person's answer is loading, then true or false. The question shows while `place.active`, and calls `place.done()` when it is answered.

- It goes first, before set-up, a splash and a tour, on Home only.
- It gets the whole screen, not a box over Home.
- After the answer at most one splash or tour may follow at the same sign-in. Otherwise people who never tick the box would never see one.
- The queue waits three seconds at most. Somebody who has already begun to click or type is asked at the next sign-in instead.

## 8. Workspace settings

Settings, General, a card **Easy mode**, for people who may change the workspace's settings (`settings:write`):

| Setting | Choices | Default |
| --- | --- | --- |
| People here start with | Full · Easy · Easy for some roles | Full |
| Ask people after they sign in | On · Off | **Off** |

A person's own answer always wins, in both directions and whatever the workspace changes later. The tick wins over the workspace's On.

**Merging or updating never starts the question.** One setting decides it, `easy_mode.ask`, and its built-in value is Off. It is read like every other setting: the workspace's own value, else the installation's, else Off. An installation that follows new versions by itself therefore changes nothing for its people. Whoever runs an installation turns it on once for all its workspaces, and a workspace can still turn it off, or on, for itself. `easy_mode.start` works the same way, with Full built in. When somebody works in several workspaces and hasn't answered, each workspace's own start applies there; when any of them asks, they are asked.

## 9. For plugins (SDK 1.252)

Additive. A plugin that does nothing works as in section 6.

**In PHP**, `Contribute\PluginEasyModeInterface`:

```php
interface PluginEasyModeInterface
{
    /**
     * @return array{
     *   actions?: list<array{id: string, label: array{en: string, ar: string}, line?: array{en: string, ar: string},
     *                        icon?: string, permission: string, screen: string, path?: string}>,
     *   next?: array{source: string, permission: string},
     *   startsEasy?: list<string>,
     *   own?: bool
     * }
     */
    public function getEasyMode(): array;
}
```

| Part | What it is |
| --- | --- |
| `actions` | Up to four big actions, each opening one of the plugin's own screens. Listed only to people with the permission. Home's four places: core's own first, and where core has enough to fill them, two are for plugins, in load order. Letting a product's skin name the four is later |
| `next` | One GET route of the plugin that answers what is next for this person: `{"data": [{"id", "title", "line", "action", "path", "kind": "waiting"\|"soon"\|"unanswered"\|"unfinished", "at"}]}`. Core puts the rows in its own four kinds. `waiting` rows go in with core's, in the order the person's Inbox has, after what is urgent there; the other kinds are oldest first. A route that fails or takes over three seconds is left out |
| `startsEasy` | The plugin's own roles whose people start in easy mode when the workspace hasn't said otherwise. The person's answer still wins |
| `own` | True when the plugin brings an easy mode of its own, with its own question. In a workspace where it is on, core asks nothing, starts nobody in its easy mode, doesn't use its own frame, and leaves Easy or Full out of My settings, so nobody meets two easy modes or two questions. What a person chose stays with their account and holds in their other workspaces |

**On the web**, in the plugin's web extension:

```tsx
export default defineWebExtension({
  plugin: 'LearncoCourses',
  screens: { 'learnco-courses': CoursesScreen },
  easyScreens: { 'learnco-courses': EasyCourses }, // the same address, in easy mode
});
```

- `useWhityHost().theme` reads and changes light and dark at once, without a reload: the same setting as core's own switch.
- `useWhityHost().easy` says whether easy mode is on, for a screen that only needs small changes.
- `@whity/ui/easy` has the parts core's own easy screens use: the page with its title and focus, the big choice, the step with Back and one filled button, the finished page with Undo, the page before what can't be undone. They bring the sizes and the tokens.
- In easy mode `<ScreenLayout focus />` keeps core's frame, so a plugin never has to draw a Home or a Leave button.
- `Easy\EasyMode::of($profileId)` reads a person's mode on the server. `Easy\EasyMode::adopt($profileId, 'easy' | 'full', dontAskAgain: true)` hands over an answer a person already gave the plugin, and that they asked not to be asked again; it is kept only when they have none in core yet.

**A product that already has its own easy frame** says `own` at first, so core stays quiet. It moves in four steps, each safe alone: hand over people's answers with `adopt()`; declare `actions`, `next` and `startsEasy`; list its screens under `easyScreens`; remove its own bar, switch and question together with `own`.

## 10. How it is stored

| What | Where |
| --- | --- |
| The person's mode: `easy`, `full`, or not answered | `profiles.app_mode`, migration 483 |
| Whether to ask after sign-in | `profiles.ask_app_mode`, true at first, migration 483 |
| The workspace's two settings | The settings table, `easy_mode.start` and `easy_mode.ask`; no migration |
| Shown at this sign-in | The queue's own mark on the session (section 52) |

Both columns belong to the person, like the text size next to them, and are read and changed through `/api/me/display-preferences`, which only ever touches the signed-in person. Easy mode adds no permission and no data route of its own: easy screens call the same routes as the full ones, so tenant isolation and permissions are the ones already there. The mode is also kept in the browser, so the right frame is there from the first paint.

## 11. What is left out

- A different mode on the phone and the computer. One answer for the person is easier to explain; asked again if people want it.
- The phone and desktop apps. The same account setting can drive them later.
- Easy versions of set-up, reports, building forms or documents, and anything on the platform's own pages.
- Reading aloud, voice, pictures of faces, and an assistant that does the job for the person.
- Counting what people press.
- Changing Home's four actions by hand: later.

## 12. The owner's answers

| # | Question | Answer |
| --- | --- | --- |
| 1 | The look: the frame, Home and the question as in the cards? | Yes, 23 December 2026 |
| 2 | Who is asked after sign-in? | **Open.** Built as: nobody, until a workspace or an installation turns it on. Asking everybody on an installation is one setting there, `easy_mode.ask` |
| 3 | The first six jobs, in the order of section 5? | Approved with the cards, without a remark on each. The first three are built first, so he can try them |

Two smaller choices are the team's, and he can change them: after the question at most one splash or tour may show at the same sign-in, and Leave easy mode acts at once with a way back.

## 13. Order of work

| Step | What |
| --- | --- |
| 1 | The stored mode, the frame, light/dark, the choice in My settings (WHIT-1800) |
| 2 | Home, and jobs 1 to 3: answer what waits, reply to a message, today's bookings. Then real screens to the owner |
| 3 | Jobs 4 to 6, one pull request each |
| 4 | The question and the workspace's settings, on the queue of WHIT-1798 |
| 5 | SDK 1.252, its web parts and its documentation, made from the parts core itself uses |
