<?php

declare(strict_types=1);

namespace Whity\Sdk\Live;

/**
 * Tell open screens that this plugin's data changed (SDK 1.223, #2862).
 *
 * ```php
 * $ctx = \Whity\app(\Whity\Sdk\PluginContext::class)->for($this);
 * $ctx->liveUpdates()->changed('results', $examId);
 * ```
 *
 * The browsers of the people in this workspace who hold the topic's permission
 * hear `{plugin, topic, scope}` on the live-updates line, and every data-bound
 * block that follows the topic (`liveTopic`) fetches its own route again, with
 * the person's own session. A nudge carries no data, so a route's permission
 * and workspace checks stay where they are.
 *
 * A topic is declared first, with the permission a person needs to hear it
 * ({@see \Whity\Sdk\Contribute\PluginLiveTopicsInterface}). A nudge is a
 * courtesy, never a duty: where there is no live-updates hub (the queue worker,
 * the command line, a web server without one) nothing is sent and screens find
 * the change on their next refresh, so call it after the change is saved and
 * never rely on it.
 */
interface LiveUpdates
{
    /**
     * Say that something under `$topic` changed in this workspace.
     *
     * `$scope` narrows it to one thing, such as an exam's id. It reaches the
     * browser as a string: an id only, never words a person wrote, because it
     * goes to everyone who holds the topic's permission.
     *
     * Does nothing when the call runs in no workspace.
     *
     * @throws \InvalidArgumentException when this plugin didn't declare `$topic`,
     *         or `$scope` is not up to 64 letters, digits and `_ . : -`
     */
    public function changed(string $topic, string|int|null $scope = null): void;
}
