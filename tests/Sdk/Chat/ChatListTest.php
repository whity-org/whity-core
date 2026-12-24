<?php

declare(strict_types=1);

namespace Tests\Sdk\Chat;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Whity\Sdk\Chat\ChatList;
use Whity\Sdk\Chat\ChatListInvitee;
use Whity\Sdk\Chat\ChatListStaff;
use Whity\Sdk\Chat\ConversationRefused;
use Whity\Sdk\Testing\FakeChatLists;

/** The list a plugin hands over, and the fake it tests with (SDK 1.243, WHIT-1741). */
final class ChatListTest extends TestCase
{
    public function testAFullListIsKeptAsGiven(): void
    {
        $list = new ChatList(['en' => 'Class 4B', 'ar' => 'الصف 4ب'], [new ChatListStaff(5), new ChatListStaff(6, manages: false)], [7, 8], 3, '2027-01-31', ['files' => false]);

        self::assertSame([true, true], [$list->staff[0]->manages, $list->staff[0]->takesPrivateMessages]);
        self::assertFalse($list->staff[1]->manages);
        self::assertSame([[7, 8], 3, '2027-01-31', ['files' => false]], [$list->people, $list->withoutAccount, $list->endsOn, $list->defaults]);
    }

    /** @return iterable<string, array{\Closure(): object}> */
    public static function mistakes(): iterable
    {
        yield 'somebody to invite with no address' => [static fn () => new ChatListInvitee('s-1', 'Sara', 'sara')];
        yield 'somebody to invite with no name' => [static fn () => new ChatListInvitee('s-1', ' ', 'sara@learn.test')];
        yield 'somebody to invite with no key' => [static fn () => new ChatListInvitee('', 'Sara', 'sara@learn.test')];
        yield 'somebody to invite with no profile' => [static fn () => new ChatListInvitee('s-1', 'Sara', 'sara@learn.test', 0)];
        yield 'no name' => [static fn () => new ChatList(' ', [], [])];
        yield 'no English name' => [static fn () => new ChatList(['ar' => 'صف'], [], [])]; // @phpstan-ignore argument.type
        yield 'a name of 201 characters' => [static fn () => new ChatList(str_repeat('x', 201), [], [])];
        yield 'staff that are ids' => [static fn () => new ChatList('Class', [5], [])]; // @phpstan-ignore argument.type
        yield 'an email instead of an id' => [static fn () => new ChatList('Class', [], ['a@example.com'])]; // @phpstan-ignore argument.type
        yield 'a day that does not exist' => [static fn () => new ChatList('Class', [], [], 0, '2027-02-30')];
        yield 'an unknown setting' => [static fn () => new ChatList('Class', [], [], defaults: ['calls' => true])];
        yield 'less than nobody without an account' => [static fn () => new ChatList('Class', [], [], -1)];
        yield 'no profile' => [static fn () => new ChatListStaff(0)];
    }

    /** @param \Closure(): object $make */
    #[DataProvider('mistakes')]
    public function testAMistakeIsRefusedWhereItIsMade(\Closure $make): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $make();
    }

    public function testTheFakeRemembersWhatChangedAndRefusesAnotherType(): void
    {
        $lists = (new FakeChatLists(['acme_classes:class']))->withGroup('acme_classes:class', '42', 900);
        $lists->changed('acme_classes:class', '42');

        self::assertSame([['type' => 'acme_classes:class', 'id' => '42']], $lists->changed);
        self::assertSame([900, null], [$lists->group('acme_classes:class', '42'), $lists->group('acme_classes:class', '43')]);
        foreach ([['acme_classes:course', '1'], ['acme_classes:class', 'not an id']] as [$type, $id]) {
            try {
                $lists->changed($type, $id);
                self::fail("{$type} {$id} was taken");
            } catch (ConversationRefused $e) {
                self::assertSame(ConversationRefused::INVALID, $e->reason);
            }
        }
    }
}
