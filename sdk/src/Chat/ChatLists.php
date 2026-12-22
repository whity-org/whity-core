<?php

declare(strict_types=1);

namespace Whity\Sdk\Chat;

/**
 * Tells core that a list changed (SDK 1.243, WHIT-1741, design section 51).
 *
 * A host service, resolved from the container:
 *
 *     \Whity\app(\Whity\Sdk\Chat\ChatLists::class)?->changed('acme_classes:class', '42');
 *
 * The workspace is the one the call runs in, never an argument. In tests use
 * {@see \Whity\Sdk\Testing\FakeChatLists}. Absent (null from the container) on
 * a host older than SDK 1.243.
 */
interface ChatLists
{
    /** What a list's id looks like: letters, digits, `_`, `.` and `-`, up to 40. */
    public const ID_PATTERN = '/^[A-Za-z0-9_.-]{1,40}$/D';

    /**
     * Somebody joined or left the list, or its name or last day changed. Core
     * asks the list's source again within a minute. Call it after you save,
     * once for each list. Many calls close together ask once.
     *
     * Does nothing while the plugin is off for the workspace.
     *
     * @throws ConversationRefused NO_WORKSPACE when the call runs in none, INVALID when no plugin
     *                             supplies this type or the id doesn't look right
     */
    public function changed(string $type, string $id): void;

    /** The conversation id of the list's group in this workspace, or null when it has none. */
    public function group(string $type, string $id): ?int;
}
