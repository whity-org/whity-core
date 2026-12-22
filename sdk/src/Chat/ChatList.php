<?php

declare(strict_types=1);

namespace Whity\Sdk\Chat;

/**
 * Everyone on one list, as the plugin knows it now (SDK 1.243, WHIT-1741).
 *
 * Only profile ids, never a name or an email: core shows people by their own
 * profile. Somebody on both sides counts as staff.
 */
final class ChatList
{
    /** Settings a plugin may give a new group: every one is true or false. */
    public const DEFAULTS = ['everyone_writes', 'reply_privately', 'show_names', 'files'];

    /**
     * @param string|array{en: string, ar?: string} $name what people call it, up to 200 characters
     * @param list<ChatListStaff> $staff
     * @param list<int> $people profile ids of the private people
     * @param int $withoutAccount how many more are on the list and have no account here yet. Its
     *                            managers see the number
     * @param string|null $endsOn the last day, as `2027-01-31`. The chats become read-only 14 days
     *                            after it. Null when it has no end
     * @param array<string, bool> $defaults starting settings of a new group, from {@see self::DEFAULTS}.
     *                            A group that exists keeps its own
     */
    public function __construct(
        public readonly string|array $name,
        public readonly array $staff,
        public readonly array $people,
        public readonly int $withoutAccount = 0,
        public readonly ?string $endsOn = null,
        public readonly array $defaults = [],
    ) {
        self::check($name, $staff, $people, $defaults);
        if ($withoutAccount < 0) {
            throw new \InvalidArgumentException('withoutAccount is 0 or more.');
        }
        if ($endsOn !== null) {
            $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $endsOn);
            if ($day === false || $day->format('Y-m-d') !== $endsOn) {
                throw new \InvalidArgumentException('endsOn is a day such as 2027-01-31.');
            }
        }
    }

    /**
     * What PHP's own types can't check, as a plugin really passed it.
     *
     * @param array<mixed> $staff
     * @param array<mixed> $people
     * @param array<mixed> $defaults
     */
    private static function check(mixed $name, array $staff, array $people, array $defaults): void
    {
        foreach (is_array($name) ? [$name['en'] ?? null, $name['ar'] ?? '-'] : [$name] as $text) {
            if (!is_string($text) || trim($text) === '' || preg_match('/^.{1,200}$/su', $text) !== 1) {
                throw new \InvalidArgumentException('A list needs a name of 1 to 200 characters.');
            }
        }
        foreach ($staff as $one) {
            if (!$one instanceof ChatListStaff) {
                throw new \InvalidArgumentException('staff is a list of ChatListStaff.');
            }
        }
        foreach ($people as $id) {
            if (!is_int($id) || $id <= 0) {
                throw new \InvalidArgumentException('people is a list of profile ids.');
            }
        }
        foreach ($defaults as $key => $value) {
            if (!in_array($key, self::DEFAULTS, true) || !is_bool($value)) {
                throw new \InvalidArgumentException('defaults takes ' . implode(', ', self::DEFAULTS) . ', each true or false.');
            }
        }
    }
}
