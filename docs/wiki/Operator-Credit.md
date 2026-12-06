# Operator credit

For a partner that runs a Whity installation for someone else. The site keeps
its owner's name, logo and colour; the operator can add one line beside
"Built on Whity" that names who runs it, such as "Enabled by Example Partner".

## Where it shows

Beside "Built on Whity" on the public pages: sign-in and sign-up, the
workspace join page, public form pages, and the customer area. It follows the
badge's rules: where a workspace's plan removes "Built on Whity"
(`brand.remove_badge`), the credit goes with it. Empty by default, so nothing
shows until an operator sets it.

## Setting it

Instance-wide, in the system workspace: Settings › General
(`/admin/settings`), section **Credit**.

- `branding.credit_label`: the words, plain text on one line, up to 60
  characters. No credit while it is empty.
- `branding.credit_url`: an `https://` address the words link to. Empty for
  plain words.

While a setting is empty, the backend uses the environment variable
`WHITY_CREDIT_LABEL` or `WHITY_CREDIT_URL`. From a script, signed in as the
operator: `PATCH /api/v1/settings/global` with
`{"settings": {"branding.credit_label": "Enabled by Example Partner"}}`.

The branding endpoint (`GET /api/v1/branding`) returns it as
`credit: {label, url}`, or `null` for none.

To put the same words in emails, add them to the email footer
(`mail.footer_text`).
