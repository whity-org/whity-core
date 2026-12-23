# 52 · Splash screens after sign-in

**Status: proposed on 23 December 2026 (WHIT-1797); the owner decided the kinds in section 3 the same day.** The register rows are SP.1–SP.16. Nothing shows anywhere until an admin publishes a splash.

The owner, 23 December 2026: "we want whity to support marketing splash screens on login with dismiss and show later".

A **splash** is one large card, shown once a person has signed in, over their home page: a picture, a heading, a short text, one main button, **Show me later** and **Dismiss**. Clickable card: [`components/TplSplash`](components/TplSplash/index.html).

## 1. What a person sees

| Computer | Phone | Phone, Arabic, dark | Easy mode |
| --- | --- | --- | --- |
| ![Splash on a computer](components/TplSplash/pictures/splash-computer-en-light.png) | ![Splash on a phone](components/TplSplash/pictures/splash-phone-en-light.png) | ![Splash on a phone in Arabic](components/TplSplash/pictures/splash-phone-ar-dark.png) | ![Splash in easy mode](components/TplSplash/pictures/splash-easy-phone-en-light.png) |

- **Computer:** a card 920px wide, the picture on one side. **Phone:** the whole screen, the buttons at the bottom under the thumb. Heading `text-2xl` (24px), text `text-lg` (18px), buttons 44px, 48px on a phone. In Arabic everything changes side.
- It wears the workspace's skin and theme, light or dark. It says who speaks: "From Learnco", or the installation's name for one of the operator's.
- It opens with its picture ready to paint. When the picture is late or broken, it opens without the picture half (480px wide on a computer), never with an empty box.
- An outside link opens a new tab, and the splash says where: "Opens learnco.example in a new tab".
- It fades in and moves 8px (250 ms). With reduce motion it is simply there. A screen reader hears it as a dialog, with the heading as its name and the picture's text.

| The person | What it means |
| --- | --- |
| Presses the main button | They go there, and never see this splash again |
| **Dismiss** | They never see this splash again, on any device |
| **Show me later**, Escape, or closes the browser | It comes back at their next sign-in: not on a reload, in a new tab, or when the session renews itself |

**In easy mode** (section 53) it follows that mode's sizes: 20px text, a 60px button, one button and the link "Not now". There is no Dismiss to choose; the second "Not now" counts as one. A required notice also has **I've read it**, and there "Not now" always brings it back.

## 2. When it shows

One queue decides what may open after a sign-in ([`web/lib/after-sign-in.tsx`](../../web/lib/after-sign-in.tsx), WHIT-1798): **one short question (easy mode), then one of** a set-up or a plugin's own question, a splash, a tour. The rest wait for the next sign-in.

A splash opens on the home page only. Password, two-step code, choosing a workspace, accepting an invitation and the operator's first set-up all come before the home page, so it can't cover them. Somebody who followed a link to a record goes to the record and sees no splash that time. If the call fails, takes over 3 seconds, or the person has already started to click or type, nothing opens.

**Which one**, when several are waiting: a required notice first; then the author's order (first, usual, last); then one the person hasn't seen before one they put off; then the workspace's before the operator's; then the newest.

## 3. Who makes them, who sees them

| Made by | Seen by | Who may |
| --- | --- | --- |
| A workspace | Its staff: all of them, or the roles chosen | People with the new permission **Make splash screens** (`splash:manage`). Roles that change the workspace's settings get it |
| The operator of the installation | The staff of every workspace, or only the people who run each workspace | The same permission, in the operator's own workspace |
| An app (plugin) | Nobody by itself. It brings a ready-made splash; an admin starts from it, checks it and publishes it | |

**Private people and customers never see one.** Each splash has an audience, and `staff` is the only one there is. Customer-area splashes get their own value and their own page in the customer area later; the server refuses the value today.

**The operator's splashes come in four kinds.** The owner, 23 December 2026, asked whether a paid workspace may turn them off: "make it tiered... feature announcment, marketing, etc not all are the same so they can keep what they want if paid". The names and the details below are the coordinating agent's reading of that.

| Kind | For | A paid workspace | A free workspace |
| --- | --- | --- | --- |
| **Required notice** | Security, maintenance, changed terms, a payment problem | Always shown | Always shown |
| **What's new** | New features | Turns it off or on | Shown |
| **Tips and training** | How to do something better | Turns it off or on | Shown |
| **Offers and marketing** | Plans, prices, events | Turns it off or on | Shown |

- The operator **must choose** a kind to publish. Nothing is chosen at first.
- A **required notice** also needs what it is about and why everybody must see it. Both go in the audit log with the author's name; the people who see the notice don't see the reason. They choose **Show me later** or **I've read it**, never Dismiss, or the main button. The editor says that an offer or a new feature must not go out as one. A copy asks for the reason again.
- The three switches are in the workspace's Settings → Splash screens, all on at first. On a free plan they are visible, on and locked, with one line saying why.
- The server decides at each sign-in, from the plan feature `splash.hide_news`. An installation without plans has it. When the plan no longer includes it, every kind shows again and the choices are kept for later.
- The editor and the publish question tell the operator who will not see it: "Not shown in 12 workspaces that turned off “Offers and marketing”". A total, never which ones.
- A workspace's own splashes, also one started from a plugin's, have no kind and no switch.

