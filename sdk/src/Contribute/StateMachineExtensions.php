<?php

declare(strict_types=1);

namespace Whity\Sdk\Contribute;

/**
 * States and steps a plugin adds to a kind of core record (SDK 1.195,
 * WHIT-1520, design section 45 §6.4, register MK.10).
 *
 * ```php
 * public function getStateMachineExtensions(): array
 * {
 *     return ['order' => [
 *         'states' => [
 *             ['key' => 'delivery.assigned', 'label' => ['en' => 'Courier assigned', 'ar' => 'عُيّن مندوب']],
 *             ['key' => 'delivery.on_the_way', 'label' => ['en' => 'On the way', 'ar' => 'في الطريق']],
 *         ],
 *         'steps' => [
 *             ['from' => 'ready', 'to' => 'delivery.assigned', 'permission' => 'delivery:dispatch', 'label' => ['en' => 'Assign a courier', 'ar' => 'عيّن مندوبًا']],
 *             ['from' => 'delivery.assigned', 'to' => 'delivery.on_the_way', 'permission' => 'delivery:drive', 'label' => ['en' => 'Picked up', 'ar' => 'استلمها']],
 *             ['from' => 'delivery.on_the_way', 'to' => 'completed', 'permission' => 'delivery:drive', 'label' => ['en' => 'Delivered', 'ar' => 'سُلّمت']],
 *         ],
 *     ]];
 * }
 * ```
 *
 * A key starts with the plugin's namespace ({@see \Whity\Sdk\PluginNamespace::slug()})
 * and a dot. A step's `permission` is one of the plugin's own; `customer`,
 * `automatic` and `needs_reason` are as in {@see \Whity\Sdk\States\Step}. The
 * rules are {@see \Whity\Sdk\States\Machine}'s: a plugin only adds, can't skip
 * a step of core's, and a record is never stuck when the plugin is turned off.
 *
 * To refuse a step for a reason of your own, listen to `<event>.transitioning`
 * and throw {@see \Whity\Sdk\Hooks\HookVetoException}.
 *
 * Checked when the plugin loads: an extension with a mistake, or for a kind of
 * record this host doesn't have, is dropped whole with a logged reason, and
 * the plugin keeps loading.
 */
interface StateMachineExtensions
{
    /**
     * @return array<string, array{
     *     states: list<array{key: string, label: array{en: string, ar: string}}>,
     *     steps: list<array{from: string, to: string, label: array{en: string, ar: string}, permission?: string|null, customer?: bool, automatic?: bool, needs_reason?: bool}>
     * }> by subject
     */
    public function getStateMachineExtensions(): array;
}
