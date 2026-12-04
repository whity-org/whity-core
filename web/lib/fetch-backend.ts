/**
 * `fetch` to the backend that waits while it restarts (WHIT-1523).
 *
 * A deploy replaces the app container, and for about ten seconds nothing
 * listens on its port. Every request in that time used to fail at once. Here a
 * refused connection is tried again until the backend answers, so a restart is
 * a short wait instead of an error.
 *
 * Only failures to CONNECT are tried again: nothing was sent, so this is safe
 * for a POST too. Anything after that (a reset, an error status) is returned or
 * thrown as it is. The body must be bytes or a string, never a stream.
 *
 * The wait is counted from when the backend was first found down, not per
 * request: in a real outage requests fail quickly again after WAIT_MS instead
 * of each holding a connection that long.
 */
const WAIT_MS = 15_000;
const RETRY_EVERY_MS = 500;

/** The container is stopped, not listening yet, or (its name) not on the network. */
const NOT_CONNECTED = new Set(['ECONNREFUSED', 'ENOTFOUND', 'EAI_AGAIN', 'EHOSTUNREACH']);

let downSince: number | null = null;

export async function fetchBackend(url: string, init: RequestInit, signal?: AbortSignal, waitMs = WAIT_MS): Promise<Response> {
  for (;;) {
    try {
      const response = await fetch(url, init);
      downSince = null;
      return response;
    } catch (error) {
      if (!neverConnected(error)) throw error;
      downSince ??= Date.now();
      if (signal?.aborted || Date.now() - downSince >= waitMs) throw error;
      await new Promise((resolve) => setTimeout(resolve, RETRY_EVERY_MS));
    }
  }
}

/** Node's fetch throws a TypeError whose `cause` is the socket's error, or several (IPv4 and IPv6). */
function neverConnected(error: unknown): boolean {
  const cause = (error as { cause?: { code?: string; errors?: { code?: string }[] } } | null)?.cause;
  if (cause?.errors?.length) return cause.errors.every((e) => NOT_CONNECTED.has(e.code ?? ''));
  return NOT_CONNECTED.has(cause?.code ?? '');
}
