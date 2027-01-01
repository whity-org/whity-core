'use client';

/**
 * "Hide more" (WHIT-2180): a person covers more of the picture, by dragging or
 * with the keyboard. The covers are painted into the file before it is sent,
 * so what is under them is not in it.
 */

import { useEffect, useRef, useState, type KeyboardEvent, type PointerEvent } from 'react';
import { Button } from '@whity/ui/button';
import { Icon } from '@whity/ui/icon';
import { cn } from '@/lib/utils';
import { useTranslation } from '@whity/features/i18n';
import type { Cover, Drawing } from '@/lib/problem-reports/picture';

const STEP = 8;
const LEAST = 8;

const between = (value: number, least: number, most: number) => Math.min(Math.max(value, least), Math.max(least, most));

/** Kept on the picture. */
function inside(cover: Cover, { width, height }: Drawing): Cover {
  const w = between(cover.w, LEAST, width);
  const h = between(cover.h, LEAST, height);
  return { w, h, x: between(cover.x, 0, width - w), y: between(cover.y, 0, height - h) };
}

export function PictureCovers({ drawing, covers: before, footer, onDone }: { drawing: Drawing; covers: Cover[]; footer: string; onDone: (covers: Cover[]) => void }) {
  const t = useTranslation('common');
  const frame = useRef<HTMLDivElement>(null);
  const shown = useRef<HTMLCanvasElement>(null);
  const drag = useRef<{ index: number; x: number; y: number; from: Cover | null } | null>(null);
  const [covers, setCovers] = useState(before);
  const [past, setPast] = useState<Cover[][]>([]);
  const [said, setSaid] = useState('');
  const [selected, setSelected] = useState(-1);

  useEffect(() => {
    const canvas = shown.current;
    if (canvas === null) return;
    canvas.width = drawing.canvas.width;
    canvas.height = drawing.canvas.height;
    canvas.getContext('2d')?.drawImage(drawing.canvas, 0, 0);
  }, [drawing]);

  const change = (next: Cover[]) => {
    setPast((all) => [...all, covers]);
    setCovers(next);
  };
  const focusCover = (index: number) => requestAnimationFrame(() => (frame.current?.querySelector<HTMLElement>(`[data-cover-number="${index}"]`) ?? frame.current)?.focus());

  const add = () => {
    const w = drawing.width * 0.4;
    const h = Math.max(32, drawing.height * 0.06);
    change([...covers, { x: (drawing.width - w) / 2, y: (drawing.height - h) / 2, w, h }]);
    focusCover(covers.length);
  };

  const undo = () => {
    const last = past.at(-1);
    if (last === undefined) return;
    setPast(past.slice(0, -1));
    setCovers(last);
    setSaid(t('reportProblem.hide.undone', 'Undone.'));
  };

  const at = (event: PointerEvent) => {
    const box = frame.current!.getBoundingClientRect();
    return { x: ((event.clientX - box.left) / box.width) * drawing.width, y: ((event.clientY - box.top) / box.height) * drawing.height };
  };

  const down = (event: PointerEvent<HTMLDivElement>) => {
    if (event.button !== 0) return;
    const { x, y } = at(event);
    const index = Number((event.target as HTMLElement).dataset.coverNumber ?? -1);
    event.currentTarget.setPointerCapture?.(event.pointerId);
    if (index >= 0) {
      drag.current = { index, x, y, from: covers[index] ?? null };
      change(covers);
      (event.target as HTMLElement).focus();
    } else {
      drag.current = { index: covers.length, x, y, from: null };
      change([...covers, { x, y, w: 0, h: 0 }]);
    }
    event.preventDefault();
  };
  const move = (event: PointerEvent<HTMLDivElement>) => {
    const held = drag.current;
    if (held === null) return;
    const { x, y } = at(event);
    setCovers((all) =>
      all.map((cover, index) => {
        if (index !== held.index) return cover;
        if (held.from !== null) return inside({ ...held.from, x: held.from.x + x - held.x, y: held.from.y + y - held.y }, drawing);
        const left = between(Math.min(x, held.x), 0, drawing.width);
        const top = between(Math.min(y, held.y), 0, drawing.height);
        return { x: left, y: top, w: between(Math.max(x, held.x), 0, drawing.width) - left, h: between(Math.max(y, held.y), 0, drawing.height) - top };
      })
    );
  };
  const up = () => {
    if (drag.current === null) return;
    const { index } = drag.current;
    drag.current = null;
    focusCover(index);
    // A press that was no drag covers nothing.
    setCovers((all) => all.filter((cover) => cover.w >= 5 && cover.h >= 5));
  };

  const key = (event: KeyboardEvent, index: number) => {
    const cover = covers[index];
    if (cover === undefined) return;
    if (event.key === 'Delete' || event.key === 'Backspace') {
      event.preventDefault();
      change(covers.filter((_, each) => each !== index));
      setSaid(t('reportProblem.hide.removed', 'Cover {n} removed.', { n: index + 1 }));
      focusCover(Math.max(0, index - 1));
      return;
    }
    const by = { ArrowLeft: [-STEP, 0], ArrowRight: [STEP, 0], ArrowUp: [0, -STEP], ArrowDown: [0, STEP] }[event.key];
    if (by === undefined) return;
    event.preventDefault();
    const [x = 0, y = 0] = by;
    const next = event.shiftKey ? { ...cover, w: cover.w + x, h: cover.h + y } : { ...cover, x: cover.x + x, y: cover.y + y };
    change(covers.map((each, n) => (n === index ? inside(next, drawing) : each)));
  };

  const percent = (part: number, whole: number) => `${(part / whole) * 100}%`;
  const tall = drawing.height > drawing.width;

  return (
    <>
      <div className="grid min-h-0 flex-1 gap-4 overflow-y-auto px-4 pt-2.5 pb-4 sm:gap-4.5 sm:px-6 sm:pt-3.5 sm:pb-5">
        <p>{t('reportProblem.hide.how', 'Drag over anything you don’t want people to see. What you cover is removed from the picture before it is sent.')}</p>
        <div
          ref={frame}
          dir="ltr"
          role="group"
          tabIndex={-1}
          aria-label={t('reportProblem.picture.alt', 'A picture of the page. Names, answers and typed text are covered.')}
          className={`relative cursor-crosshair touch-none justify-self-center overflow-hidden rounded-control border border-border outline-none select-none ${tall ? 'w-67.5' : 'w-full'}`}
          onPointerDown={down}
          onPointerMove={move}
          onPointerUp={up}
          onPointerCancel={up}
          data-testid="picture-covers"
        >
          <canvas ref={shown} aria-hidden="true" className="pointer-events-none block h-auto w-full" />
          {covers.map((cover, index) => (
            <button
              key={index}
              type="button"
              data-cover-number={index}
              aria-label={t('reportProblem.hide.cover', 'Cover {n}. Arrow keys move it, Shift and arrow keys change its size, Delete removes it.', { n: index + 1 })}
              onKeyDown={(event) => key(event, index)}
              onFocus={() => setSelected(index)}
              className={cn('absolute cursor-move rounded-[3px] bg-foreground outline-offset-2 outline-ring', selected === index ? 'outline-3' : 'outline-none')}
              style={{ left: percent(cover.x, drawing.width), top: percent(cover.y, drawing.height), width: percent(cover.w, drawing.width), height: percent(cover.h, drawing.height) }}
            />
          ))}
        </div>
        <div className="flex flex-wrap items-center gap-3">
          <Button type="button" variant="outline" onClick={add}>
            <Icon name="hide" />
            {t('reportProblem.hide.add', 'Add a cover')}
          </Button>
          <Button type="button" variant="outline" onClick={undo} disabled={past.length === 0}>
            <Icon name="undo" />
            {t('reportProblem.hide.undo', 'Undo')}
          </Button>
        </div>
        <p role="status" className="sr-only">
          {said}
        </p>
      </div>
      <div className={footer}>
        <Button type="button" onClick={() => onDone(covers)}>
          <Icon name="check" />
          {t('reportProblem.hide.done', 'Done')}
        </Button>
      </div>
    </>
  );
}
