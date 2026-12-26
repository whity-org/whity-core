<?php

declare(strict_types=1);

namespace Whity\Sdk\Printing;

/**
 * What is on a receipt, line by line (SDK 1.291), for {@see Printing::receipt()}.
 * Whity draws it on an 80 mm roll: letters of any script come out as written,
 * and long lines wrap. Immutable: every method answers a new receipt.
 *
 *     Receipt::rightToLeft()->title('مخبز المثال')->pair('خبز', '1.50')->total('المجموع', '1.50');
 *
 * Every method throws {@see PrintRefused} (`bad_content`) for something that
 * can't be printed.
 */
final class Receipt
{
    public const MAX_LINES = 300;
    public const MAX_TEXT = 500;
    public const MAX_QR_BYTES = 500;

    public const START = 'start';
    public const CENTER = 'center';
    public const END = 'end';

    /** @param list<array<string, string|bool>> $lines */
    private function __construct(private readonly bool $rightToLeft, private readonly array $lines = [])
    {
    }

    public static function make(): self
    {
        return new self(false);
    }

    /** A receipt that reads from right to left, such as one in Arabic. */
    public static function rightToLeft(): self
    {
        return new self(true);
    }

    /** Large, in the middle: the name of the shop. */
    public function title(string $text): self
    {
        return $this->with(['type' => 'title', 'text' => self::words($text)]);
    }

    /** @param string $align {@see self::START}, {@see self::CENTER} or {@see self::END} */
    public function text(string $text, string $align = self::START, bool $bold = false): self
    {
        if (!in_array($align, [self::START, self::CENTER, self::END], true)) {
            throw self::bad('A line starts, ends or is in the middle.');
        }

        return $this->with(['type' => 'text', 'text' => self::words($text), 'align' => $align, 'bold' => $bold]);
    }

    /** What at the start of the line, and how much at its end. */
    public function pair(string $label, string $value): self
    {
        return $this->with(['type' => 'pair', 'label' => self::words($label), 'value' => self::words($value)]);
    }

    /** As a pair, bold and with a rule under it: what there is to pay. */
    public function total(string $label, string $value): self
    {
        return $this->with(['type' => 'total', 'label' => self::words($label), 'value' => self::words($value)]);
    }

    /** A rule across the paper. */
    public function line(): self
    {
        return $this->with(['type' => 'line']);
    }

    /** A QR code in the middle, with a few words under it if you like. */
    public function qr(string $value, string $under = ''): self
    {
        if ($value === '' || strlen($value) > self::MAX_QR_BYTES || preg_match('/^[^\p{Cc}]+$/Du', $value) !== 1) {
            throw self::bad(sprintf('A QR code holds 1 to %d bytes of text.', self::MAX_QR_BYTES));
        }

        return $this->with(['type' => 'qr', 'value' => $value, 'under' => $under === '' ? '' : self::words($under)]);
    }

    /** A Code 128 barcode of up to 24 letters, digits and usual signs, with its value under it. */
    public function barcode(string $value): self
    {
        if (preg_match('/^[\x20-\x7E]{1,24}$/D', $value) !== 1) {
            throw self::bad('A barcode on a receipt holds 1 to 24 letters, digits or usual signs.');
        }

        return $this->with(['type' => 'barcode', 'value' => $value]);
    }

    public function isRightToLeft(): bool
    {
        return $this->rightToLeft;
    }

    /** @return list<array<string, string|bool>> for the host */
    public function lines(): array
    {
        return $this->lines;
    }

    /** @param array<string, string|bool> $line */
    private function with(array $line): self
    {
        if (count($this->lines) >= self::MAX_LINES) {
            throw self::bad(sprintf('A receipt has at most %d lines.', self::MAX_LINES));
        }

        return new self($this->rightToLeft, [...$this->lines, $line]);
    }

    private static function words(string $text): string
    {
        $text = trim($text);
        if (preg_match('/^[^\p{Cc}]{1,' . self::MAX_TEXT . '}$/Du', $text) !== 1) {
            throw self::bad(sprintf('Words on a receipt are 1 to %d letters, without line breaks.', self::MAX_TEXT));
        }

        return $text;
    }

    private static function bad(string $why): PrintRefused
    {
        return new PrintRefused(PrintRefused::BAD_CONTENT, $why);
    }
}
