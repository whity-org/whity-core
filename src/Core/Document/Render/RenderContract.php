<?php

declare(strict_types=1);

namespace Whity\Core\Document\Render;

/**
 * The agreement between an app and the render service it prints through
 * (WHIT-1720): one number that says what a payload may hold and what it looks
 * like once printed. THE ONE SOURCE for both sides. The app reads these
 * constants; the render image reads this same file while it is built
 * (render-service/scripts/write-build-info.js) and reports them on
 * `GET /health` and on every answer, so one renderer can serve apps of several
 * releases and each app can tell whether it may.
 *
 * WHEN TO RAISE IT. Both of these are changes to the agreement:
 *
 * 1. THE PAYLOAD GROWS: a new block type, theme key, band layout or field, or
 *    an existing one starts to mean something else. Raise CURRENT by one. Leave
 *    OLDEST_SERVED alone if every payload of the older contract is still
 *    accepted and still prints the same.
 * 2. WHAT AN EXISTING PAYLOAD PRINTS CHANGES: a position, a size, a font, a
 *    line break or a page count, even as a bug fix or an improvement. Raise
 *    CURRENT by one AND set OLDEST_SERVED to the same number. An older app
 *    counts on the old layout (a machine-read sheet is read back by position),
 *    so it must refuse this renderer until it is updated itself.
 *
 * IN THE FIRST CASE LEAVE ORDINARY ALONE TOO, and name what the new thing needs
 * in {@see neededBy()}. An app and its renderer are not updated in the same
 * minute, and a renderer shared by several apps may wait weeks. An app whose
 * ordinary documents needed the newest contract would stop printing all of them
 * over a feature nobody there has used. Raise ORDINARY only when documents
 * everyone prints start to carry the new thing, or print differently.
 *
 * Nothing else raises it: not a release, not a refactor, not a faster render.
 *
 * Numbers are given out on develop. A hotfix that raises one is merged back
 * before develop raises its own, or two releases would use one number for two
 * layouts.
 *
 * What holds this to its word: render-service/test/contract-vocabulary.test.js
 * (the payload half) and render-service/scripts/check-render-layout.js (the
 * printed half), both in CI.
 */
final class RenderContract
{
    /** The contract this release's app is written for, and its renderer speaks. */
    public const CURRENT = 10;

    /** The oldest contract this release's renderer still prints unchanged. */
    public const OLDEST_SERVED = 1;

    /** The oldest contract whose renderer prints this release's ordinary documents as meant. */
    public const ORDINARY = 8;

    /** The answer header, `<oldest served>-<current>`, e.g. `1-3`. */
    public const HEADER = 'x-render-contract';

    /**
     * @param int|null $oldest  The oldest contract the renderer still serves; null when it does not say.
     * @param int|null $current The renderer's own contract; null when it does not say.
     */
    private function __construct(
        public readonly ?int $oldest,
        public readonly ?int $current,
    ) {
    }

    /**
     * What a decoded `/health` body says. Anything but two whole numbers in
     * order counts as saying nothing, which leaves the exact-version rule.
     *
     * @param array<mixed> $health
     */
    public static function fromHealth(array $health): self
    {
        return self::of($health['render_contract_oldest'] ?? null, $health['render_contract'] ?? null);
    }

    /** What the answer header says; null and nonsense both say nothing. */
    public static function fromHeader(?string $header): self
    {
        if ($header === null || preg_match('/^(\d{1,6})-(\d{1,6})$/D', $header, $m) !== 1) {
            return new self(null, null);
        }

        return self::of((int) $m[1], (int) $m[2]);
    }

    private static function of(mixed $oldest, mixed $current): self
    {
        if (!is_int($oldest) || !is_int($current) || $oldest < 1 || $current < $oldest) {
            return new self(null, null);
        }

        return new self($oldest, $current);
    }

    /**
     * The oldest contract that can print this payload: ORDINARY, unless it uses
     * something newer.
     *
     * @param array<string, mixed> $payload
     */
    public static function neededBy(array $payload): int
    {
        // Contract 9: a label sheet's arrangement (WHIT-2324). An older renderer
        // ignores the word and prints a plain label, so the app has to ask.
        if (($payload['layout'] ?? 'plain') !== 'plain') {
            return 9;
        }

        // Contract 10: two columns, and a code in the letterhead.
        return self::forOlder($payload) === $payload ? self::ORDINARY : 10;
    }

    /**
     * The same document in the words every renderer knows: columns one under
     * the other, and the letterhead's code under the letterhead. Nothing is
     * left out, so a renderer that is not updated yet still prints it.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public static function forOlder(array $payload): array
    {
        if (!is_array($payload['content'] ?? null)) {
            return $payload;
        }
        $content = [];
        foreach ($payload['content'] as $block) {
            $type = is_array($block) ? ($block['type'] ?? null) : null;
            if ($type === 'columns') {
                foreach (is_array($block['columns'] ?? null) ? $block['columns'] : [] as $column) {
                    array_push($content, ...array_values(is_array($column) ? $column : []));
                }
                continue;
            }
            $code = $type === 'letterhead' ? ($block['qr'] ?? null) : null;
            if ($code !== null) {
                unset($block['qr']);
            }
            $content[] = $block;
            if (is_array($code)) {
                $content[] = ['type' => 'qr', 'value' => $code['value'] ?? '']
                    + (isset($code['caption']) ? ['reference' => $code['caption']] : []);
            }
        }

        $payload['content'] = $content;

        return $payload;
    }

    /** Whether an app written for `$contract` gets its own layout from this renderer. */
    public function serves(int $contract): bool
    {
        return $this->oldest !== null && $this->current !== null
            && $contract >= $this->oldest && $contract <= $this->current;
    }

    /**
     * THE RULE, used before a print and again on the printed answer: the
     * renderer serves the app's contract, or an older one that still prints the
     * app's ordinary documents, or it is the app's own release. The
     * second half is the rule from before contracts existed (WHIT-1001), and
     * still decides for a renderer that is too old to report one.
     */
    public function accepts(int $contract, string $appVersion, ?string $renderVersion): bool
    {
        return $this->serves($contract)
            || ($this->oldest !== null && $this->current !== null
                && $this->oldest <= $contract && $this->current >= min($contract, self::ORDINARY))
            || ($renderVersion !== null && $renderVersion === $appVersion);
    }

    /** For logs and the command line: `1-3`, or `none reported`. */
    public function describe(): string
    {
        return $this->current === null ? 'none reported' : $this->oldest . '-' . $this->current;
    }
}
