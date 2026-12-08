<?php

declare(strict_types=1);

namespace Whity\Sdk\States;

/**
 * The states one kind of record goes through and the steps between them (SDK
 * 1.195, WHIT-1520, design section 45 §6.4, register MK.10).
 *
 * Core declares a machine per subject (an order, a field job). A plugin adds
 * its own states as a DETOUR on a step core already has
 * ({@see \Whity\Sdk\Contribute\StateMachineExtensions}):
 *
 *     ready → completed                                                  core
 *     ready → delivery.assigned → delivery.on_the_way → completed        with a plugin
 *
 * Three rules keep core's promises whatever a plugin adds:
 *
 * - A plugin only adds. It can't remove or change a state or step of core's,
 *   or use another plugin's.
 * - It can't skip. From a plugin's state a record reaches a core state only
 *   where core itself has a step there from the last core state it was in (its
 *   ANCHOR), or goes back to that one. `placed → delivery.x → completed` is
 *   refused because core has no `placed → completed`.
 * - A record is never stuck. Core's own steps from the anchor stay open while
 *   it is in a plugin's state, also after the plugin is turned off.
 *
 * Immutable, with no database: the host and
 * {@see \Whity\Sdk\Testing\FakeStateMachines} use this same class, so a
 * plugin's tests meet the same rules.
 */
final class Machine
{
    private const KEY = '/^[a-z][a-z0-9_]{0,39}$/D';

    /** @var array<string, State> */
    private readonly array $states;

    /** @var list<Step> */
    private readonly array $steps;

    /**
     * @param string $subject the kind of record, such as `order`
     * @param string $event what its events start with: `order` gives `order.transitioning` and `order.transitioned`
     * @param list<State> $states the first is where a record begins
     * @param list<Step> $steps
     */
    public function __construct(
        public readonly string $subject,
        public readonly string $event,
        array $states,
        array $steps,
    ) {
        $byKey = [];
        foreach ($states as $state) {
            if (isset($byKey[$state->key])) {
                throw new \InvalidArgumentException("{$subject}: the state {$state->key} is there twice");
            }
            $byKey[$state->key] = $state;
        }
        if ($byKey === []) {
            throw new \InvalidArgumentException("{$subject}: needs at least one state");
        }
        $seen = [];
        foreach ($steps as $step) {
            if (!isset($byKey[$step->from], $byKey[$step->to]) || $step->from === $step->to) {
                throw new \InvalidArgumentException("{$subject}: the step {$step->from} to {$step->to} needs two states that exist");
            }
            if (isset($seen["{$step->from} {$step->to}"])) {
                throw new \InvalidArgumentException("{$subject}: the step {$step->from} to {$step->to} is there twice");
            }
            $seen["{$step->from} {$step->to}"] = true;
        }
        $this->states = $byKey;
        $this->steps = $steps;
    }

    /** Where a record begins. */
    public function initial(): string
    {
        return (string) array_key_first($this->states);
    }

    /** @return list<State> */
    public function states(): array
    {
        return array_values($this->states);
    }

    public function state(string $key): ?State
    {
        return $this->states[$key] ?? null;
    }

    /** @return list<Step> */
    public function steps(): array
    {
        return $this->steps;
    }

    /**
     * The steps out of a state.
     *
     * @param string|null $anchor the last core state the record was in; only read when `$state` is a plugin's
     * @return list<Step>
     */
    public function stepsFrom(string $state, ?string $anchor = null): array
    {
        $direct = array_values(array_filter($this->steps, static fn (Step $s): bool => $s->from === $state));
        if (State::pluginOf($state) === null) {
            return $direct;
        }
        $anchor ??= $this->initial();
        $core = [];
        foreach ($this->steps as $step) {
            if ($step->from === $anchor && State::pluginOf($step->to) === null) {
                $core[$step->to] = $step;
            }
        }
        $out = [];
        foreach ($direct as $step) {
            if (State::pluginOf($step->to) !== null || $step->to === $anchor || isset($core[$step->to])) {
                $out[$step->to] = $step;
            }
        }
        foreach ($core as $to => $step) {
            $out[$to] ??= $step->startingAt($state);
        }

        return array_values($out);
    }

