<?php

declare(strict_types=1);

namespace Tests\Sdk\Frontend;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Whity\Sdk\Frontend\Blocks\BlockContract;
use Whity\Sdk\Frontend\Blocks\BlockText;
use Whity\Sdk\Frontend\Blocks\BlockValidator;

/**
 * WHIT-1995 (SDK 1.279): a line of help under a form field, on every input and
 * on nothing else.
 */
final class BlockFieldHelpTest extends TestCase
{
    public function testEveryInputCarriesHelpAndNothingElseDoes(): void
    {
        $with = array_values(array_filter(
            BlockContract::types(),
            static fn (string $type): bool => isset(BlockContract::rulesFor($type)['props']['help'])
        ));
        sort($with);

        self::assertSame([
            'bilingualText', 'checkbox', 'checkboxGroup', 'colorInput', 'dateInput', 'fileInput', 'numberInput',
            'ouScopePicker', 'referenceSelect', 'richTextInput', 'select', 'slider', 'textArea', 'textInput',
            'timeInput', 'weeklyHours',
        ], $with);
    }

    public function testHelpIsResolvedToTheReadersLanguage(): void
    {
        $tree = $this->form(['en' => 'As it is on the lease.', 'ar' => 'كما هو في العقد.']);

        self::assertSame(['ok' => true, 'errors' => []], BlockValidator::validate($tree));
        self::assertSame('كما هو في العقد.', BlockText::resolve($tree, 'ar')[0]['children'][0]['help'] ?? null);
        self::assertSame('As it is on the lease.', BlockText::resolve($tree, 'en')[0]['children'][0]['help'] ?? null);
    }

    public function testTwoHundredCharactersAreAllowedInArabicToo(): void
    {
        $result = BlockValidator::validate($this->form(['en' => str_repeat('a', 200), 'ar' => str_repeat('ع', 200)]));

        self::assertSame([], $result['errors'], 'characters are counted, not bytes');
    }

    /** @return array<string, array{mixed}> */
    public static function refused(): array
    {
        return [
            'one plain text that is too long' => [str_repeat('a', 201)],
            'English that is too long' => [['en' => str_repeat('a', 201), 'ar' => 'قصير']],
            'Arabic that is too long' => [['en' => 'Short', 'ar' => str_repeat('ع', 201)]],
            'no text at all' => [['en' => '', 'ar' => '']],
            'not a text' => [7],
            'a list' => [['First', 'Second']],
        ];
    }

    #[DataProvider('refused')]
    public function testOtherHelpIsRefused(mixed $help): void
    {
        $result = BlockValidator::validate($this->form($help));

        self::assertFalse($result['ok']);
        self::assertStringContainsString('.children[0].help', implode('; ', $result['errors']));
    }

    /** @return list<array<string, mixed>> */
    private function form(mixed $help): array
    {
        return [[
            'type' => 'form',
            'submit' => ['method' => 'POST', 'endpoint' => '/api/demo/save'],
            'children' => [['type' => 'textInput', 'name' => 'code', 'label' => 'Code', 'help' => $help]],
        ]];
    }
}
