import { Input } from '@/components/ui/input';
import { Switch } from '@whity/ui/switch';
import { useTranslation } from '@whity/features/i18n';
import type { LabelSettings } from './printers-shared';

type Numbers = 'width_mm' | 'height_mm' | 'between_mm' | 'darkness' | 'speed';

/** The same settings while they are typed. */
export type TypedLabel = Omit<LabelSettings, Numbers> & Record<Numbers, string>;

/** From, to, and whether a part of one is allowed: as `LabelSettings` in core. */
const RANGE: Record<Numbers, [number, number, boolean]> = {
  width_mm: [10, 120, true],
  height_mm: [5, 300, true],
  between_mm: [0, 25, true],
  darkness: [0, 15, false],
  speed: [1, 12, false],
};

export function typedLabel(label: LabelSettings): TypedLabel {
  return {
    ...label,
    width_mm: String(label.width_mm),
    height_mm: String(label.height_mm),
    between_mm: String(label.between_mm),
    darkness: String(label.darkness),
    speed: String(label.speed),
  };
}

export function labelFrom(typed: TypedLabel): LabelSettings {
  return {
    ...typed,
    width_mm: Number(typed.width_mm),
    height_mm: Number(typed.height_mm),
    between_mm: typed.between === 'nothing' ? 0 : Number(typed.between_mm),
    darkness: Number(typed.darkness),
    speed: Number(typed.speed),
  };
}

function wrong(field: Numbers, text: string): boolean {
  const [from, to, part] = RANGE[field];
  return !(part ? /^\d{1,3}(\.\d)?$/ : /^\d{1,2}$/).test(text) || Number(text) < from || Number(text) > to;
}

export function labelWrong(typed: TypedLabel): boolean {
  return (Object.keys(RANGE) as Numbers[]).some((field) => (field !== 'between_mm' || typed.between !== 'nothing') && wrong(field, typed[field]));
}

/** The size of the labels in a printer, and how dark and fast it prints (WHIT-2155). */
export function LabelFields({ value, onChange }: { value: TypedLabel; onChange: (value: TypedLabel) => void }) {
  const t = useTranslation('admin');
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
