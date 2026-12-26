import { useState } from 'react';
import { Button } from '@whity/ui/button';
import { Input } from '@/components/ui/input';
import { Switch } from '@whity/ui/switch';
import { useTranslation } from '@whity/features/i18n';
import type { LabelSettings } from './printers-shared';

const NUMBERS = ['width_mm', 'height_mm', 'print_width_mm', 'move_right_mm', 'move_down_mm', 'between_mm', 'darkness', 'speed'] as const;
type Numbers = (typeof NUMBERS)[number];

/** The same settings while they are typed. */
export type TypedLabel = Omit<LabelSettings, Numbers> & Record<Numbers, string>;

/** From, to, and whether a part of one is allowed: as `LabelSettings` in core. */
const RANGE: Record<Numbers, [number, number, boolean]> = {
  width_mm: [10, 120, true],
  height_mm: [5, 300, true],
  print_width_mm: [20, 120, true],
  move_right_mm: [-10, 10, true],
  move_down_mm: [-10, 10, true],
  between_mm: [0, 25, true],
  darkness: [0, 15, false],
  speed: [1, 12, false],
};

export function typedLabel(label: LabelSettings): TypedLabel {
  return {
    ...label,
    ...(Object.fromEntries(NUMBERS.map((field) => [field, String(label[field])])) as Record<Numbers, string>),
  };
}

export function labelFrom(typed: TypedLabel): LabelSettings {
  return {
    ...typed,
    ...(Object.fromEntries(NUMBERS.map((field) => [field, Number(typed[field])])) as Record<Numbers, number>),
    ...(typed.between === 'nothing' ? { between_mm: 0 } : {}),
  };
}

/** The first line that came out on each side of the test label, in mm from its edge. */
export type Seen = Record<'left' | 'right' | 'top' | 'bottom', number>;

/**
 * The position that puts a test label right which came out like this, when it
 * was printed with these settings. More is missing on the side it slid to; what
 * is missing on both sides is where the printer doesn't print.
 */
export function positionFrom(seen: Seen, was: LabelSettings): Pick<LabelSettings, 'print_width_mm' | 'move_right_mm' | 'move_down_mm'> {
  const keep = (mm: number) => Math.min(10, Math.max(-10, Math.round(mm * 10) / 10));
  const both = Math.min(seen.left, seen.right);
  return {
    print_width_mm: both > 0 ? Math.max(20, Math.min(was.print_width_mm, was.width_mm - 2 * both)) : was.print_width_mm,
    move_right_mm: keep(was.move_right_mm + seen.left - seen.right),
    move_down_mm: keep(was.move_down_mm + seen.top - seen.bottom),
  };
}

function wrong(field: Numbers, text: string): boolean {
  const [from, to, part] = RANGE[field];
  return !(part ? /^-?\d{1,3}(\.\d)?$/ : /^\d{1,2}$/).test(text) || Number(text) < from || Number(text) > to;
}

export function labelWrong(typed: TypedLabel): boolean {
  return NUMBERS.some((field) => (field !== 'between_mm' || typed.between !== 'nothing') && wrong(field, typed[field]));
}

