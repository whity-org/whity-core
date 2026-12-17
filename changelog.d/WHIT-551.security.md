- **Values in inline HTML notification emails are now escaped.** When a
  notification has no stored template and uses its own HTML body, values filled
  into that HTML are now HTML-escaped, so they can no longer add markup or
  scripts to the email. The subject and plain-text body are unchanged (WHIT-551).
