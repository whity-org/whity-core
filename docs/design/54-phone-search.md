# 54 · Search at the bottom of a phone

**Status: asked for by the owner on 23 December 2026 (WHIT-1813): "on phones make the search at bottom near the fingers for whity and others".** The look waits for his yes, from pictures. It is built once in core's shell, so every product on Whity gets it.

**One field, 23 December 2026, the owner:** "the search bar on phone we said to keep it below near fingers.. and having 2 search bars on pages is redundant and confusing so pressing the search bar shows clearly that it is searching this page not the whole website with option to switch to whole... /commands will be accessable always". And: "Switching screens should also keep what you have in search and if you change it in another screen and go back to the first the first keeps what it had not what you edited on another screen".

It extends PW.1 (the tab bar), PW.3 (the keyboard), PW.4 (lists) and M.7 (search sits at the bottom on lists). The place at the bottom is for the web app under 640px; one field for a page is for every width. Easy mode (EZ.3), the customer area and the document editor (E.36, PW.6) have no such field and stay as they are.

## At rest

- A field, 44px high and the full width, directly above the tab bar. The top bar keeps the logo and the workspace switcher.
- It slides away after 24px of scrolling down. It comes back after 12px of scrolling up, at the top, at the end of the page, on another page, and when a keyboard or a screen reader reaches it. Its room goes to the page while it is away.
- **It never shares its place.** On a page with a bar or button of its own at the bottom, search is a labelled button in the tab bar, between Chat and More. Such a page is marked `data-phone-dock` (or `data-fills-phone`, like Chat). Core marks a list's selection, the save bar, the calendar's button, the proposal total and private chats; a plugin marks its own.
- It is gone while the page's own keyboard is open, while a form is filled in, in focus mode and in print.

## Open

- The field sits on the keyboard, the results stand above it and grow upwards, the best one nearest to the field. A screen reader still reads field, then best result first.
- Android makes the page smaller for the keyboard. An iPhone lays the keyboard over the page, so the place comes from `visualViewport`. The field takes the focus inside the tap itself, or an iPhone would not open its keyboard.
- Back, a swipe down, Close, or a tap outside closes it, at the same place on the page. Back from a result returns to the page searched from, not to search.
- On its side, a phone wider than 640px has the tablet's top bar, as today.

## One field

- A page with a list hands its search to the field. At rest it says "Search in Inbox". Pressed, it shows **This page** (chosen) and **Everywhere**. Typing filters the page's own list; the switch keeps the words. The chosen side has a tick and bold words, and a screen reader hears it as pressed.
- A page without a list goes straight to everywhere, with no switch.
- "/" opens the commands from both. A phone has a "/" button at the end of the open field. Commands are the same wherever you are, so they show no switch.
- On a computer the field is in the top bar, and searching everywhere opens in the same place.
- A list's Filter and its own main button stand beside the field on a phone. That button is an outline with one word, such as Invite: the filled + on a phone is the app's own. Where they leave no room for "Search in Users", the field says "Search here"; a screen reader still hears the page's name.

**Decided by the coordinator, not by the owner:** Ctrl+K goes to the same field with the same rule, and Ctrl+K once more searches everywhere; the field says so.

## What it found

From the drawing the owner approved on 31 December 2026 (WHIT-2300). The same on a phone and a computer:

- The best match first, whatever its kind. Each result says its kind, its name, a line about it, and why it was found when that isn't plain to see ("close to", "means the same", "is inside it", "fits"). The words that matched are underlined.
- Buttons that leave one kind ("Only: Invoices 3") or one time ("Only: Last month"). Pressed again, everything is back. They stand beside the field, and other words start afresh. A time is offered only when it leaves some of the results and not all.
- A number stands on a button only when it is all of them.
- Nothing found says so and what to try. A search that stopped early, or didn't work, says that instead.

## Each screen's own text

The owner's rule is above. **These details are the coordinator's:**

- Text goes along to a screen that has none of its own. A screen that has its own keeps it, and a screen where it was cleared stays empty until somebody types there.
- A list can open already searched, so the field shows the words and a line above the list says "Showing results for 'flour'", with Clear. When nothing matches it also offers Search everywhere, and the list doesn't say it a second time.
- This page or Everywhere is remembered for each screen. The open panel doesn't follow.
- A record, a form or a settings page without a list isn't filtered, and passes the text on.
- A link with its own search or filter wins over text brought along.
- It is kept in this tab for this visit, for this person in this workspace. Signing out or switching workspace forgets it. It is never put in an address, and commands are never kept.

**Decided while building:** words typed in Everywhere stay there. Typing "cont" to open Contacts must not filter Contacts by "cont". The settings menu neither takes text nor passes it on, because it isn't a list of records.

## What keeps its own field

A search inside a part of a page is a field, not the page's search: pickers in dialogs, sheets and popovers, search inside one chat, the message search with its filters, the people picker in a form, and the sidebar's and workspace switcher's own filter. When a page has two lists, the first has the app's field and the second keeps its own.

## Phone apps

Read on 23 December 2026, not changed. Neither app has a search of its own. `whity-mobile` has a search box inside a plugin's list, at the top; `whity-app` has none. The bar belongs in `whity-mobile`'s shell, and `whity-app` gets it from there: about three days with tests, plus half a day to move the lists' box down. The server's search is ready for both.

## Checked, and not checked

Checked in Chrome at phone and computer size, with both kinds of keyboard imitated. **Not checked on a real iPhone or Android phone**; that comes before the release.
