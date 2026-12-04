import { Icon } from '@whity/ui/icon';

/** More circles than this are too small to count, so the numbers say it alone. */
const MOST = 20;

/**
 * A stamp card's circles: full for each stamp, dashed for what is still to
 * come. The words beside it say the same, so it is hidden from a screen reader.
 */
export function StampRow({ have, of }: { have: number; of: number }) {
  if (of < 1 || of > MOST) return null;
  return (
    <div aria-hidden className="flex flex-wrap gap-2" data-testid="stamp-row">
      {Array.from({ length: of }, (_, i) =>
        i < have ? (
          <span key={i} data-full className="grid size-8 place-items-center rounded-full bg-primary text-primary-foreground">
            <Icon name="check" size={16} />
          </span>
        ) : (
          <span key={i} className="size-8 rounded-full border border-dashed border-input" />
        )
      )}
    </div>
  );
}