    public function step(string $from, string $to, ?string $anchor = null): ?Step
    {
        foreach ($this->stepsFrom($from, $anchor) as $step) {
            if ($step->to === $to) {
                return $step;
            }
        }

        return null;
    }

    /**
     * What is wrong with what a plugin wants to add, in words for its author.
     *
     * @param string $plugin the plugin's namespace ({@see \Whity\Sdk\PluginNamespace::slug()})
     * @param list<string>|null $permissions the plugin's own permissions; null skips that check
     * @return list<string> empty when it can be added
     */
    public function problemsWith(mixed $extension, string $plugin, ?array $permissions = null): array
    {
        if (!is_array($extension)) {
            return ['must be an array with states and steps'];
        }
        $problems = [];
        foreach (array_diff(array_keys($extension), ['states', 'steps']) as $key) {
            $problems[] = "{$key}: unknown key";
        }
        $states = $extension['states'] ?? null;
        $steps = $extension['steps'] ?? null;
        if (!is_array($states) || $states === [] || !is_array($steps) || $steps === []) {
            return [...$problems, 'needs states and steps, at least one of each'];
        }

        $own = [];
        foreach ($states as $i => $state) {
            $key = is_array($state) ? ($state['key'] ?? null) : null;
            if (!is_array($state) || !is_string($key) || !str_starts_with($key, $plugin . '.') || preg_match(self::KEY, substr($key, strlen($plugin) + 1)) !== 1 || strlen($key) > 80) {
                $problems[] = "states[{$i}]: key is {$plugin}. and then lowercase letters, digits and _";
                continue;
            }
            if (isset($own[$key]) || isset($this->states[$key])) {
                $problems[] = "{$key}: there twice";
            }
            $own[$key] = true;
            foreach (array_diff(array_keys($state), ['key', 'label']) as $extra) {
                $problems[] = "{$key}: unknown key {$extra}";
            }
            if (!self::words($state['label'] ?? null)) {
                $problems[] = "{$key}: label needs en and ar, each up to 60 characters";
            }
        }

        $pairs = [];
        foreach ($steps as $i => $step) {
            $from = is_array($step) ? ($step['from'] ?? null) : null;
            $to = is_array($step) ? ($step['to'] ?? null) : null;
            if (!is_array($step) || !is_string($from) || !is_string($to)) {
                $problems[] = "steps[{$i}]: needs from and to";
                continue;
            }
            $name = "{$from} to {$to}";
            foreach ([$from, $to] as $end) {
                if (!isset($own[$end]) && (State::pluginOf($end) !== null || !isset($this->states[$end]))) {
                    $problems[] = "{$name}: {$end} is neither one of core's states for {$this->subject} nor one this plugin adds";
                }
            }
            if (!isset($own[$from]) && !isset($own[$to])) {
                $problems[] = "{$name}: a step between two of core's states is core's to add";
            }
            if ($from === $to || isset($pairs[$name])) {
                $problems[] = "{$name}: goes nowhere, or is there twice";
            }
            $pairs[$name] = [$from, $to];
            foreach (array_diff(array_keys($step), ['from', 'to', 'label', 'permission', 'customer', 'automatic', 'needs_reason']) as $extra) {
                $problems[] = "{$name}: unknown key {$extra}";
            }
            if (!self::words($step['label'] ?? null)) {
                $problems[] = "{$name}: label needs en and ar, each up to 60 characters";
            }
            foreach (['customer', 'automatic', 'needs_reason'] as $flag) {
                if (!is_bool($step[$flag] ?? false)) {
                    $problems[] = "{$name}: {$flag} is true or false";
                }
            }
            $permission = $step['permission'] ?? null;
            if ($permission !== null && (!is_string($permission) || ($permissions !== null && !in_array($permission, $permissions, true)))) {
                $problems[] = "{$name}: permission is one of the plugin's own";
            }
            if ($permission === null && ($step['customer'] ?? false) !== true && ($step['automatic'] ?? false) !== true) {
                $problems[] = "{$name}: nobody may take it; give it a permission, customer or automatic";
            }
        }

        return $problems !== [] ? $problems : $this->detourProblems(array_map('strval', array_keys($own)), array_values($pairs));
    }

