<?php

declare(strict_types=1);

namespace Tests\Sdk\Frontend;

use PHPUnit\Framework\TestCase;
use Whity\Sdk\Frontend\Blocks\BlockContract;
use Whity\Sdk\Frontend\Blocks\BlockValidator;

/**
 * #2862 (SDK 1.223): `liveTopic` and `refreshSeconds` on every data-bound
 * display block, derived from the contract rather than listed, and on nothing
 * a person types or chooses in.
 */
final class BlockLiveFacetTest extends TestCase
{
    public function testEveryDataBoundDisplayBlockCarriesTheFacetAndNoInputDoes(): void
    {
        $live = array_values(array_filter(BlockContract::types(), BlockContract::isLiveData(...)));

        self::assertSame(['dataTable', 'dataStat', 'dataList', 'stages', 'chart', 'timeline', 'inbox', 'flow'], $live);
        foreach (['selector', 'referenceSelect', 'fieldArray', 'dataRecord', 'form', 'card', 'textInput'] as $type) {
            self::assertFalse(BlockContract::isLiveData($type), $type);
            self::assertArrayNotHasKey('liveTopic', BlockContract::rulesFor($type)['props'] ?? [], $type);
        }
        foreach ($live as $type) {
            $rules = BlockContract::rulesFor($type);
            self::assertNotNull($rules, $type);
            self::assertArrayHasKey('liveTopic', $rules['props'], $type);
            self::assertArrayHasKey('refreshSeconds', $rules['props'], $type);
        }
    }

    public function testABareOrQualifiedTopicAndAPollOfAMinuteOrMoreAreAccepted(): void
    {
        foreach (['results', 'exam_board:results'] as $topic) {
            $result = BlockValidator::validate($this->stat(['liveTopic' => $topic, 'refreshSeconds' => 60]));
            self::assertTrue($result['ok'], $topic . ': ' . implode('; ', $result['errors']));
        }
        self::assertTrue(BlockValidator::validate($this->stat([]))['ok'], 'both are optional');
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function refused(): array
    {
        return [
            'a topic with capitals' => [['liveTopic' => 'Results'], 'liveTopic'],
            'a topic with a path' => [['liveTopic' => '../results'], 'liveTopic'],
            'two namespaces' => [['liveTopic' => 'a:b:c'], 'liveTopic'],
            'a topic that is not a string' => [['liveTopic' => 7], 'liveTopic'],
            'polling every five seconds' => [['refreshSeconds' => 5], 'refreshSeconds'],
            'polling less than daily' => [['refreshSeconds' => 86401], 'refreshSeconds'],
            'seconds as a string' => [['refreshSeconds' => '120'], 'refreshSeconds'],
        ];
    }

    /**
     * @param array<string, mixed> $facet
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('refused')]
    public function testAMalformedFacetIsRefused(array $facet, string $prop): void
    {
        $result = BlockValidator::validate($this->stat($facet));

        self::assertFalse($result['ok']);
        self::assertStringContainsString($prop, implode('; ', $result['errors']));
    }

    /**
     * @param array<string, mixed> $facet
     * @return list<array<string, mixed>>
     */
    private function stat(array $facet): array
    {
        return [['type' => 'dataStat', 'source' => '/api/exams/summary', 'label' => 'Passed', 'valueField' => 'passed'] + $facet];
    }
}
