<?php

declare(strict_types=1);

namespace Whity\Sdk\Contribute;

/**
 * Commands a person can type in team chat (SDK 1.191, WHIT-1503).
 *
 * ```php
 * public function getChatCommands(): array
 * {
 *     return [[
 *         'name' => 'stock',
 *         'description' => ['en' => 'How many are left', 'ar' => 'كم بقي منها'],
 *         'hint' => ['en' => 'product', 'ar' => 'المنتج'],
 *         'permission' => 'bakery:read',
 *         'route' => '/api/bakery/chat/stock',
 *     ]];
 * }
 * ```
 *
 * Typing `/` in a chat lists them, after Whity's own, to people who hold
 * `permission` in a workspace where the plugin is on. With a `hint`, the person
 * writes something after the command first; without one it runs at once.
 *
 * `route` is a POST route this plugin registered under the same `permission`.
 * It is called as the person, with what they typed and where:
 *
 * ```json
 * {"text": "sourdough", "chat_id": 12, "thread_root": null}
 * ```
 *
 * It never gets the chat's messages or who is in it. It answers
 *
 * ```json
 * {"data": {"text": "**Sourdough**: 14 left", "share": true}}
 * ```
 *
 * `text` (at most 4000 characters, formatted like a message) is shown to that
 * person only. With `share`, a button lets them send it to the chat as their
 * own message; a plugin never writes in a chat by itself. An error's plain
 * sentence (`{"error": "…"}`, 4xx) is shown to them, and what they typed stays.
 *
 * A bad command is dropped alone, with a logged reason, and the plugin keeps
 * loading. Whity's own names ({@see self::RESERVED}) are taken.
 */
interface PluginChatCommandsInterface
{
    /** The most commands one plugin may add. */
    public const MAX_COMMANDS = 10;

    /** Names that are Whity's own. */
    public const RESERVED = ['task', 'remind', 'poll', 'away', 'meet'];

    /**
     * `name`: 2 to 24 lowercase Latin letters, digits and dashes, a letter
     * first. `description`: up to 80 characters in each language. `hint`: up to 40.
     *
     * @return list<array{
     *     name: string,
     *     description: array{en: string, ar: string},
     *     hint?: array{en: string, ar: string},
     *     permission: string,
     *     route: string
     * }>
     */
    public function getChatCommands(): array;
}
