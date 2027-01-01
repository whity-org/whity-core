<?php

declare(strict_types=1);

namespace Whity\Core\Chat;

use Whity\Core\Db\DbBool;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\TenantSettingsRepository;

/**
 * Channels (design section 47 §5, register WC.2 and WC.3, WHIT-1496): chats
 * with a name everyone knows them by.
 *
 * - A public channel is found, read and joined by any staff member; a private
 *   one is seen by its members alone. Public can become private, by an admin;
 *   private never becomes public, since people wrote in it thinking it was.
 * - One channel of the workspace is general: everyone who works here is in it.
 *   Admins rename it or turn it off; nobody leaves it. It is made when somebody
 *   first opens Chat, like the books are, so every workspace has it.
 * - Everyone makes channels, unless an admin limits that to admins.
 * - Whoever made a channel and the admins look after it: its name, topic, who
 *   writes in it, who is in it, and archiving it.
 *
 * Reading and writing are {@see ChatService}'s, as for any chat.
 */
final class ChatChannels
{
    public const MAX_NAME = 80;
    public const MAX_TOPIC = 250;

    /**
     * @param \Closure(int): string $language the workspace's language, for the general channel's first name
     */
    public function __construct(
        private readonly ChatService $chat,
        private readonly ChannelRepository $channels,
        private readonly TenantSettingsRepository $settings,
        private readonly \Closure $language,
    ) {
    }

    /** The general channel exists, and everyone who should be in a channel is. */
    public function ensure(int $tenantId): void
    {
        if ($this->channels->general($tenantId) === null) {
            $name = str_starts_with(($this->language)($tenantId), 'ar') ? 'عام' : 'general';
            // A channel someone made by that name first keeps it.
            foreach ([$name, $name . '-1', $name . '-2'] as $try) {
                if ($this->channels->create($tenantId, $try, '', 'public', true, null) !== null || $this->channels->general($tenantId) !== null) {
                    break;
                }
            }
        }
        $this->channels->dropFormerStaff($tenantId);
        $this->channels->addStaff($tenantId);
    }

    /**
     * The channels the person can find, and what they may do about channels.
     *
     * @return array{data: list<array<string, mixed>>, can_create: bool, can_administer: bool, admins_only: bool, link_previews: bool}
     */
    public function browse(int $tenantId, ChatViewer $viewer, string $q, bool $archived): array
    {
        self::peopleOnly($viewer);
        $admin = $this->chat->isAdmin($tenantId, $viewer);
        $adminsOnly = $this->adminsOnly($tenantId);

        return [
            'data' => $this->channels->visible($tenantId, $viewer->profileId, ltrim(trim(mb_substr($q, 0, 80)), '#'), $archived),
            'can_create' => $admin || !$adminsOnly,
            'can_administer' => $admin,
            'admins_only' => $adminsOnly,
            'link_previews' => $this->linkPreviews($tenantId),
        ];
    }

    /**
     * @param list<int> $people who to add, besides the person making it
     */
    public function create(int $tenantId, ChatViewer $viewer, string $name, string $topic, string $visibility, array $people): int
    {
        self::peopleOnly($viewer);
        if ($this->adminsOnly($tenantId) && !$this->chat->isAdmin($tenantId, $viewer)) {
            throw new ChatException('Only admins make channels in this workspace.', 403, reason: 'admins_make_channels');
        }
        $name = self::name($name);
        $topic = self::topic($topic);
        self::oneOf($visibility, ['public', 'private'], 'A channel is public or private.');
        $people = array_values(array_unique(array_filter($people, static fn (int $id): bool => $id > 0 && $id !== $viewer->profileId)));
        foreach ($people as $profileId) {
            $this->chat->staffOrFail($tenantId, $profileId);
        }
        $id = $this->channels->create($tenantId, $name, $topic, $visibility, false, $viewer->profileId);
        if ($id === null) {
            throw self::taken();
        }
        $this->channels->join($tenantId, $id, $viewer->profileId);
        foreach ($people as $profileId) {
            $this->chat->repository()->addPerson($tenantId, $id, $profileId, $viewer->profileId);
        }
        $by = $this->chat->who($viewer->profileId);
        $this->chat->system($tenantId, $id, $viewer->profileId, ['event' => 'created', 'by' => $by, 'title' => $name, 'channel' => true], "{$by['name']} made #{$name}.");

        return $id;
    }

