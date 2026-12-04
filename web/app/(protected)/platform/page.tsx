'use client';

import { useEffect } from 'react';
import { useRouter } from 'next/navigation';

/** Operations › Platform opens on its vendors. */
export default function PlatformIndexPage() {
  const router = useRouter();
  useEffect(() => router.replace('/platform/vendors'), [router]);
  return <div className="h-40 animate-pulse rounded-lg bg-muted" aria-busy="true" />;
}
