<?php

declare(strict_types=1);

namespace Whity\Core\Printing;

/**
 * What to put on labels, in our own words (WHIT-2155, whity-desktop ADR 0011,
 * section 8): a size and parts with a place in millimetres. Never a printer's
 * command: the computer turns this into the language of its printer.
 *
 * Only what is known here is passed on, field by field, and anything else is
 * refused. The computer checks it all again.
 *
 * @phpstan-import-type Label from LabelSettings
 */
final class LabelDocument
{
    public const TYPE = 'application/vnd.whity.label+json';

    public const MAX_LABELS = 100;
    public const MAX_PARTS = 40;
    public const MAX_TEXT = 200;
    public const MAX_QR_BYTES = 500;
    /** All pictures of one print together, before they are packed for sending. */
    public const MAX_PICTURE_BYTES = 1048576;

    /** Bars that any scanner reads: letters, digits and the usual signs. */
    private const CODE_128 = '/^[\x20-\x7E]{1,48}$/D';
    /** The smallest and largest size of a line's thickness. */
    private const LINE = [0.1, 5.0];

    /**
     * @param array<string, mixed>                     $json
     * @param list<array{float, float, float, float}> $places x, y, width and height of every part
     */
    private function __construct(
        public readonly array $json,
        public readonly float $widthMm,
        public readonly float $heightMm,
        private readonly array $places,
    ) {
    }

    /** The checked labels, or what is wrong with them in a person's words. */
    public static function read(mixed $given): self|string
    {
        if (!is_array($given)) {
            return 'Send the label: its size and what is on it.';
        }
        $width = self::length($given['width'] ?? null, ...LabelSettings::WIDTH_MM);
        $height = self::length($given['height'] ?? null, ...LabelSettings::HEIGHT_MM);
        if ($width === null || $height === null) {
            return sprintf('A label is %d to %d mm wide and %d to %d mm high.', ...LabelSettings::WIDTH_MM, ...LabelSettings::HEIGHT_MM);
        }
        $labels = $given['labels'] ?? null;
        if (!is_array($labels) || !array_is_list($labels) || $labels === [] || count($labels) > self::MAX_LABELS) {
            return sprintf('Send 1 to %d labels at a time.', self::MAX_LABELS);
        }
        $clean = [];
        $places = [];
        $pictures = 0;
        foreach ($labels as $n => $parts) {
            if (!is_array($parts) || !array_is_list($parts) || $parts === [] || count($parts) > self::MAX_PARTS) {
                return sprintf('Label %d needs 1 to %d parts.', $n + 1, self::MAX_PARTS);
            }
            foreach ($parts as $i => $part) {
                $read = is_array($part) ? self::part($part, $width, $height) : null;
                if ($read === null) {
                    return sprintf('Part %d of label %d can\'t be printed: check its kind, its value and its place.', $i + 1, $n + 1);
                }
                $pictures += strlen(is_string($read['part']['png'] ?? null) ? $read['part']['png'] : '');
                $clean[$n][] = $read['part'];
                $places[] = $read['place'];
            }
        }
        if ($pictures > self::MAX_PICTURE_BYTES * 4 / 3 + 4) {
            return 'The pictures on these labels are too large.';
        }

        return new self(['v' => 1, 'width' => $width, 'height' => $height, 'labels' => $clean], $width, $height, $places);
    }

    /** How many different labels. */
    public function count(): int
    {
        return is_array($this->json['labels']) ? count($this->json['labels']) : 0;
    }

    /**
     * Whether all of it stands where a printer that is set up like this can
     * print, after it was moved. The computer looks at it the same way.
     *
     * @param Label $set
     */
    public function reaches(array $set): bool
    {
        $edge = LabelSettings::edge($set);
        // A hair over is only rounding.
        $within = static fn (float $from, float $size, float $least, float $most): bool => $from >= $least - 0.1 && $from + $size <= $most + 0.1;
        foreach ($this->places as [$x, $y, $wide, $high]) {
            if (!$within($x + $set['move_right_mm'], $wide, $edge, $set['width_mm'] - $edge) || !$within($y + $set['move_down_mm'], $high, 0, $set['height_mm'])) {
                return false;
            }
        }

        return true;
    }

    /** @return array{type: string, bytes: string} */
    public function document(): array
    {
        return ['type' => self::TYPE, 'bytes' => json_encode($this->json, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
    }

    /**
     * @param array<mixed> $part
     * @return array{part: array<string, mixed>, place: array{float, float, float, float}}|null
     */
    private static function part(array $part, float $width, float $height): ?array
    {
        $type = $part['type'] ?? null;
        $x = self::length($part['x'] ?? null, 0, $width);
        $y = self::length($part['y'] ?? null, 0, $height);
        $wide = self::length($part['width'] ?? null, 0.1, $width);
        // A QR code is as high as it is wide.
        $high = $type === 'qr' ? $wide : self::length($part['height'] ?? null, 0.1, $height);
        // A hair over is only rounding.
        if ($x === null || $y === null || $wide === null || $high === null || $x + $wide > $width + 0.01 || $y + $high > $height + 0.01) {
            return null;
        }
        $place = ['type' => $type, 'x' => $x, 'y' => $y, 'width' => $wide] + ($type === 'qr' ? [] : ['height' => $high]);
        $value = $part['value'] ?? null;

        $read = match ($type) {
            'text' => self::line($value) && in_array($part['align'] ?? 'start', ['start', 'middle', 'end'], true)
                ? $place + ['value' => $value, 'align' => $part['align'] ?? 'start']
                : null,
            'barcode' => self::barcode($part['code'] ?? null, $value) && is_bool($part['text'] ?? true)
                ? $place + ['code' => $part['code'], 'value' => $value, 'text' => $part['text'] ?? true]
                : null,
            'qr' => is_string($value) && $value !== '' && strlen($value) <= self::MAX_QR_BYTES && preg_match('/^[^\p{Cc}]+$/Du', $value) === 1
                ? $place + ['value' => $value]
                : null,
            'picture' => self::png($part['png'] ?? null) ? $place + ['png' => $part['png']] : null,
            'fill' => $place,
            'box' => ($line = self::length($part['line'] ?? 0.3, ...self::LINE)) !== null ? $place + ['line' => $line] : null,
            default => null,
        };

        return $read === null ? null : ['part' => $read, 'place' => [$x, $y, $wide, $high]];
    }

    private static function line(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[^\p{Cc}]{1,' . self::MAX_TEXT . '}$/Du', $value) === 1 && trim($value) !== '';
    }

    private static function barcode(mixed $code, mixed $value): bool
    {
        if (!is_string($value)) {
            return false;
        }
        if ($code === 'code128') {
            return preg_match(self::CODE_128, $value) === 1;
        }
        if ($code !== 'ean13' || preg_match('/^\d{13}$/D', $value) !== 1) {
            return false;
        }
        $sum = 0;
        foreach (str_split($value) as $i => $digit) {
            $sum += (int) $digit * ($i % 2 === 0 ? 1 : 3);
        }

        return $sum % 10 === 0;
    }

    private static function png(mixed $value): bool
    {
        if (!is_string($value)) {
            return false;
        }
        $bytes = base64_decode($value, true);

        return is_string($bytes) && str_starts_with($bytes, "\x89PNG\r\n\x1a\n");
    }

    /** A length in millimetres, to a hundredth. */
    private static function length(mixed $value, float $least, float $most): ?float
    {
        return (is_int($value) || is_float($value)) && is_finite((float) $value) && $value >= $least && $value <= $most ? round((float) $value, 2) : null;
    }
}