/** The size of the labels in a printer, and how dark and fast it prints (WHIT-2155). */
export function LabelFields({ value, saved, onChange }: { value: TypedLabel; /** What test labels are printed with now, if any can be. */ saved: LabelSettings | null; onChange: (value: TypedLabel) => void }) {
  const t = useTranslation('admin');
  const [seen, setSeen] = useState<Record<keyof Seen, string>>({ left: '', right: '', top: '', bottom: '' });
  const allSeen = Object.values(seen).every((text) => /^\d$/.test(text));
  const edge = (Number(value.width_mm) - Number(value.print_width_mm)) / 2;
  const side = (name: keyof Seen, text: string) => (
    <label className="block space-y-1.5">
      <span className="block text-sm">{text}</span>
      <Input value={seen[name]} dir="ltr" inputMode="numeric" maxLength={1} className="w-16" onChange={(e) => setSeen({ ...seen, [name]: e.target.value })} data-testid={`seen-${name}`} />
    </label>
  );
  const number = (field: Numbers, text: string) => (
    <label className="block space-y-1.5">
      <span className="block text-sm font-medium">{text}</span>
      <Input
        value={value[field]}
        dir="ltr"
        inputMode="decimal"
        className="w-28"
        aria-invalid={wrong(field, value[field])}
        onChange={(e) => onChange({ ...value, [field]: e.target.value })}
        data-testid={`label-${field}`}
      />
      {wrong(field, value[field]) && (
        <span className="block text-sm text-destructive">{t('printers.label.range', 'From {least} to {most}.', { least: RANGE[field][0], most: RANGE[field][1] })}</span>
      )}
    </label>
  );
  const chosen: Pick<LabelSettings, 'between' | 'dpi'> = value;
  const choice = <K extends 'between' | 'dpi'>(field: K, option: LabelSettings[K], text: string) => (
    <label key={String(option)} className="flex min-h-10 items-center gap-2.5 text-sm max-sm:min-h-12">
      <input type="radio" name={`label-${field}`} checked={chosen[field] === option} onChange={() => onChange({ ...value, [field]: option })} data-testid={`label-${field}-${option}`} />
      {text}
    </label>
  );

  return (
    <div className="space-y-6">
      <div className="space-y-1.5">
        <div className="flex flex-wrap gap-4">
          {number('width_mm', t('printers.label.width', 'Label width (mm)'))}
          {number('height_mm', t('printers.label.height', 'Label height (mm)'))}
        </div>
        <p className="text-sm text-muted-foreground">{t('printers.label.sizeHint', 'Measure one label without the paper behind it. Whity prints only labels of this size.')}</p>
      </div>
      <fieldset>
        <legend className="mb-1 text-sm font-medium">{t('printers.label.between', 'Between two labels')}</legend>
        {choice('between', 'gap', t('printers.label.gap', 'A gap'))}
        {choice('between', 'mark', t('printers.label.mark', 'A black mark on the back'))}
        {choice('between', 'nothing', t('printers.label.nothing', 'Nothing: one long roll'))}
      </fieldset>
      {value.between === 'gap' && number('between_mm', t('printers.label.gapSize', 'Size of the gap (mm)'))}
      {value.between === 'mark' && number('between_mm', t('printers.label.markSize', 'Size of the mark (mm)'))}
      <fieldset className="space-y-4">
        <legend className="mb-1 text-sm font-medium">{t('printers.label.position', 'Where it prints on the label')}</legend>
        {saved === null ? (
          <p className="text-sm text-muted-foreground">{t('printers.label.positionLater', 'Save, print a test label, and come back here if it isn’t in the middle.')}</p>
        ) : (
          <div className="space-y-3">
            <p className="text-sm text-muted-foreground">{t('printers.label.seenHint', 'A test label has numbered lines on each side. Type the lowest number whose line you can see.')}</p>
            <div className="flex flex-wrap items-end gap-3">
              {/* Left stays on the left in Arabic too. */}
              <div className="flex gap-3" dir="ltr">
                {side('left', t('printers.label.seenLeft', 'Left'))}
                {side('right', t('printers.label.seenRight', 'Right'))}
                {side('top', t('printers.label.seenTop', 'Top'))}
                {side('bottom', t('printers.label.seenBottom', 'Bottom'))}
              </div>
              <Button
                type="button"
                variant="outline"
                disabled={!allSeen}
                onClick={() => {
                  const found = positionFrom({ left: Number(seen.left), right: Number(seen.right), top: Number(seen.top), bottom: Number(seen.bottom) }, saved);
                  onChange({ ...value, print_width_mm: String(found.print_width_mm), move_right_mm: String(found.move_right_mm), move_down_mm: String(found.move_down_mm) });
                }}
                data-testid="seen-use"
              >
                {t('printers.label.seenUse', 'Fill in the position')}
              </Button>
            </div>
          </div>
        )}
        <div className="space-y-1.5">
          <div className="flex flex-wrap gap-4">
            {number('move_right_mm', t('printers.label.moveRight', 'Move left or right (mm)'))}
            {number('move_down_mm', t('printers.label.moveDown', 'Move up or down (mm)'))}
          </div>
          <p className="text-sm text-muted-foreground">{t('printers.label.moveHint', '1.5 moves it right or down, -1.5 moves it left or up.')}</p>
          {edge > 0 && <p className="text-sm text-muted-foreground">{t('printers.label.measure', 'If nothing is cut off but the white on the left and on the right isn’t the same, measure both and move by half the difference.')}</p>}
        </div>
        <div className="space-y-1.5">
          {number('print_width_mm', t('printers.label.printWidth', 'The printer prints this wide (mm)'))}
          <p className="text-sm text-muted-foreground">
            {edge > 0
              ? t('printers.label.edge', 'It can’t print the outer {mm} mm on the left and on the right.', { mm: Math.round(edge * 10) / 10 })
              : t('printers.label.printWidthHint', 'Small label printers usually print 76 mm, wide ones for shipping labels 104 mm.')}
          </p>
        </div>
      </fieldset>
      <fieldset>
        <legend className="mb-1 text-sm font-medium">{t('printers.label.dpi', 'How fine it prints')}</legend>
        {choice('dpi', 203, t('printers.label.dpi203', '203 dots per inch (most label printers)'))}
        {choice('dpi', 300, t('printers.label.dpi300', '300 dots per inch'))}
      </fieldset>
      <div className="flex flex-wrap gap-4">
        {number('darkness', t('printers.label.darkness', 'Darkness (0 to 15)'))}
        {number('speed', t('printers.label.speed', 'Speed (inches per second)'))}
      </div>
      <label className="flex min-h-10 items-center gap-3">
        <Switch checked={value.turned} onCheckedChange={(turned) => onChange({ ...value, turned })} data-testid="label-turned" />
        <span className="text-sm">
          {t('printers.label.turned', 'Turn it around')}
          <span className="block text-sm text-muted-foreground">{t('printers.label.turnedHint', 'If the test label comes out upside down.')}</span>
        </span>
      </label>
    </div>
  );
}
