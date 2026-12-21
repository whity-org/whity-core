/**
 * One form response's own page, `/forms/responses/<id>` (WHIT-1708): where the
 * small QR on a printout points. Whoever scans it signs in and comes back.
 */
export function isResponsePath(path: string | null | undefined): path is string {
  return typeof path === 'string' && /^\/forms\/responses\/[1-9]\d{0,18}$/.test(path);
}