    /** Join a public channel. No line says so: people come and go. */
    public function join(int $tenantId, ChatViewer $viewer, int $chatId): void
    {
        [$chat, $joined] = $this->chat->channel($tenantId, $viewer, $chatId);
        if ($joined) {
            return;
        }
        if ($chat['archived_at'] !== null) {
            throw new ChatException('This channel is archived.', 409, reason: 'channel_archived');
        }
        $this->channels->join($tenantId, $chatId, $viewer->profileId);
        // The channel appears in their other tabs.
        $this->chat->nudge($tenantId, $chatId, [['profile_id' => $viewer->profileId]], 'message');
    }

    public function isChannel(int $tenantId, int $chatId): bool
    {
        return (string) ($this->chat->repository()->findChat($tenantId, $chatId)['type'] ?? '') === 'channel';
    }

    /**
     * Change a channel. Only what is given changes; everything given is
     * checked before anything is saved.
     *
     * @param array{title?: mixed, topic?: mixed, visibility?: mixed, posting?: mixed, archived?: mixed, default?: mixed} $changes
     */
    public function update(int $tenantId, ChatViewer $viewer, int $chatId, array $changes): void
    {
        [$chat, $joined] = $this->chat->channel($tenantId, $viewer, $chatId);
        $admin = $this->chat->isAdmin($tenantId, $viewer);
        if (!$this->chat->managesChannel($tenantId, $viewer, $chat)) {
            throw new ChatException('Only the person who made this channel and the admins can change it.', 403, reason: 'maker_or_admins');
        }
        $was = [
            'archived' => $chat['archived_at'] !== null,
            'default' => DbBool::of($chat['is_default']),
            'general' => DbBool::of($chat['is_general']),
        ];
        if ((isset($changes['visibility']) || isset($changes['default'])) && !$admin) {
            throw new ChatException('Only admins can do that.', 403, reason: 'admins_only');
        }
        $archived = isset($changes['archived']) ? $changes['archived'] === true : $was['archived'];
        if ($was['archived'] && $archived && $changes !== []) {
            throw new ChatException('This channel is archived. Bring it back to change it.', 409, reason: 'channel_archived');
        }
        $name = isset($changes['title']) ? self::name(self::text($changes['title'])) : null;
        $topic = isset($changes['topic']) ? self::topic(self::text($changes['topic'])) : null;
        $posting = isset($changes['posting']) ? self::oneOf(self::text($changes['posting']), ['all', 'managers'], 'Choose who writes here: all or managers.') : null;
        $visibility = isset($changes['visibility']) ? self::oneOf(self::text($changes['visibility']), ['public', 'private'], 'A channel is public or private.') : (string) $chat['visibility'];
        if ((string) $chat['visibility'] === 'private' && $visibility === 'public') {
            throw new ChatException('A private channel can\'t be made public: people wrote in it thinking it was private.', reason: 'stays_private');
        }
        if ($was['general'] && $visibility === 'private') {
            throw new ChatException('Everyone who works here is in this channel, so it stays public.', reason: 'stays_public');
        }
        if ($visibility !== (string) $chat['visibility'] && !$joined) {
            throw new ChatException('Join this channel first: once it is private, only the people in it see it.', 409, reason: 'join_before_private');
        }
        $default = isset($changes['default']) ? $changes['default'] === true : $was['default'] && $visibility === 'public';
        if ($default && $visibility === 'private') {
            throw new ChatException('Only a public channel can be one that everyone joins.', reason: 'everyone_public');
        }

        $by = $this->chat->who($viewer->profileId);
        $say = function (array $meta, string $text) use ($tenantId, $chatId, $viewer, $by): void {
            $this->chat->system($tenantId, $chatId, $viewer->profileId, $meta + ['by' => $by, 'channel' => true], "{$by['name']} {$text}");
        };
        if ($was['archived'] && !$archived) {
            $this->channels->setArchived($tenantId, $chatId, false);
            $say(['event' => 'unarchived'], 'brought this channel back.');
        }
        if ($name !== null && $name !== (string) $chat['subject']) {
            if (!$this->channels->rename($tenantId, $chatId, $name)) {
                throw self::taken();
            }
            $say(['event' => 'renamed', 'title' => $name], "named the channel #{$name}.");
        }
        if ($topic !== null && $topic !== (string) ($chat['topic'] ?? '')) {
            $this->channels->setTopic($tenantId, $chatId, $topic);
            $say(['event' => 'topic', 'topic' => $topic], $topic === '' ? 'removed the topic.' : "set the topic: {$topic}");
        }
        if ($visibility !== (string) $chat['visibility']) {
            $this->channels->makePrivate($tenantId, $chatId);
            $say(['event' => 'made_private'], 'made this channel private.');
        }
        if ($posting !== null && $posting !== (string) $chat['posting']) {
            $this->channels->setPosting($tenantId, $chatId, $posting);
            $say(['event' => 'posting', 'posting' => $posting], $posting === 'all' ? 'let everyone write here.' : 'limited writing here to the people who look after this channel.');
        }
        if ($default !== $was['default'] && $visibility === 'public') {
            $this->channels->setDefault($tenantId, $chatId, $default);
            if ($default) {
                $this->channels->addStaff($tenantId);
            }
            $this->chat->nudge($tenantId, $chatId, null, 'message');
        }
        if (!$was['archived'] && $archived) {
            $say(['event' => 'archived'], 'archived this channel.');
            $this->channels->setArchived($tenantId, $chatId, true);
        }
    }

