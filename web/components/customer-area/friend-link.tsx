'use client';

/**
 * A friend opened a customer's link, `/@handle/r/CODE` (WHIT-1551). The code is
 * kept for this workspace, the open is counted, and the friend lands on the
 * area's front door, where signing in and joining send the code along.
 *
 * It runs beside the frame rather than as the page, because someone signed out
 * sees the door, not the page. Whatever the server thinks of the code, the
 * friend sees the same thing: nobody learns which codes exist.
 */

import { useEffect } from 'react';
import { usePathname, useRouter } from 'next/navigation';
import { api } from '@/lib/api/client';
import { areaHref } from '@/lib/customer-area';
import { rememberFriendCode } from '@/lib/loyalty/friend-code';

/** The code in a friend's link, or null for any other address. */
export function codeInPath(pathname: string | null, handle: string): string | null {
  if (!pathname) return null;
  const match = /^\/(?:@|w\/)([^/]+)\/r\/([^/]+)\/?$/.exec(pathname);
  if (!match || match[1]?.toLowerCase() !== handle.toLowerCase()) return null;
  try {
    return decodeURIComponent(match[2] ?? '');
  } catch {
    return null;
  }
}

export function FriendLink({ handle }: { handle: string }) {
  const pathname = usePathname();
  const router = useRouter();
  const raw = codeInPath(pathname, handle);

  useEffect(() => {
    if (raw === null) return;
    const code = rememberFriendCode(handle, raw);
    if (code !== null) {
      // Counted when the code is good; the answer is the same either way.
      void api.POST('/api/v1/customer-area/{handle}/referral/open', { params: { path: { handle } }, body: { code } }).catch(() => undefined);
    }
    router.replace(areaHref(handle));
  }, [raw, handle, router]);

  return null;
}
