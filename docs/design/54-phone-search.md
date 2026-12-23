# 54 · Search at the bottom of a phone

**Status: asked for by the owner on 23 December 2026 (WHIT-1813): "on phones make the search at bottom near the fingers for whity and others".** The look waits for his yes, from pictures. It is built once in core's shell, so every product on Whity gets it.

It extends PW.1 (the tab bar), PW.3 (the keyboard), PW.4 (lists) and M.7 (search sits at the bottom on lists). It is for the web app under 640px. Tablets, computers, Ctrl+K, easy mode (EZ.3) and the document editor (E.36, PW.6) stay as they are.

## At rest

- A field, 44px high and the full width, directly above the tab bar. The top bar keeps the logo and the workspace switcher.
- It slides away after 24px of scrolling down. It comes back after 12px of scrolling up, at the top, at the end of the page, on another page, and when a keyboard or a screen reader reaches it. Its room goes to the page while it is away.
- **It never shares its place.** On a page with a bar or button of its own at the bottom, search is a labelled button in the tab bar, between Chat and More. Such a page is marked `data-phone-dock` (or `data-fills-phone`, like Chat). Core marks lists, the save bar, the calendar's button, settings search, the proposal total and private chats; a plugin marks its own.
- It is gone while the page's own keyboard is open, while a form is filled in, in focus mode and in print.

## Open

- The field sits on the keyboard, the results stand above it and grow upwards, the best one nearest to the field. A screen reader still reads field, then best result first.
- Android makes the page smaller for the keyboard. An iPhone lays the keyboard over the page, so the place comes from `visualViewport`. The field takes the focus inside the tap itself, or an iPhone would not open its keyboard.
- Back, a swipe down, Close, or a tap outside closes it, at the same place on the page. Back from a result returns to the page searched from, not to search.
- On its side, a phone wider than 640px has the tablet's top bar, as today.

## Lists

One field, never two. While somebody searches a list, a choice stands over the field: **In this list** or **Everywhere**. The words move with the choice, both ways. Every core table with a phone bar has it.

**Next, not built:** contacts, inventory, deals, leads, services and vendors keep their own search field at the top of the page. Each should move to the same bar. About a day, mostly checking each page.

## Phone apps

Read on 23 December 2026, not changed. Neither app has a search of its own. `whity-mobile` has a search box inside a plugin's list, at the top; `whity-app` has none. The bar belongs in `whity-mobile`'s shell, and `whity-app` gets it from there: about three days with tests, plus half a day to move the lists' box down. The server's search is ready for both.

## Checked, and not checked

Checked in Chrome at phone size, with both kinds of keyboard imitated. **Not checked on a real iPhone or Android phone**; that comes before the release.
