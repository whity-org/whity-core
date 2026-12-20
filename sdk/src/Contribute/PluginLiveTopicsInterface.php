<?php

declare(strict_types=1);

namespace Whity\Sdk\Contribute;

/**
 * The topics a plugin says changed on the live-updates line, and who may hear
 * each one (SDK 1.223, #2862).
 *
 * ```php
 * public function getLiveTopics(): array
 * {
 *     return ['results' => 'exams:read', 'intake' => 'applicants:read'];
 * }
 * ```
 *
 * Each key is a topic: lowercase letters, digits and underscores, starting with
 * a letter, up to 48 characters. Each value is the permission a person needs to
 * hear it: one of the plugin's own ({@see \Whity\Sdk\PluginInterface::getPermissions()})
 * or a core one. Use the permission of the route the blocks that follow the
 * topic fetch, so nobody is told that something changed which they could not
 * read anyway.
 *
 * Checked when the plugin loads: a topic with a bad name or a permission that
 * is neither the plugin's nor core's is left out with a logged reason, and the
 * plugin keeps loading. A topic is heard only in a workspace where the plugin
 * is on. Publish with {@see \Whity\Sdk\Context\PluginScope::liveUpdates()};
 * follow in a data-bound block with `liveTopic`.
 */
interface PluginLiveTopicsInterface
{
    /** @return array<string, string> topic => the permission needed to hear it */
    public function getLiveTopics(): array;
}
