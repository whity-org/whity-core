import { forwardFeed, isFeedSubpath } from '@/lib/forward-feed';

/** `/odata/v1/...`, the data feed, forwarded to the backend (WHIT-1470); the rules are in `forwardFeed`. */
type Context = { params: Promise<{ path?: string[] }> };

export async function GET(request: Request, { params }: Context): Promise<Response> {
  const { path = [] } = await params;
  let segments: string[];
  try {
    segments = path.map(segment => decodeURIComponent(segment));
  } catch {
    return new Response('Bad Request', { status: 400 });
  }
  if (!isFeedSubpath(segments)) return new Response(null, { status: 404 });
  const tail = segments.length === 0 ? '/' : `/${segments.join('/')}`;
  return forwardFeed(request, `/odata/v1${tail}`);
}