    /** What admins choose for the whole workspace's chat; null leaves a choice as it is. */
    public function choose(int $tenantId, ChatViewer $viewer, ?bool $adminsOnly, ?bool $linkPreviews): void
    {
        if ($viewer->isAgent() || !$this->chat->isAdmin($tenantId, $viewer)) {
            throw new ChatException('Only admins change this for the workspace.', 403, reason: 'admins_only');
        }
        foreach ([SettingsRegistry::CHAT_CHANNELS_ADMINS_ONLY => $adminsOnly, SettingsRegistry::CHAT_LINK_PREVIEWS => $linkPreviews] as $key => $on) {
            if ($on !== null) {
                $this->settings->set($tenantId, $key, $on ? 'true' : 'false');
            }
        }
    }

    private function linkPreviews(int $tenantId): bool
    {
        $key = SettingsRegistry::CHAT_LINK_PREVIEWS;

        return ($this->settings->valuesFor($tenantId, [$key])[$key] ?? 'true') !== 'false';
    }

    private function adminsOnly(int $tenantId): bool
    {
        $key = SettingsRegistry::CHAT_CHANNELS_ADMINS_ONLY;

        return ($this->settings->valuesFor($tenantId, [$key])[$key] ?? 'false') === 'true';
    }

    private static function peopleOnly(ChatViewer $viewer): void
    {
        if ($viewer->isAgent()) {
            throw new ChatException('Agents are added to a channel by a person.', 403, reason: 'agents_added');
        }
    }

    /** Letters of any language, digits, - and _, in lower case: what can be written after a #. */
    private static function name(string $name): string
    {
        $name = mb_strtolower(trim((string) preg_replace('/\s+/u', '-', ltrim(trim($name), '#')), '-'));
        if ($name === '') {
            throw new ChatException('Give the channel a name.', reason: 'channel_name');
        }
        if (mb_strlen($name) > self::MAX_NAME) {
            throw new ChatException('The name is too long (' . self::MAX_NAME . ' characters at most).', reason: 'name_too_long', values: ['max' => self::MAX_NAME]);
        }
        if (preg_match('/^[\p{L}\p{N}_-][\p{L}\p{M}\p{N}_-]*$/Du', $name) !== 1) {
            throw new ChatException('A channel name has letters, numbers, - and _ only.', reason: 'channel_name_letters');
        }

        return $name;
    }

    private static function topic(string $topic): string
    {
        $topic = trim((string) preg_replace('/\s+/u', ' ', $topic));
        if (mb_strlen($topic) > self::MAX_TOPIC) {
            throw new ChatException('The topic is too long (' . self::MAX_TOPIC . ' characters at most).', reason: 'topic_too_long', values: ['max' => self::MAX_TOPIC]);
        }

        return $topic;
    }

    /** @param list<string> $allowed */
    private static function oneOf(string $value, array $allowed, string $plain): string
    {
        if (!in_array($value, $allowed, true)) {
            throw new ChatException($plain, reason: 'choose_one');
        }

        return $value;
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    private static function taken(): ChatException
    {
        return new ChatException('There is already a channel with that name.', 409, reason: 'channel_name_taken');
    }
}
