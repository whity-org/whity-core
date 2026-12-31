'use client';

/**
 * Settings › Branding › Skin (WHIT-1739): choose one of the skins the plugins
 * ship, for the installation or for one workspace, through the `branding_skin`
 * setting. Shown only where a plugin ships one.
 */
import { IconCheck } from '@tabler/icons-react';
import { Alert, AlertDescription, AlertTitle } from '@whity/ui/alert';
import { Badge } from '@whity/ui/badge';
import { Button } from '@whity/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@whity/ui/card';
import { useLanguageCode, useTranslation } from '@whity/features/i18n';

export interface SkinList {
  current: string;
  installation: string;
  items: { id: string; name: Record<string, string>; description?: Record<string, string> | null; preview: object }[];
  /** Skins that are left out, and why. Only the installation gets them. */
  problems?: { plugin: string; skin: string; problem: string }[];
}

export function SkinPicker({
  skins,
  scope,
  canWrite,
  busy,
  onUse,
  preview,
}: {
  skins: SkinList;
  scope: 'tenant' | 'global';
  canWrite: boolean;
  busy: boolean;
  onUse: (id: string) => void;
  /** The small drawing of a look, the same one the themes use. */
  preview: (item: SkinList['items'][number]) => React.ReactNode;
}) {
  const t = useTranslation('admin');
  const lang = useLanguageCode();
  const text = (value: Record<string, string> | null | undefined) => (lang === 'ar' ? value?.ar : undefined) ?? value?.en ?? '';
  const installed = skins.items.find((item) => item.id === skins.installation);

  // The way back comes first: Whity's own look, or for a workspace the installation's.
  const choices = [
    scope === 'global'
      ? { id: '', name: t('skin.none.title', 'No skin'), body: t('skin.none.body', 'Whity’s own look, with your theme and colour.'), drawing: null }
      : {
          id: '',
          name: t('skin.installation.title', 'The same as everywhere'),
          body: installed
            ? t('skin.installation.body', 'This installation uses {name}.', { name: text(installed.name) })
            : t('skin.installation.none', 'This installation has no skin, so your theme and colour show.'),
          drawing: null,
        },
    ...skins.items.map((item) => ({ id: item.id, name: text(item.name) || item.id, body: text(item.description), drawing: preview(item) })),
  ];

  return (
    <Card data-testid="skin-picker" className="mb-6">
      <CardHeader>
        <CardTitle>{t('skin.title', 'Skin')}</CardTitle>
        <CardDescription>
          {scope === 'global'
            ? t('skin.description.platform', 'A whole brand from one of your plugins, for every workspace: colours, fonts, logo, menu, sign-in page and words.')
            : t('skin.description', 'A whole brand from one of your plugins: colours, fonts, logo and words. The menu stays the installation’s.')}
        </CardDescription>
      </CardHeader>
      <CardContent className="grid gap-4">
        {(skins.problems ?? []).map((item) => (
          <Alert key={`${item.plugin}/${item.skin}`} variant="warning">
            <AlertTitle>{t('skin.leftOut', 'The skin {skin} from {plugin} is left out', { skin: item.skin, plugin: item.plugin })}</AlertTitle>
            <AlertDescription dir="auto">{item.problem}</AlertDescription>
          </Alert>
        ))}
        <ul className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
          {choices.map((choice) => (
            <li key={choice.id} data-skin-id={choice.id} className="flex flex-col gap-3 rounded-card border bg-card p-3">
              {choice.drawing}
              <div className="grid flex-1 content-start gap-1">
                <div className="flex items-center justify-between gap-2">
                  <span className="text-sm font-semibold">{choice.name}</span>
                  {choice.id === skins.current && (
                    <Badge variant="success">
                      <IconCheck aria-hidden="true" className="size-3.5" />
                      {t('theme.inUse', 'In use')}
                    </Badge>
                  )}
                </div>
                {choice.body && <p className="text-xs text-muted-foreground">{choice.body}</p>}
              </div>
              {canWrite && choice.id !== skins.current && (
                <Button size="sm" variant="outline" className="self-start" disabled={busy} aria-label={`${t('skin.use', 'Use this skin')}: ${choice.name}`} onClick={() => onUse(choice.id)}>
                  {t('skin.use', 'Use this skin')}
                </Button>
              )}
            </li>
          ))}
        </ul>
        <p className="text-sm text-muted-foreground">{t('skin.byHand', 'A name, logo, colour or theme you set yourself stays on top of the skin.')}</p>
      </CardContent>
    </Card>
  );
}
