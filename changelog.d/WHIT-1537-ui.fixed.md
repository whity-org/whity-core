- **Counts read properly.** "1 draft dated in it is still waiting" in the
  close-the-month checklist, and "1 person" at the top of a chat, instead of
  "1 drafts" and "1 people"; the same for cheques and stock moves (WHIT-1537).
- **Plan features have plain names.** The operator's "What each tier includes"
  screen names every core feature in English and Arabic ("AI agents and
  assistants", "Own sign-in provider") instead of "Mcp Access" or "Sso Tenant
  Idp" (WHIT-1537).
- **Billing no longer logs a 404 where nothing is sold.** On a deployment with
  no billing service, the Billing page's state read answers plainly with
  `sells_subscriptions: false` (WHIT-1537).
- **The data feed address answers directly.** It is shown as `…/odata/v1`, not
  `…/odata/v1/`, which redirected (WHIT-1537).
