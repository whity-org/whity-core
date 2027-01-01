/** Draws the plan of a picture (WHIT-2180), and covers more of it where a person asks. */
import { planPicture, type MayShow, type PicturePlan, type Planned } from './picture-plan';

/** As the server takes it. */
export const MAX_PICTURE_MB = 5;
const MAX_BYTES = MAX_PICTURE_MB * 1024 * 1024;
const MAX_PIXELS = 16_000_000;
const COVER_STRENGTH = 0.55;

/** A cover a person added, in the page's own pixels. */
export interface Cover {
  x: number;
  y: number;
  w: number;
  h: number;
}

export interface Drawing {
  canvas: HTMLCanvasElement;
  width: number;
  height: number;
}

function outline(pen: CanvasRenderingContext2D, { x, y, w, h }: Cover, radius: number[]): void {
  pen.beginPath();
  const most = Math.min(w, h) / 2;
  if (radius.some((r) => r > 0) && typeof pen.roundRect === 'function') pen.roundRect(x, y, w, h, radius.map((r) => Math.min(r, most)));
  else pen.rect(x, y, w, h);
}

function draw(pen: CanvasRenderingContext2D, item: Planned, plan: PicturePlan, scale: number): void {
  pen.globalAlpha = item.alpha;
  switch (item.kind) {
    case 'box': {
      if (item.fill !== null) {
        pen.fillStyle = item.fill;
        outline(pen, item, item.radius);
        pen.fill();
      }
      const [top, right, bottom, left] = item.borders;
      if (!top || !right || !bottom || !left) return;
      if ([right, bottom, left].every((side) => side.width === top.width && side.colour === top.colour)) {
        if (top.width === 0) return;
        const half = top.width / 2;
        pen.strokeStyle = top.colour;
        pen.lineWidth = top.width;
        outline(pen, { x: item.x + half, y: item.y + half, w: Math.max(0, item.w - top.width), h: Math.max(0, item.h - top.width) }, item.radius);
        pen.stroke();
        return;
      }
      const sides: [typeof top, number, number, number, number][] = [
        [top, item.x, item.y, item.w, top.width],
        [right, item.x + item.w - right.width, item.y, right.width, item.h],
        [bottom, item.x, item.y + item.h - bottom.width, item.w, bottom.width],
        [left, item.x, item.y, left.width, item.h],
      ];
      for (const [side, x, y, w, h] of sides) {
        if (side.width === 0) continue;
        pen.fillStyle = side.colour;
        pen.fillRect(x, y, w, h);
      }
      return;
    }
    case 'cover':
      pen.globalAlpha = COVER_STRENGTH;
      pen.fillStyle = plan.cover;
      outline(pen, item, [3, 3, 3, 3]);
      pen.fill();
      return;
    case 'words': {
      pen.font = item.font;
      pen.fillStyle = item.colour;
      pen.direction = item.rtl ? 'rtl' : 'ltr';
      pen.textAlign = 'left';
      pen.textBaseline = 'alphabetic';
      if ('letterSpacing' in pen) pen.letterSpacing = item.spacing === 'normal' ? '0px' : item.spacing;
      const size = pen.measureText(item.text);
      const up = size.fontBoundingBoxAscent;
      const down = size.fontBoundingBoxDescent;
      const line = item.y + (item.h - up - down) / 2 + up;
      pen.fillText(item.text, item.x, line);
      if (item.underline) pen.fillRect(item.x, line + 2, item.w, 1);
      return;
    }
    case 'icon':
      pen.strokeStyle = item.colour;
      pen.lineWidth = item.stroke;
      pen.lineCap = 'round';
      pen.lineJoin = 'round';
      for (const { d, at } of item.paths) {
        const [a = 1, b = 0, c = 0, e = 1, x = 0, y = 0] = at;
        pen.save();
        pen.setTransform(scale * a, scale * b, scale * c, scale * e, scale * x, scale * y);
        pen.stroke(new Path2D(d));
        pen.restore();
      }
      return;
    case 'logo': {
      const image = [...document.images].find((each) => each.src === item.src && each.complete && each.naturalWidth > 0);
      if (image === undefined) return;
      const fit = Math.min(item.w / image.naturalWidth, item.h / image.naturalHeight);
      const w = image.naturalWidth * fit;
      const h = image.naturalHeight * fit;
      pen.drawImage(image, item.x + (item.w - w) / 2, item.y + (item.h - h) / 2, w, h);
    }
  }
}

/** The page as it is now, with everything that is somebody's own already covered. Null where a browser can't. */
export function drawPage(may: MayShow): Drawing | null {
  try {
    const plan = planPicture(may);
    const scale = Math.min(window.devicePixelRatio || 1, 2, Math.sqrt(MAX_PIXELS / (plan.width * plan.height)));
    const canvas = document.createElement('canvas');
    canvas.width = Math.floor(plan.width * scale);
    canvas.height = Math.floor(plan.height * scale);
    const pen = canvas.getContext('2d');
    if (pen === null || canvas.width === 0 || canvas.height === 0) return null;
    pen.scale(scale, scale);
    pen.fillStyle = plan.background;
    pen.fillRect(0, 0, plan.width, plan.height);
    for (const item of plan.items) {
      pen.save();
      pen.beginPath();
      pen.rect(item.clip.x, item.clip.y, item.clip.w, item.clip.h);
      pen.clip();
      draw(pen, item, plan, scale);
      pen.restore();
    }
    return { canvas, width: plan.width, height: plan.height };
  } catch {
    return null;
  }
}

const asFile = (canvas: HTMLCanvasElement, type: string): Promise<Blob | null> => new Promise((resolve) => canvas.toBlob(resolve, type, 0.85));

/** The file that is sent. What a person covered is painted over here, so it is not in the file at all. */
export async function pictureFile({ canvas, width, height }: Drawing, covers: readonly Cover[]): Promise<Blob | null> {
  try {
    const copy = document.createElement('canvas');
    copy.width = canvas.width;
    copy.height = canvas.height;
    const pen = copy.getContext('2d');
    if (pen === null) return null;
    pen.drawImage(canvas, 0, 0);
    pen.scale(canvas.width / width, canvas.height / height);
    pen.fillStyle = 'black';
    pen.fillStyle = getComputedStyle(document.body).color;
    for (const cover of covers) pen.fillRect(cover.x, cover.y, cover.w, cover.h);
    const png = await asFile(copy, 'image/png');
    if (png !== null && png.size <= MAX_BYTES) return png;
    const jpeg = await asFile(copy, 'image/jpeg');
    return jpeg !== null && jpeg.size <= MAX_BYTES ? jpeg : null;
  } catch {
    return null;
  }
}

/** Why a person's own picture can't go along, before it is sent. */
export function ownPictureProblem(file: File): 'type' | 'size' | null {
  if (!['image/png', 'image/jpeg'].includes(file.type)) return 'type';
  return file.size > MAX_BYTES ? 'size' : null;
}
