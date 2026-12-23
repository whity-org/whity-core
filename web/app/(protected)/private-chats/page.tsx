'use client';

/** /private-chats — a private person's chats with the staff who look after them (WHIT-1745). `?c=` opens one. */

import { Suspense } from 'react';
import { useRouter, useSearchParams } from 'next/navigation';
import { SESSION_BASE } from '@/components/private-chats/private-chat-api';
import { PrivateChatsHome } from '@/components/private-chats/private-chats-home';

function Screen() {
  const router = useRouter();
  const selected = Number(useSearchParams().get('c') ?? '') || null;
  return (
    <PrivateChatsHome
      base={SESSION_BASE}
      selected={selected}
      onSelect={(id) => router.push(id === null ? '/private-chats' : `/private-chats?c=${id}`, { scroll: false })}
      className="h-[calc(100dvh-8.5rem)] min-h-[32rem] max-sm:h-[calc(100dvh-10.25rem-env(safe-area-inset-bottom))] max-sm:min-h-0"
    />
  );
}

export default function PrivateChatsPage() {
  return (
    <Suspense fallback={null}>
      <Screen />
    </Suspense>
  );
}
