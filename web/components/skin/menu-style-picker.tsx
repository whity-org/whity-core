'use client';

/**
 * Settings › Branding › Menu (WHIT-2332, SK.4): where the menu stands. Whoever
 * runs the installation chooses for everybody, and says whether workspaces may
 * choose their own. A workspace that may not sees who decides, and no choices.
 */
import { IconCheck } from '@tabler/icons-react';
import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@whity/ui/card';
import { Switch } from '@whity/ui/switch';
import { cn } from '@whity/ui/utils';
import { useTranslation } from '@whity/features/i18n';
import type { MenuStyle } from '@/lib/menu-style';

export interface MenuChoice {
  allowed: boolean;
  /** Chosen here; '' is none. */
  current: string;
  installation: string;
  /** What a workspace with no choice of its own gets. */
  everywhere: string;
  styles: string[];
}

export function MenuStylePicker({
  menu,
  scope,
  canWrite,
  busy,
  onUse,
  onAllow,
}: {
  menu: MenuChoice;
  scope: 'tenant' | 'global';
  canWrite: boolean;
  busy: boolean;
  onUse: (style: string) => void;
  onAllow: (allowed: boolean) => void;
}) {
  const t = useTranslation('admin');
  const everywhere: MenuStyle = menu.everywhere === 'topbar' ? 'topbar' : 'sidebar';
  const names: Record<MenuStyle, string> = {
    sidebar: t('menuStyle.side.title', 'At the side'),
    topbar: t('menuStyle.top.title', 'Across the top'),
  };
  const decided = !menu.allowed && scope === 'tenant';

  const choices: { id: string; name: string; body: string; drawn: MenuStyle }[] = [
    scope === 'global'
      ? { id: '', name: t('menuStyle.usual.title', 'The usual menu'), body: t('menuStyle.usual.body', 'Your skin decides. Without a skin, the menu is at the side.'), drawn: everywhere }
      : { id: '', name: t('menuStyle.same.title', 'The same as everywhere'), body: names[everywhere], drawn: everywhere },
    { id: 'sidebar', name: names.sidebar, body: t('menuStyle.side.body', 'Every page in a list beside your work. It folds to icons.'), drawn: 'sidebar' },
    { id: 'topbar', name: names.topbar, body: t('menuStyle.top.body', 'Your work gets the full width. Other pages open from menus in the bar.'), drawn: 'topbar' },
  ];

  return (
    <Card data-testid="menu-style-picker" className="mb-6">
      <CardHeader>
        <CardTitle>{t('menuStyle.title', 'Menu')}</CardTitle>
        <CardDescription>
          {decided
            ? t('menuStyle.decided', 'The people who run this installation choose the menu for every workspace. Ask them if you want a different one.')
            : scope === 'global'
              ? t('menuStyle.description.platform', 'Where the menu stands on a computer, for every workspace. On a phone it stays at the bottom.')
              : t('menuStyle.description', 'Where the menu stands on a computer, for everyone in this workspace. On a phone it stays at the bottom.')}
        </CardDescription>
      </CardHeader>
      <CardContent className="grid gap-4">
        {decided ? (
          <p className="text-sm">
            {everywhere === 'topbar'
              ? t('menuStyle.now.top', 'Now: across the top.')
              : t('menuStyle.now.side', 'Now: at the side.')}
          </p>
        ) : (
          <ul className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
            {choices.map((choice) => (
              <li key={choice.id} data-menu-style={choice.id} className="flex flex-col gap-3 rounded-card border bg-card p-3">
                <Drawing style={choice.drawn} />
                <div className="grid flex-1 content-start gap-1">
                  <div className="flex items-center justify-between gap-2">
                    <span className="text-sm font-semibold">{choice.name}</span>
                    {choice.id === menu.current && (
                      <Badge variant="success">
                        <IconCheck aria-hidden="true" className="size-3.5" />
                        {t('theme.inUse', 'In use')}
                      </Badge>
                    )}
                  </div>
                  <p className="text-xs text-muted-foreground">{choice.body}</p>
                </div>
                {canWrite && choice.id !== menu.current && (
                  <Button size="sm" variant="outline" className="self-start" disabled={busy} aria-label={`${t('menuStyle.use', 'Use this menu')}: ${choice.name}`} onClick={() => onUse(choice.id)}>
                    {t('menuStyle.use', 'Use this menu')}
                  </Button>
                )}
              </li>
            ))}
          </ul>
        )}
        {scope === 'global' && (
          <div className="flex items-start justify-between gap-4 border-t pt-4">
            <div className="grid gap-1">
              <label htmlFor="menu-style-allow" className="text-sm font-medium">
                {t('menuStyle.allow.label', 'Workspaces may choose their own menu')}
              </label>
              <p id="menu-style-allow-help" className="text-sm text-muted-foreground">
                {t('menuStyle.allow.help', 'Their administrators choose on their own Branding page. If you turn this off, everyone gets the menu above, and each workspace’s choice is kept for later.')}
              </p>
            </div>
            <Switch id="menu-style-allow" aria-describedby="menu-style-allow-help" checked={menu.allowed} disabled={!canWrite || busy} onCheckedChange={onAllow} />
          </div>
        )}
      </CardContent>
    </Card>
  );
}

/** A small drawing of a page with its menu. The words beside it say the same. */
function Drawing({ style }: { style: MenuStyle }) {
  const top = style === 'topbar';
  return (
    <div aria-hidden="true" className={cn('flex h-24 gap-2 overflow-hidden rounded-control border bg-background', top && 'flex-col')}>
      <div className={cn('flex gap-1.5 bg-muted p-2', top ? 'items-center' : 'w-1/4 flex-col')}>
        <span className={cn('rounded-sm bg-primary', top ? 'h-2 w-8' : 'h-2 w-full')} />
        {[0, 1, 2].map((line) => (
          <span key={line} className={cn('h-1.5 rounded-sm bg-border', top ? 'w-6' : 'w-4/5')} />
        ))}
      </div>
      <div className="grid flex-1 content-start gap-1.5 p-2">
        <span className="h-2 w-1/3 rounded-sm bg-border" />
        <span className="h-8 rounded-sm border bg-card" />
      </div>
    </div>
  );
}
