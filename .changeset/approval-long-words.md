---
"@whity/ui": patch
---

`ApprovalQueue`, `ActionProposal` and `AgentActivity` break a long link or id inside themselves, so one never widens the card past a phone's screen.
