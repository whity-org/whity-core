'use client';

/**
 * What somebody is told of in one private chat (WHIT-1746, design section 51
 * §9). Only choices that differ are offered: in a chat one to one and in a
 * group with announcements only, "as usual" already is every message.
 */

import { Button } from '@whity/ui/button';
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuLabel,
  DropdownMenuRadioGroup,
  DropdownMenuRadioItem,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from '@whity/ui/dropdown-menu';
import { Icon } from '@whity/ui/icon';
import { useTranslation } from '@whity/features/i18n';
import type { NotifyLevel, PrivateDetail } from './private-chat-api';

export function NotifyMenu({ chat, onChoose }: { chat: PrivateDetail; onChoose: (level: NotifyLevel) => void }) {
  const t = useTranslation('chat');
  const nothing: [NotifyLevel, string] = ['nothing', t('private.notify.nothing', 'Nothing')];
  const staff = chat.my_role !== 'person';
  let choices: [NotifyLevel, string][];
  let value: NotifyLevel = chat.notify;
  if (chat.type === 'direct') {
    choices = [['usual', t('private.notify.all', 'Every message')], nothing];
    if (value === 'all') value = 'usual';
  } else if (!chat.settings.everyone_writes) {
    choices = [[staff ? 'all' : 'usual', t('private.notify.announcements', 'Every announcement')], nothing];
    // The staff are told of no announcement unless they ask to be.
    if (value !== 'nothing') value = staff ? (value === 'all' ? 'all' : 'nothing') : 'usual';
  } else {
    choices = [
      ['usual', staff ? t('private.notify.summary', 'One summary a day, at 18:00') : t('private.notify.staffNow', 'What the staff write; the rest once a day, at 18:00')],
      ['all', t('private.notify.all', 'Every message')],
      nothing,
    ];
  }

  return (
    <DropdownMenu>
      <DropdownMenuTrigger asChild>
        <Button variant="ghost" size="icon" className="max-sm:size-12" aria-label={t('private.notify.title', 'Notifications')}>
          <Icon name="notification" size={18} className={value === 'nothing' ? 'opacity-50' : undefined} />
        </Button>
      </DropdownMenuTrigger>
      <DropdownMenuContent align="end" className="w-72">
        <DropdownMenuLabel>{t('private.notify.title', 'Notifications')}</DropdownMenuLabel>
        <DropdownMenuRadioGroup value={value} onValueChange={(next) => onChoose(next as NotifyLevel)}>
          {choices.map(([level, words]) => (
            <DropdownMenuRadioItem key={level} value={level} className="max-sm:min-h-12">
              {words}
            </DropdownMenuRadioItem>
          ))}
        </DropdownMenuRadioGroup>
        <DropdownMenuSeparator />
        <p className="px-2 py-1.5 text-[13px] text-muted-foreground">
          {t('private.notify.hint', 'Only for you, and only for this chat. A notification never shows what was written.')}
        </p>
      </DropdownMenuContent>
    </DropdownMenu>
  );
}
