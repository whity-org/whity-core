'use client';

/**
 * The sign-in page as a skin lays it out (WHIT-1722, 50-skins 5.5), and the
 * pages beside it: signing up, a new password, an invitation (WHIT-1739). The form
 * is the caller's and never changes, so a layout can't drop two-step codes,
 * single sign-on or an error. Four layouts, one component:
 *
 *   - split: artwork beside the form.
 *   - cover: artwork over the whole page, the form on a card.
 *   - centred: the form alone on a card.
 *   - letterhead: no card; the name between rules, as on formal paper.
 *
 * A product's build may fill the panel itself with the `sign-in.aside` slot.
 */
import { useState } from 'react';
import { IconQrcode } from '@tabler/icons-react';
import type { SkinPayload } from '@whity/plugin-sdk/skin';
import { Button } from '@whity/ui/button';
import { BuiltOnWhity } from '@whity/ui/built-on-whity';
import { LanguageSwitcher, useLanguageCode, useTranslation } from '@whity/features/i18n';
import { OperatorCreditLine } from '@/components/operator-credit';
import { VerifyDocumentDialog } from '@/components/verify-document-dialog';
import { useBranding } from '@/lib/branding-context';
import { inLanguage } from '@/lib/skin';
import { SkinSlot, useSkinSlot } from '@/lib/plugin-web-extensions';
import { SkinBrand } from './skin-brand';

export function SkinSignIn({
  title,
  subtitle,
  icon,
  verify = false,
  skin,
  children,
}: {
  title: React.ReactNode;
  subtitle?: React.ReactNode;
  /** A round state icon above the title, for an outcome. */
  icon?: React.ReactNode;
  /** The way in to "Verify a document": on sign-in only. */
  verify?: boolean;
  skin: SkinPayload;
  children: React.ReactNode;
}) {
  const branding = useBranding();
  const language = useLanguageCode();
  const t = useTranslation('auth');
  const [verifyOpen, setVerifyOpen] = useState(false);
  const { layout, artwork } = skin.signIn;
  const headline = inLanguage(skin.signIn.headline, language);
  const message = inLanguage(skin.signIn.message, language);
  const slot = useSkinSlot('sign-in.aside');
  const wide = layout === 'split' || layout === 'cover';

  const panel = wide && (
    <aside data-slot="skin-sign-in-panel">
      {slot ? (
        <SkinSlot name="sign-in.aside" />
      ) : (
        <>
          {artwork && <img src={artwork.light} alt="" data-slot="skin-sign-in-art" className={artwork.dark ? 'dark:hidden' : undefined} />}
          {artwork?.dark && <img src={artwork.dark} alt="" data-slot="skin-sign-in-art" className="hidden dark:block" />}
        </>
      )}
      <div data-slot="skin-sign-in-words">
        {headline && <p data-slot="skin-sign-in-headline" className="font-heading font-semibold text-balance">{headline}</p>}
        {message && <p data-slot="skin-sign-in-message" className="text-lg text-pretty">{message}</p>}
      </div>
    </aside>
  );

  return (
    <div data-slot="skin-sign-in" data-layout={layout} className="min-h-screen bg-background">
      <div data-slot="skin-sign-in-language">
        <LanguageSwitcher
          variant="dropdown"
          className="h-10 cursor-pointer rounded-control border border-input bg-card px-2.5 text-sm text-foreground outline-none focus-visible:border-ring focus-visible:ring-2 focus-visible:ring-ring/30"
        />
      </div>
      {panel}
      <main data-slot="skin-sign-in-form">
        <div className="w-full max-w-sm space-y-6">
          <div data-slot="skin-sign-in-brand">
            <SkinBrand className="block text-3xl" />
          </div>
          {icon}
          <div className="space-y-1">
            <h1 className="text-2xl font-semibold text-heading">{title}</h1>
            {subtitle ? <p className="text-muted-foreground">{subtitle}</p> : null}
          </div>
          {children}
          {verify && (
            <p className="text-center">
              <Button type="button" variant="link" data-testid="verify-document-open" onClick={() => setVerifyOpen(true)}>
                <IconQrcode aria-hidden />
                {t('login.panel.verify', 'Verify a document')}
              </Button>
            </p>
          )}
          {branding.builtOnWhity && (
            <footer className="flex flex-wrap items-center justify-center gap-x-4 gap-y-2">
              <BuiltOnWhity label={t('join.builtOn', 'Built on Whity')} />
              <OperatorCreditLine credit={branding.credit} />
            </footer>
          )}
        </div>
      </main>
      {verify && <VerifyDocumentDialog open={verifyOpen} onOpenChange={setVerifyOpen} siteName={branding.siteName} />}
    </div>
  );
}
