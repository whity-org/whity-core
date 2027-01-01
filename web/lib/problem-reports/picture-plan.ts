/**
 * What a picture of this page will hold, worked out before anything is drawn
 * (WHIT-2180).
 *
 * The page itself is never drawn. This reads where things are and makes a
 * plain list: coloured boxes, Whity's own words, Whity's own icons, and covers.
 * Covered is the rule and readable is the exception: a text goes on the list
 * only when it is exactly one of Whity's own (`ownKey`), or the workspace's own
 * name. For everything else the list holds a rectangle and not one character,
 * so the picture has nothing under it to uncover.
 *
 * Nothing is fetched, and nothing on the page is changed.
 */
import { ownKey, plain } from './own-words';

interface Rect {
  x: number;
  y: number;
  w: number;
  h: number;
}

interface Placed extends Rect {
  /** What its parents let show. */
  clip: Rect;
  alpha: number;
}

export type Planned = Placed &
  (
    | { kind: 'box'; fill: string | null; radius: number[]; borders: { width: number; colour: string }[] }
    | { kind: 'cover' }
    | { kind: 'words'; text: string; font: string; colour: string; rtl: boolean; spacing: string; underline: boolean }
    | { kind: 'icon'; colour: string; stroke: number; paths: { d: string; at: number[] }[] }
    | { kind: 'logo'; src: string }
  );

export interface PicturePlan {
  width: number;
  height: number;
  background: string;
  cover: string;
  items: Planned[];
}

export interface MayShow {
  /** The workspace's own name, as the page writes it. */
  names: readonly string[];
  /** The addresses of the workspace's own logos. */
  logos: readonly string[];
}

/** Drawn as one block, whatever is inside. */
const WHOLE = [
  'input', 'textarea', 'select', 'img', 'picture', 'canvas', 'video', 'audio', 'iframe', 'object', 'embed', 'svg', 'math', 'progress', 'meter',
  '[contenteditable]:not([contenteditable="false"])',
  ...['textbox', 'searchbox', 'combobox', 'radio', 'checkbox', 'switch', 'slider', 'spinbutton', 'option', 'img', 'progressbar', 'meter'].map((role) => `[role="${role}"]`),
  '[data-cover]',
  // A document is somebody's, also where it is only read.
  '.ProseMirror',
].join(',');
/** Words somebody wrote say their own direction; those of a choice show what was chosen. Covered even when Whity has the same words. */
const SOMEBODYS = '[dir="auto"], bdi, [data-private], label:has(input), label:has([role="radio"]), label:has([role="checkbox"]), label:has([role="switch"])';
/** The report's own button and dialog, and the shade behind it. */
const LEFT_OUT = '[data-report-dialog], [data-slot="dialog-overlay"]:has(+ [data-report-dialog]), script, style, template, noscript, next-route-announcer';
const ICON_MOST = 48;
const MOST_ELEMENTS = 20_000;

interface Layer {
  z: number;
  items: Planned[];
  layers: Layer[];
}

interface Around {
  clip: Rect;
  alpha: number;
  /** Every text here is somebody's. */
  covered: boolean;
  /** This is the workspace's own mark, so its initials may show. */
  mark: boolean;
}

const num = (value: string): number => Number.parseFloat(value) || 0;
const see = (colour: string): boolean => colour !== '' && colour !== 'transparent' && !/^rgba\(.*,\s*0\)$|\/\s*0\)$/.test(colour);

function meet(a: Rect, b: Rect): Rect {
  const x = Math.max(a.x, b.x);
  const y = Math.max(a.y, b.y);
  return { x, y, w: Math.max(0, Math.min(a.x + a.w, b.x + b.w) - x), h: Math.max(0, Math.min(a.y + a.h, b.y + b.h) - y) };
}
const rectOf = (r: DOMRect): Rect => ({ x: r.left, y: r.top, w: r.width, h: r.height });
const shows = (rect: Rect, clip: Rect): boolean => {
  const seen = meet(rect, clip);
  return seen.w > 0.5 && seen.h > 0.5;
};

/** A choice's own label, tied to it by `for`. */
function labelsAChoice(element: Element): boolean {
  if (!(element instanceof HTMLLabelElement)) return false;
  const control = element.control ?? (element.htmlFor === '' ? null : document.getElementById(element.htmlFor));
  return control !== null && control.matches('input[type="radio"], input[type="checkbox"], [role="radio"], [role="checkbox"], [role="switch"]');
}

