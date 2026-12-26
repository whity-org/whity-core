<?php

declare(strict_types=1);

namespace Whity\Sdk\Printing;

/**
 * One label (SDK 1.291), for {@see Printing::labels()}: a size, and parts with a
 * place in millimetres from the top left. Immutable: every method answers a new
 * label.
 *
 *     Label::ofSize(50, 30)
 *         ->text(2, 2, 46, 6, 'Bread')
 *         ->ean13(2, 10, 30, 14, '4006381333931')
 *         ->qr(34, 10, 14, 'https://example.com');
 *
 * The host checks it when you print: a part over the edge, a wrong check digit
 * or a size the printer isn't set up for is a {@see PrintRefused}, and nothing is
 * cut off or scaled.
 */
final class Label
{
    public const START = 'start';
    public const MIDDLE = 'middle';
    public const END = 'end';

    /** @param list<array<string, string|float|bool>> $parts */
    private function __construct(public readonly float $widthMm, public readonly float $heightMm, private readonly array $parts = [])
    {
    }

    public static function ofSize(float $widthMm, float $heightMm): self
    {
        return new self($widthMm, $heightMm);
    }

    /**
     * One line of text, made smaller to fit its place.
     *
     * @param self::START|self::MIDDLE|self::END $align the start of Arabic is on the right
     */
    public function text(float $x, float $y, float $width, float $height, string $value, string $align = self::START): self
    {
        return $this->with('text', $x, $y, $width, ['height' => $height, 'value' => $value, 'align' => $align]);
    }

    /** Bars of up to 48 letters, digits and usual signs. */
    public function code128(float $x, float $y, float $width, float $height, string $value, bool $withText = true): self
    {
        return $this->with('barcode', $x, $y, $width, ['height' => $height, 'code' => 'code128', 'value' => $value, 'text' => $withText]);
    }

    /** The bars on goods: 13 digits, the last one a check digit. */
    public function ean13(float $x, float $y, float $width, float $height, string $value, bool $withText = true): self
    {
        return $this->with('barcode', $x, $y, $width, ['height' => $height, 'code' => 'ean13', 'value' => $value, 'text' => $withText]);
    }

    /** Leave about 2 mm of white around it. */
    public function qr(float $x, float $y, float $size, string $value): self
    {
        return $this->with('qr', $x, $y, $size, ['value' => $value]);
    }

    /** @param string $png the bytes of a PNG */
    public function picture(float $x, float $y, float $width, float $height, string $png): self
    {
        return $this->with('picture', $x, $y, $width, ['height' => $height, 'png' => base64_encode($png)]);
    }

    /** A black bar: a rule when it is thin. */
    public function fill(float $x, float $y, float $width, float $height): self
    {
        return $this->with('fill', $x, $y, $width, ['height' => $height]);
    }

    public function box(float $x, float $y, float $width, float $height, float $lineMm = 0.3): self
    {
        return $this->with('box', $x, $y, $width, ['height' => $height, 'line' => $lineMm]);
    }

    /** @return list<array<string, string|float|bool>> for the host */
    public function parts(): array
    {
        return $this->parts;
    }

    /** @param array<string, string|float|bool> $more */
    private function with(string $type, float $x, float $y, float $width, array $more): self
    {
        return new self($this->widthMm, $this->heightMm, [...$this->parts, ['type' => $type, 'x' => $x, 'y' => $y, 'width' => $width] + $more]);
    }
}
