---
"@whity/cli": patch
---

`whity dev` rests between looks at your files, so a slow folder no longer keeps the disk busy. A file added to `plugin/web/public/` arrives while it runs, and a start that fails shows the first error from the log. `whity skin check` leaves out what `plugin/web/.gitignore` names.
