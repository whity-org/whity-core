'use client';

/** /chat — team chat, people and agents together (CH.1). The screen is `ChatScreen`; `?c=` opens a chat. In easy mode one conversation at a time. */

import { Suspense } from 'react';
import { ChatScreen } from '@/components/chat/chat-screen';
import { EasyMessages } from '@/components/easy/easy-messages';
import { EasyOr } from '@/components/easy/easy-parts';

export default function ChatPage() {
  return (
    <EasyOr easy={<EasyMessages />} unless={['p', 'with', 'view', 'show', 't']}>
      <Suspense fallback={null}>
        <ChatScreen />
      </Suspense>
    </EasyOr>
  );
}
