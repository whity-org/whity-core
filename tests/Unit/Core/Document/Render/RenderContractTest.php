<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Document\Render;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Whity\Core\Document\Render\RenderContract;

/** Which renderer an app may print with (WHIT-1720). */
final class RenderContractTest extends TestCase
{
    /** @return array<string, array{0: array<string, mixed>, 1: string, 2: bool}> */
    public static function renderers(): array
    {
        $serves = static fn (mixed $oldest, mixed $current): array
            => ['render_contract_oldest' => $oldest, 'render_contract' => $current];

        return [
            'the same contract, another release' => [$serves(3, 3), '0.9.9', true],
            'a newer one that still serves ours' => [$serves(2, 7), '0.9.9', true],
            'our own is its oldest' => [$serves(3, 7), '0.9.9', true],
            'too old' => [$serves(1, 2), '0.9.9', false],
            'too new' => [$serves(4, 7), '0.9.9', false],
            'too new, but the same release' => [$serves(4, 7), '0.3.0', true],
            'no contract, the same release' => [[], '0.3.0', true],
            'no contract, another release' => [[], '0.9.9', false],
            'half a contract' => [['render_contract' => 3], '0.9.9', false],
            'text instead of numbers' => [$serves('3', '3'), '0.9.9', false],
            'the wrong way round' => [$serves(5, 3), '0.9.9', false],
        ];
    }

    /** @param array<string, mixed> $health */
    #[DataProvider('renderers')]
    public function testAnAppWrittenForContractThree(array $health, string $version, bool $accepted): void
    {
        self::assertSame($accepted, RenderContract::fromHealth($health)->accepts(3, '0.3.0', $version));
    }

    public function testTheHeaderSaysTheSameAsHealth(): void
    {
        $header = RenderContract::fromHeader('2-7');
        self::assertSame([2, 7], [$header->oldest, $header->current]);

        foreach ([null, '', '3', '7-2', '0-1', '2-7, 2-7', "2-7\n", '-1-3'] as $nonsense) {
            self::assertNull(RenderContract::fromHeader($nonsense)->current);
        }
    }

    public function testARendererThatSaysNeitherVersionNorContractIsRefused(): void
    {
        self::assertFalse(RenderContract::fromHealth([])->accepts(3, '0.3.0', null));
    }

    public function testThisReleaseServesItself(): void
    {
        self::assertGreaterThanOrEqual(1, RenderContract::OLDEST_SERVED);
        self::assertGreaterThanOrEqual(RenderContract::OLDEST_SERVED, RenderContract::CURRENT);
    }
}
