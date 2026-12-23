---
"@whity/ui": minor
---

One search field for a page: `usePageSearch`, `PageSearchNote`, `PageSearchActions` and `PageSearchProvider` hand a list's search to the app's own field; `SearchField` and `DataTable` do it by themselves inside the provider, and `SearchField` takes `inPlace` to stay where it is. `CommandPalette` takes `phone`, `closeLabel`, `scope`, `slashLabel` and `anchor`; `PhoneTabBar` takes `search`; `SearchScope` is new. A bar at the bottom of a page is marked `data-phone-dock`.
