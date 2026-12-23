'use client';

/**
 * The splash as people will see it: the same card, on a computer or a phone,
 * light or dark, shrunk to the room there is. Nothing in it can be pressed.
 */
import { useEffect, useRef, useState } from 'react';
import { SplashCard, type SplashCardProps } from '@/components/splash/splash-card';
import { ViewToggle } from '@whity/ui/view-toggle';
import { PreviewLanguage } from './preview-language';
import { useTranslation } from '@whity/features/i18n';

const SCREENS = { computer: { width: 1280, height: 800 }, phone: { width: 390, height: 844 } } as const;
/** A whole phone, not a tall one filling the column. */
const PHONE_WIDTH = 300;

export function SplashPreview({ language, dark: startDark, startOn = 'computer', ...card }: Omit<SplashCardProps, 'easy' | 'pictureRoom'> & { language: 'en' | 'ar'; dark: boolean; startOn?: keyof typeof SCREENS }) {
  const t = useTranslation('admin');
  const [device, setDevice] = useState<keyof typeof SCREENS>(startOn);
  const [theme, setTheme] = useState<'light' | 'dark'>(startDark ? 'dark' : 'light');
  const room = useRef<HTMLDivElement>(null);
  const [width, setWidth] = useState(0);
  useEffect(() => {
    const box = room.current;
    if (!box) return;
    const measure = () => setWidth(box.clientWidth);
    measure();
    if (typeof ResizeObserver === 'undefined') return;
    const observer = new ResizeObserver(measure);
    observer.observe(box);
    return () => observer.disconnect();
  }, []);
  const screen = SCREENS[device];
  const scale = Math.min(width, device === 'phone' ? PHONE_WIDTH : width) / screen.width;

  return (
    <div className="grid gap-3">
      <div className="flex flex-wrap gap-2">
        <ViewToggle
          showLabels
          label={t('splashes.preview.device', 'Preview on')}
          value={device}
          onChange={setDevice}
          options={[
            { value: 'computer', label: t('splashes.preview.computer', 'Computer') },
            { value: 'phone', label: t('splashes.preview.phone', 'Phone') },
          ]}
        />
        <ViewToggle
          showLabels
          label={t('splashes.preview.theme', 'Preview in')}
          value={theme}
          onChange={setTheme}
          options={[
            { value: 'light', label: t('splashes.preview.light', 'Light') },
            { value: 'dark', label: t('splashes.preview.dark', 'Dark') },
          ]}
        />
      </div>
      <div ref={room}>
        <div
          dir="ltr"
          className="relative mx-auto overflow-hidden rounded-card border border-border"
          style={{ width: screen.width * scale, height: screen.height * scale }}
          data-testid="splash-preview"
        >
          <div
            inert
            className={`${theme} absolute top-0 left-0 origin-top-left bg-background text-foreground`}
            style={{ width: screen.width, height: screen.height, transform: `scale(${scale})` }}
          >
            <div className="absolute inset-0 bg-overlay" />
            <PreviewLanguage language={language}>
              <div dir={language === 'ar' ? 'rtl' : 'ltr'} lang={language} className="@container-size absolute inset-0 overflow-hidden">
                <SplashCard {...card} pictureRoom />
              </div>
            </PreviewLanguage>
          </div>
        </div>
      </div>
    </div>
  );
}
