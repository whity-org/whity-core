# Ask about several applications

A clickable card for WHIT-2173, approved by the owner on 29 December 2026. Open `index.html` in a browser.

- The row above the screen changes the screen, the language, light or dark, and computer or phone. It is not part of the design.
- The address can open one state: `index.html#view=check&lang=ar&theme=dark&device=phone`. Add `bare=1` to hide the row and `n=3` for how many are chosen.
- Screens: the list, then three steps (choose the applications, choose the reviewers, check and send), the page after, and the one email.
- The first press opens the choosing step: everything that can be sent has a blue border and an empty box, and a sentence says what a press does. Nothing is chosen beforehand.
- It uses the easy review pages' own sizes and parts (`web/components/guided-review/parts.tsx`). People and applications are samples. The Arabic is working copy for a native speaker's review.
