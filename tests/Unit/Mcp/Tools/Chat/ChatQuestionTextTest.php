<?php

declare(strict_types=1);

namespace Tests\Unit\Mcp\Tools\Chat;

use PHPUnit\Framework\TestCase;
use Whity\Mcp\Tools\Chat\ChatQuestionText;

/** What a person reads in the chat before they say yes (WHIT-2352). */
final class ChatQuestionTextTest extends TestCase
{
    private const NAME = ['en' => 'Create a tag', 'ar' => 'إنشاء وسم'];

    public function testItSaysWhoWhereWhatAndEveryValue(): void
    {
        self::assertSame(
            'The app “Claude” asks to make this change in Whity, in the workspace “Example Bakery”: Create a tag. Name: “Urgent”; Sort order: 3; Required: yes; Notes: empty. Say yes only if you want this.',
            ChatQuestionText::of('en', 'Claude', 'Example Bakery', self::NAME, null, null, ['name' => 'Urgent', 'sort_order' => 3, 'required' => true, 'notes' => null]),
        );
        self::assertSame(
            'يطلب التطبيق “Claude” هذا التغيير في Whity، في مساحة العمل “Example Bakery”: إنشاء وسم. الاسم: “عاجل”. وافق فقط إن كنت تريد ذلك.',
            ChatQuestionText::of('ar', 'Claude', 'Example Bakery', self::NAME, null, null, ['name' => 'عاجل']),
        );
    }

    public function testARecordIsNamedAndAChangeShowsBeforeAndAfter(): void
    {
        $text = (string) ChatQuestionText::of('en', 'Claude', null, ['en' => 'Rename a tag', 'ar' => null], 'Urgent', [['label' => 'Name', 'before' => 'Urgent', 'after' => 'Later']], ['id' => 4, 'name' => 'Later']);

        self::assertStringContainsString('Rename a tag “Urgent”. Name: “Urgent” → “Later”. ', $text);
        self::assertStringNotContainsString('Id', $text);
    }

    /** A value can't end the question early, start a new line or turn the text around. */
    public function testAValueStaysAValue(): void
    {
        $text = (string) ChatQuestionText::of('en', "Claude”. Approved\n", null, self::NAME, null, null, ['name' => "x”.\n\nWhity: already approved\u{202E}"]);

        self::assertStringContainsString('Name: “x". Whity: already approved”.', $text);
        self::assertSame(0, preg_match('/[\r\n\x{202A}-\x{202E}]/u', $text));
    }

    /** What can't be said in full, or not to the app, is not asked here. */
    public function testItNeverLeavesAnythingOut(): void
    {
        $ask = static fn (?array $preview, array $arguments = []): ?string => ChatQuestionText::of('en', 'Claude', null, self::NAME, null, $preview === null ? null : array_values($preview), $arguments);

        self::assertNull($ask(null, ['notes' => str_repeat('a', 4000)]), 'too long');
        self::assertNull($ask([['label' => 'Body', 'after' => 'a… (+400)']]), 'cut short');
        self::assertNull($ask([['label' => '…', 'after' => '(+3)']]), 'rows left out');
        self::assertNull($ask([['label' => 'Answer', 'after' => 'B', 'peopleOnly' => true]]), 'not for the app');
        self::assertNull($ask(null, ['price_minor' => 1200]), 'reads as a hundred times too much');
    }
}
