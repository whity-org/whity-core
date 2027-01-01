<?php

declare(strict_types=1);

namespace Whity\Core\Chat\PrivateChats;

use Whity\Core\i18n\NumberForms;

/**
 * What a notification of private chats says (WHIT-1746, design section 51 §9),
 * in English and Arabic. It can show on a locked phone, so it never has a word
 * of a message or the name of a private person: a number, the list's name, and
 * to a private person the name of the member of staff who wrote.
 *
 * @phpstan-type Two array{en: string, ar: string}
 */
final class PrivateChatWords
{
    /** Above this a notification says "99+". */
    public const MOST = 99;

    /**
     * @param Two $list
     * @return Two
     */
    public static function inGroup(int $count, array $list, bool $announcements): array
    {
        $many = self::many($count, $announcements);

        return ['en' => $many['en'] . ' in ' . $list['en'], 'ar' => $many['ar'] . ' في ' . $list['ar']];
    }

    /** @return Two for a private person */
    public static function fromStaff(int $count, string $name): array
    {
        $many = self::many($count, false);

        return ['en' => $many['en'] . ' from ' . $name, 'ar' => $many['ar'] . ' من ' . $name];
    }

    /** @return Two for a member of staff, who isn't told from whom */
    public static function toStaff(int $count): array
    {
        return $count === 1
            ? ['en' => 'New private message', 'ar' => 'رسالة خاصة جديدة']
            : ['en' => self::number($count) . ' new private messages', 'ar' => self::ar($count, 'رسالتان خاصتان جديدتان', 'رسائل خاصة جديدة', 'رسالة خاصة جديدة')];
    }

    /**
     * @param list<Two> $lists every group with something new
     * @return Two
     */
    public static function summary(int $count, array $lists): array
    {
        if (count($lists) === 1) {
            return self::inGroup($count, $lists[0], false);
        }
        $many = self::many($count, false);
        $groups = count($lists);

        return ['en' => $many['en'] . ' in ' . $groups . ' groups', 'ar' => $many['ar'] . ' في ' . NumberForms::fill('{n: two مجموعتين | few # مجموعات | other # مجموعة}', ['n' => $groups], 'ar')];
    }

    /** @return Two "3 new announcements" */
    public static function many(int $count, bool $announcements): array
    {
        if ($count === 1) {
            return $announcements ? ['en' => 'New announcement', 'ar' => 'إعلان جديد'] : ['en' => 'New message', 'ar' => 'رسالة جديدة'];
        }

        return $announcements
            ? ['en' => self::number($count) . ' new announcements', 'ar' => self::ar($count, 'إعلانان جديدان', 'إعلانات جديدة', 'إعلانًا جديدًا')]
            : ['en' => self::number($count) . ' new messages', 'ar' => self::ar($count, 'رسالتان جديدتان', 'رسائل جديدة', 'رسالة جديدة')];
    }

    private static function ar(int $count, string $two, string $few, string $more): string
    {
        return $count === 2 ? $two : self::number($count) . ' ' . ($count <= 10 ? $few : $more);
    }

    private static function number(int $count): string
    {
        return $count > self::MOST ? self::MOST . '+' : (string) $count;
    }
}