## 4. The editor

Settings → Splash screens: a list with the name, state, dates, who sees it and the numbers; then one page for each splash.

| Computer | Phone |
| --- | --- |
| ![Editor on a computer](components/TplSplash/pictures/editor-computer-en-light.png) | ![Editor on a phone](components/TplSplash/pictures/editor-phone-en-light.png) |
| ![Editor in Arabic with the phone preview](components/TplSplash/pictures/editor-computer-ar-light.png) | ![Editor on a phone in Arabic, dark](components/TplSplash/pictures/editor-phone-ar-dark.png) |

- **Fields only**, no HTML and no scripts: heading (60 letters), text (240), button (30), what the picture shows (160), each in English and Arabic. One language is enough to publish; people who read the other then get the one there is, and the editor says so.
- **Picture:** PNG, JPEG or WebP up to 5 MB, through the same path as a form's banner. It is stored with the workspace's brand pictures, at an address nobody can guess but which needs no sign-in. The editor says so: nothing confidential in the picture.
- **Text for the picture is required** to publish.
- **Opens:** a page in Whity (`/…`) or an `https` address. Nothing else is accepted.
- **Live preview**: computer or phone, light or dark, in the language being written. On a phone the preview is a button.

| State | What happens |
| --- | --- |
| Draft | Only its authors see it. Can be deleted |
| Published | Shown from its first day to its last. Before the first day the list says "Starts 4 January" |
| Ended | By its last day or by **End it now**. Can be copied into a new draft, or deleted |

A change to a published splash shows at once, but not to people who dismissed it. To tell them again, copy it.

**Numbers:** shown to, opened, dismissed, later. Each counts people, not times. Totals only: there is no list of names, in the screens or the API.

## 5. Data

Migration 484, and 486 for the kinds. All three carry `tenant_id`; the operator's rows are tenant 0's.

| Table | Holds |
| --- | --- |
| `splashes` | State, kind (the operator's only), what a required notice is about and why, audience, reach (all, the people who run the workspace, or roles), order, dates, link, picture, the texts as JSON for each language, who made it |
| `splash_roles` | The roles chosen |
| `splash_answers` | One row for each person and splash: first shown, last answer, how often put off. Deleted with the account or the splash |

The phone and desktop apps already have in-app messages (`app_messages`, WHIT-1605): a banner or card that anyone may read without signing in, chosen by plan and app version, with nothing kept about who saw it. A splash is the opposite on each point (signed in, by role, remembered for each person), so it has its own tables. It uses the same shape for texts and the same rule for links.

`sessions.after_sign_in_at` (migration 482) keeps "once for each sign-in". Making, changing, publishing, ending and deleting a splash, and choosing which kinds to show, are in the audit log. What a person answered is not.

| Address | For |
| --- | --- |
| `GET /api/v1/me/splash` | The one splash waiting for me, or nothing |
| `POST /api/v1/me/splash/{id}` | `shown`, `opened`, `dismissed`, `later`, or `not_now` (easy mode) |
| `/api/v1/splashes`, `/{id}`, `/{id}/picture`, `/{id}/publish`, `/{id}/end`, `/{id}/copy` | The authors, with `splash:manage` |
| `/api/v1/splashes/settings` | Which of the operator's kinds show here, and the roles to choose from |

AI apps connected to Whity are not offered any of these.

## 6. For plugins

**A place in the queue** (SDK 1.251). An overlay of a web extension asks with the same hook as core:

```tsx
import { useAfterSignIn } from '@whity/plugin-sdk/web';

const place = useAfterSignIn({ id: 'level-question', kind: 'setup', wants: level === undefined ? null : level === null });
if (!place.active) return null;
return <LevelQuestion onAnswer={() => place.done()} />;
```

`kind` is `setup` or `tour`. `question` is core's alone: easy mode asks at every sign-in until the person ticks "Don't ask me again", so a second question beside it would never get its turn.

**Ready-made splashes** (SDK 1.254). A plugin implements `PluginSplashesInterface` and returns `Splash` values: id, heading, text, button, link, picture file and its text, in English and Arabic. They appear under "Start from" in the editor. Nothing a plugin declares is shown to anybody until an admin publishes it.

## 7. Left out

Customer-area and private people's splashes; the phone and desktop apps; video, animation, more than one picture or button; choosing people by anything but role; reminders after some days; A/B tests; approval before publishing; translations by AI.

## 8. Questions

**Decided by the owner on 23 December 2026:**

1. **May a workspace turn off the operator's splashes?** By kind, on paid plans, as in section 3.

**Decided by the coordinating agent on 23 December 2026, not by the owner,** who can still change them:

2. In easy mode, where there is no Dismiss, the second "Not now" counts as one.
3. A plugin's splash is published by an admin; it never shows by itself.
4. One language is enough to publish, with a warning.
