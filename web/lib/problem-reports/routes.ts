/**
 * The route of a page, such as `/sales/orders/[id]`, for a problem report
 * (WHIT-2180). Read from the list of routes, never made from the address, so
 * an id, a code or a handle has no way into it. It holds the whole list:
 * import it when it is needed, not with every page.
 */
import manifest from '@/routes.json';
import { compile, literalFirst, type ManifestRoute } from '@/lib/routes/hidden';

const PAGES = (manifest.routes as (ManifestRoute & { kind: string })[])
  .filter((route) => route.kind === 'page')
  .map(compile)
  .sort(literalFirst);

export function routePattern(pathname: string): string | null {
  // As proxy.ts serves the addresses people share.
  const path = pathname.replace(/^\/(?:@|%40)([^/]+)\/sell\/?$/, '/sell/$1').replace(/^\/(?:@|%40)/, '/w/');
  const route = PAGES.find(({ re }) => re.test(path));
  return route === undefined ? null : route.path.replace(/:([A-Za-z]+)[*?]*/g, '[$1]');
}
