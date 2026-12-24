'use client';

import { useEffect, useRef } from 'react';
import type { WebExtensionSlotProps } from '@whity/plugin-sdk/web';

const GOALS = [2, 1, 4, 3, 5];

/** The club's own welcome: HTML follows the skin by itself, the canvas reads it from `skin`. */
export function NextMatch({ skin, language, direction }: WebExtensionSlotProps) {
  const canvas = useRef<HTMLCanvasElement>(null);
  useEffect(() => {
    const ctx = canvas.current?.getContext('2d');
    if (!ctx) return;
    ctx.clearRect(0, 0, 440, 200);
    GOALS.forEach((goals, i) => {
      const x = direction === 'rtl' ? 440 - 80 - i * 88 : i * 88;
      ctx.fillStyle = i === GOALS.length - 1 ? skin.colour('brand') : skin.colour('background');
      ctx.fillRect(x, 200 - goals * 36, 72, goals * 36);
      ctx.fillStyle = i === GOALS.length - 1 ? skin.labelOn(skin.colour('brand')) : skin.colour('foreground');
      ctx.font = `600 24px ${skin.fonts.body}`;
      ctx.fillText(String(goals), x + 28, 200 - goals * 36 + 28);
    });
  }, [skin, direction]);
  const ar = language === 'ar';
  return (
    <section className="flex flex-wrap items-end justify-between gap-6 bg-foreground p-6 text-background sm:p-8">
      <div>
        <p className="text-base font-medium">{ar ? 'المباراة القادمة · السبت 10:00' : 'Next match · Saturday 10:00'}</p>
        <h2 className="text-5xl leading-none text-inherit! sm:text-6xl">{ar ? 'كوميت ضد هاربر' : 'Comet v Harbour'}</h2>
      </div>
      <figure>
        <canvas ref={canvas} width={440} height={200} className="h-auto w-full max-w-60" />
        <figcaption className="mt-1 text-sm">{ar ? 'أهداف آخر خمس مباريات' : 'Goals, last five matches'}</figcaption>
      </figure>
    </section>
  );
}
