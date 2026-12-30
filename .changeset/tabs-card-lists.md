---
"@whity/ui": minor
"@whity/features": patch
---

`TabsList` no longer has `variant="line"`: it looked the same as the default, so leave the variant out. Inside a `TabsCard`, a `DataTable` keeps its search, notes and pages away from the card's edge, and `KpiStrip` drops its frames.