    /**
     * This machine with a plugin's states and steps added.
     *
     * @param array<string, mixed> $extension as {@see \Whity\Sdk\Contribute\StateMachineExtensions} declares it
     * @param list<string>|null $permissions
     * @throws \InvalidArgumentException with every problem, when it can't be added
     */
    public function extendedBy(array $extension, string $plugin, ?array $permissions = null): self
    {
        $problems = $this->problemsWith($extension, $plugin, $permissions);
        if ($problems !== []) {
            throw new \InvalidArgumentException("{$this->subject}: " . implode('; ', $problems));
        }
        /** @var array{states: list<array{key: string, label: array{en: string, ar: string}}>, steps: list<array{from: string, to: string, label: array{en: string, ar: string}, permission?: ?string, customer?: bool, automatic?: bool, needs_reason?: bool}>} $extension */
        $states = $this->states();
        foreach ($extension['states'] as $state) {
            $states[] = new State($state['key'], self::trimmed($state['label']));
        }
        $steps = $this->steps;
        foreach ($extension['steps'] as $step) {
            $steps[] = new Step(
                $step['from'],
                $step['to'],
                self::trimmed($step['label']),
                $step['permission'] ?? null,
                $step['customer'] ?? false,
                $step['automatic'] ?? false,
                $step['needs_reason'] ?? false,
            );
        }

        return new self($this->subject, $this->event, $states, $steps);
    }

    /** @return array{subject: string, states: list<array{key: string, label: array{en: string, ar: string}, kind: string}>, steps: list<array{from: string, to: string, label: array{en: string, ar: string}, permission: ?string, customer: bool, automatic: bool, needs_reason: bool}>} */
    public function toArray(): array
    {
        return [
            'subject' => $this->subject,
            'states' => array_map(static fn (State $s): array => $s->toArray(), $this->states()),
            'steps' => array_map(static fn (Step $s): array => $s->toArray(), $this->steps),
        ];
    }

    /**
     * Every new state can be reached, and every way back into core's states is
     * one core has from where the detour began.
     *
     * @param list<string> $own
     * @param list<array{0: string, 1: string}> $steps
     * @return list<string>
     */
    private function detourProblems(array $own, array $steps): array
    {
        // The core states a detour through each new state can begin at.
        $begins = array_fill_keys($own, []);
        do {
            $changed = false;
            foreach ($steps as [$from, $to]) {
                if (!isset($begins[$to])) {
                    continue;
                }
                $add = $begins[$from] ?? [$from => true];
                if (array_diff_key($add, $begins[$to]) !== []) {
                    $begins[$to] += $add;
                    $changed = true;
                }
            }
        } while ($changed);

        $problems = [];
        foreach ($begins as $state => $from) {
            if ($from === []) {
                $problems[] = "{$state}: no step leads to it";
            }
        }
        foreach ($steps as [$from, $to]) {
            if (!isset($begins[$from]) || isset($begins[$to]) || $begins[$from] === []) {
                continue;
            }
            $possible = false;
            foreach (array_keys($begins[$from]) as $anchor) {
                $possible = $possible || $anchor === $to || $this->step($anchor, $to) !== null;
            }
            if (!$possible) {
                $problems[] = "{$from} to {$to}: core has no step to {$to} from " . implode(' or ', array_keys($begins[$from]));
            }
        }

        return $problems;
    }

    /**
     * @param array{en: string, ar: string} $label
     * @return array{en: string, ar: string}
     */
    private static function trimmed(array $label): array
    {
        return ['en' => trim($label['en']), 'ar' => trim($label['ar'])];
    }

    private static function words(mixed $label): bool
    {
        foreach (['en', 'ar'] as $language) {
            $text = is_array($label) ? ($label[$language] ?? null) : null;
            if (!is_string($text) || trim($text) === '' || mb_strlen($text) > 60) {
                return false;
            }
        }

        return true;
    }
}
