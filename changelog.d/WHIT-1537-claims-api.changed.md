- **An expense claim line that names no tax has none, through the API too.**
  A claim or petty cash line sent with no `tax_code` or `tax_category` used to
  get 16% split out as reclaimable tax without anyone asking; it now has no
  tax, as on the claim screen. Callers that want the standard rate name it
  (`"tax_category": "standard"`). A workspace with no 0% purchase code is
  asked to name one rather than guessed for (WHIT-1537).
