<?php

declare(strict_types=1);

namespace Whity\Core\Printing;

/**
 * How a label printer is set up (WHIT-2155). An admin chooses these; they go to
 * the computer with the printer.
 *
 * @phpstan-type Label array{width_mm: float, height_mm: float, print_width_mm: float, move_right_mm: float, move_down_mm: float, between: string, between_mm: float, dpi: int, darkness: int, speed: int, turned: bool}
 */
final class LabelSettings
{
    public const WIDTH_MM = [10, 120];
    public const HEIGHT_MM = [5, 300];

    /** What a printer prints at most, which can be less than its labels are wide. */
    public const PRINT_WIDTH_MM = [20, 120];
    /** How far a print is moved, less than nothing to the left and up. */
    public const MOVE_MM = [-10, 10];

    /** A gap between two labels, a black mark on the back, or neither: one long roll. */
    public const BETWEEN = ['gap', 'mark', 'nothing'];

    /** @var Label */
    public const USUAL = [
        'width_mm' => 50.0, 'height_mm' => 30.0, 'print_width_mm' => 76.0, 'move_right_mm' => 0.0, 'move_down_mm' => 0.0,
        'between' => 'gap', 'between_mm' => 2.0,
        'dpi' => 203, 'darkness' => 8, 'speed' => 3, 'turned' => false,
    ];

    /**
     * These choices over the ones from before; null when one of them can't be.
     *
     * @param Label $was
     * @return Label|null
     */
    public static function read(mixed $given, array $was): ?array
    {
        if (!is_array($given) || array_diff_key($given, self::USUAL) !== []) {
            return null;
        }
        $new = $given + $was;
        $length = static fn (mixed $v, float $least, float $most): bool => (is_int($v) || is_float($v)) && $v >= $least && $v <= $most;
        $number = static fn (mixed $v, int $least, int $most): bool => is_int($v) && $v >= $least && $v <= $most;
        if (!$length($new['width_mm'], ...self::WIDTH_MM) || !$length($new['height_mm'], ...self::HEIGHT_MM)
            || !$length($new['print_width_mm'], ...self::PRINT_WIDTH_MM)
            || !$length($new['move_right_mm'], ...self::MOVE_MM) || !$length($new['move_down_mm'], ...self::MOVE_MM)
            || !in_array($new['between'], self::BETWEEN, true) || !$length($new['between_mm'], 0, 25)
            || !in_array($new['dpi'], [203, 300], true) || !$number($new['darkness'], 0, 15) || !$number($new['speed'], 1, 12)
            || !is_bool($new['turned'])) {
            return null;
        }

        return [
            'width_mm' => round((float) $new['width_mm'], 1),
            'height_mm' => round((float) $new['height_mm'], 1),
            'print_width_mm' => round((float) $new['print_width_mm'], 1),
            'move_right_mm' => round((float) $new['move_right_mm'], 1),
            'move_down_mm' => round((float) $new['move_down_mm'], 1),
            'between' => $new['between'],
            'between_mm' => $new['between'] === 'nothing' ? 0.0 : round((float) $new['between_mm'], 1),
            'dpi' => $new['dpi'],
            'darkness' => $new['darkness'],
            'speed' => $new['speed'],
            'turned' => $new['turned'],
        ];
    }

    /**
     * What stays white on the left, and on the right, of a label that is wider
     * than the printer prints. It runs through the middle.
     *
     * @param Label $set
     */
    public static function edge(array $set): float
    {
        return max(0.0, ($set['width_mm'] - $set['print_width_mm']) / 2);
    }

    /**
     * @param array<string, mixed> $settings a printer's
     * @return Label
     */
    public static function of(array $settings): array
    {
        return self::read($settings['label'] ?? [], self::USUAL) ?? self::USUAL;
    }
}