export function planPicture(may: MayShow): PicturePlan {
  const width = window.innerWidth;
  const height = window.innerHeight;
  const screen: Rect = { x: 0, y: 0, w: width, h: height };
  const names = new Set(may.names.map(plain).filter((name) => name !== ''));
  const logos = new Set(may.logos.map((src) => new URL(src, window.location.href).href));
  const root: Layer = { z: 0, items: [], layers: [] };
  let count = 0;

  const put = (layer: Layer, item: Planned) => {
    if (shows(item, item.clip)) layer.items.push(item);
  };

  /** One line of text at a time, so that a cover is as wide as the line and says nothing of its words. */
  const coverLines = (layer: Layer, node: Node, around: Around) => {
    const range = document.createRange();
    range.selectNodeContents(node);
    for (const line of range.getClientRects()) put(layer, { kind: 'cover', ...rectOf(line), clip: around.clip, alpha: 1 });
  };

  const write = (layer: Layer, node: Text, style: CSSStyleDeclaration, around: Around) => {
    const range = document.createRange();
    for (const word of node.data.matchAll(/\S+/g)) {
      range.setStart(node, word.index);
      range.setEnd(node, word.index + word[0].length);
      const at = range.getClientRects()[0];
      if (at === undefined) continue;
      const upper = style.textTransform === 'uppercase';
      put(layer, {
        kind: 'words',
        ...rectOf(at),
        text: upper ? word[0].toUpperCase() : word[0],
        font: `${style.fontStyle} ${style.fontWeight} ${style.fontSize} ${style.fontFamily}`,
        colour: style.color,
        rtl: style.direction === 'rtl',
        spacing: style.letterSpacing,
        underline: (style.textDecorationLine ?? '').includes('underline'),
        clip: around.clip,
        alpha: around.alpha,
      });
    }
  };

  const icon = (svg: SVGSVGElement, style: CSSStyleDeclaration, rect: Rect, around: Around): Planned | null => {
    if (!svg.classList.contains('tabler-icon') || rect.w > ICON_MOST || rect.h > ICON_MOST) return null;
    const paths = [...svg.querySelectorAll('path')].flatMap((path) => {
      const at = path.getScreenCTM?.();
      const d = path.getAttribute('d');
      return at && d && path.getAttribute('stroke') !== 'none' ? [{ d, at: [at.a, at.b, at.c, at.d, at.e, at.f] }] : [];
    });
    return { kind: 'icon', ...rect, paths, colour: style.color, stroke: num(svg.getAttribute('stroke-width') ?? '2'), clip: around.clip, alpha: around.alpha };
  };

  const logo = (element: Element, rect: Rect, around: Around): Planned | null => {
    if (!(element instanceof HTMLImageElement) || !logos.has(element.src)) return null;
    // Another site's picture would spoil the whole drawing.
    return new URL(element.src).origin === window.location.origin ? { kind: 'logo', src: element.src, ...rect, clip: around.clip, alpha: around.alpha } : null;
  };

  const walk = (element: Element, parent: Layer, outer: Around) => {
    if (++count > MOST_ELEMENTS || element.matches(LEFT_OUT)) return;
    const style = getComputedStyle(element);
    if (style.display === 'none') return;
    const alpha = outer.alpha * (style.opacity === '' ? 1 : num(style.opacity));
    if (alpha < 0.01) return;
    const rect = rectOf(element.getBoundingClientRect());
    const fixed = style.position === 'fixed';
    const around: Around = {
      clip: fixed ? screen : outer.clip,
      alpha,
      covered: outer.covered || element.matches(SOMEBODYS) || labelsAChoice(element),
      mark: outer.mark,
    };

    const z = num(style.zIndex);
    const own = fixed || style.position === 'sticky' || alpha !== outer.alpha || (style.position !== 'static' && !['auto', ''].includes(style.zIndex));
    const layer: Layer = own ? { z, items: [], layers: [] } : parent;
    if (own) parent.layers.push(layer);
    const visible = style.visibility !== 'hidden' && style.visibility !== 'collapse';

    if (visible && style.display !== 'contents') {
      const borders = (['Top', 'Right', 'Bottom', 'Left'] as const).map((side) => ({
        width: style[`border${side}Style`] === 'none' ? 0 : num(style[`border${side}Width`]),
        colour: style[`border${side}Color`],
      }));
      const fill = see(style.backgroundColor) ? style.backgroundColor : null;
      if (fill !== null || borders.some((border) => border.width > 0 && see(border.colour))) {
        const radius = (['TopLeft', 'TopRight', 'BottomRight', 'BottomLeft'] as const).map((corner) => num(style[`border${corner}Radius`]));
        put(layer, { kind: 'box', ...rect, fill, radius, borders, clip: around.clip, alpha });
      }
    }

    if (element.matches(WHOLE) || element.shadowRoot !== null || element.localName.includes('-')) {
      const workspaces = element.matches('[data-slot="tenant-logo"]') && names.has(plain(element.getAttribute('aria-label') ?? ''));
      if (!workspaces) {
        if (!visible) return;
        put(layer, (element instanceof SVGSVGElement ? icon(element, style, rect, around) : logo(element, rect, around)) ?? { kind: 'cover', ...rect, clip: around.clip, alpha: 1 });
        return;
      }
      around.mark = true;
    }
    if (element.matches('[data-slot="tenant-logo"]') && [...element.children].some((child) => names.has(plain(child.textContent ?? '')))) around.mark = true;

    if ([style.overflowX, style.overflowY].some((flow) => flow !== 'visible' && flow !== '')) {
      around.clip = meet(around.clip, rect);
      if (around.clip.w < 2 || around.clip.h < 2) return;
    }

    const texts = [...element.childNodes].filter((node): node is Text => node.nodeType === Node.TEXT_NODE && plain((node as Text).data) !== '');
    const whole = texts.map((node) => node.data).join('');
    const readable = !around.covered ? ownKey(whole) !== null || names.has(plain(whole)) || around.mark : names.has(plain(whole));
    for (const node of element.childNodes) {
      if (node instanceof Element) walk(node, layer, around);
      else if (visible && texts.includes(node as Text)) {
        if (readable) write(layer, node as Text, style, around);
        else coverLines(layer, node, around);
      }
    }
  };

  walk(document.body, root, { clip: screen, alpha: 1, covered: false, mark: false });

  const flat = (layer: Layer): Planned[] => {
    const order = [...layer.layers].sort((a, b) => a.z - b.z);
    // Its own box comes first; what lies under the page is rare enough to come next to it.
    return [...layer.items, ...order.flatMap(flat)];
  };
  const page = getComputedStyle(document.body);
  return {
    width,
    height,
    background: see(page.backgroundColor) ? page.backgroundColor : 'Canvas',
    cover: getComputedStyle(document.documentElement).getPropertyValue('--muted-foreground').trim() || 'GrayText',
    items: flat(root),
  };
}
