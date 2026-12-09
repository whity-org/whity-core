<?php

declare(strict_types=1);

namespace Whity\Sdk\Testing;

use Whity\Sdk\Catalogue\AddOn;
use Whity\Sdk\Catalogue\AddOnGroup;
use Whity\Sdk\Catalogue\AddOnGroups;
use Whity\Sdk\Catalogue\CatalogueRejected;

/**
 * The workspace's add-on groups, in memory, for a plugin's tests (SDK 1.208,
 * WHIT-1578). It checks the choices and their limits as the host does; it
 * doesn't check who acts or look at stock. Hand it to
 * {@see FakeListings::useAddOnGroups()} so a listing's `addon_group_ids` turn
 * into its add-ons.
 */
final class FakeAddOnGroups implements AddOnGroups
{
    /** @var array<int, AddOnGroup> */
    private array $groups = [];
    private int $lastGroup = 0;
    private int $lastChoice = 0;

    public function __construct(private readonly string $currency = 'USD')
    {
    }

    public function list(): array
    {
        $groups = array_values($this->groups);
        $named = static fn (AddOnGroup $g): string => $g->name['en'] ?? (string) current($g->name);
        usort($groups, static fn (AddOnGroup $a, AddOnGroup $b): int => [$named($a), $a->id] <=> [$named($b), $b->id]);

        return $groups;
    }

    public function get(int $groupId): ?AddOnGroup
    {
        return $this->groups[$groupId] ?? null;
    }

    public function create(array $data, int $actingProfileId): AddOnGroup
    {
        $name = FakeCatalogueText::of($data['name'] ?? null, 'name');
        $choices = $this->choices($data['choices'] ?? null, []);
        [$min, $max] = self::limits($data, 0, null, count($choices));
        $id = ++$this->lastGroup;

        return $this->groups[$id] = new AddOnGroup($id, $name, $this->currency, $min, $max, $choices);
    }

    public function update(int $groupId, array $changes, int $actingProfileId): AddOnGroup
    {
        $old = $this->groups[$groupId] ?? throw new CatalogueRejected('Add-ons not found', 404, null, CatalogueRejected::NOT_FOUND);
        $name = array_key_exists('name', $changes) ? FakeCatalogueText::of($changes['name'], 'name') : $old->name;
        $choices = array_key_exists('choices', $changes) ? $this->choices($changes['choices'], $old->choices) : $old->choices;
        [$min, $max] = self::limits($changes, $old->minChoices, $old->maxChoices, count($choices));

        return $this->groups[$groupId] = new AddOnGroup($groupId, $name, $old->currency, $min, $max, $choices, $old->usedBy);
    }

    public function delete(int $groupId, int $actingProfileId): void
    {
        if (!isset($this->groups[$groupId])) {
            throw new CatalogueRejected('Add-ons not found', 404, null, CatalogueRejected::NOT_FOUND);
        }
        unset($this->groups[$groupId]);
    }

    /**
     * @param list<AddOn> $had
     * @return list<AddOn>
     */
    private function choices(mixed $raw, array $had): array
    {
        if (!is_array($raw) || !array_is_list($raw) || $raw === [] || count($raw) > self::MAX_CHOICES) {
            throw new CatalogueRejected('choices is a list of 1 to ' . self::MAX_CHOICES, 422, 'choices');
        }
        $known = [];
        foreach ($had as $c) {
            $known[$c->id] = true;
        }
        $out = [];
        $seen = [];
        foreach ($raw as $c) {
            if (!is_array($c)) {
                throw new CatalogueRejected('Each choice is an object with a name', 422, 'choices');
            }
            $id = $c['id'] ?? null;
            if ($id !== null && (!isset($known[$id]) || isset($seen[$id]))) {
                throw new CatalogueRejected('A choice with an id is one this group has, once', 422, 'choices');
            }
            $price = $c['price_minor'] ?? 0;
            $default = $c['is_default'] ?? false;
            $available = $c['available'] ?? true;
            if (!is_int($price) || $price < 0) {
                throw new CatalogueRejected('price_minor is a whole number from 0', 422, 'choices');
            }
            if (!is_bool($default) || !is_bool($available)) {
                throw new CatalogueRejected('is_default and available are true or false', 422, 'choices');
            }
            $variant = $c['variant_id'] ?? null;
            $quantity = $variant === null ? null : (string) ($c['variant_quantity'] ?? '1');
            $id ??= ++$this->lastChoice;
            $seen[$id] = true;
            $out[] = new AddOn($id, FakeCatalogueText::of($c['name'] ?? null, 'choices'), $price, is_int($variant) ? $variant : null, $quantity, $default, $available);
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $input
     * @return array{0: int, 1: ?int}
     */
    private static function limits(array $input, int $min, ?int $max, int $choices): array
    {
        $min = $input['min_choices'] ?? $min;
        $max = array_key_exists('max_choices', $input) ? $input['max_choices'] : $max;
        if (!is_int($min) || $min < 0 || $min > $choices) {
            throw new CatalogueRejected('min_choices is from 0 to how many choices there are', 422, 'min_choices');
        }
        if ($max !== null && (!is_int($max) || $max < max(1, $min))) {
            throw new CatalogueRejected('max_choices is at least 1 and not less than min_choices; leave it out for no limit', 422, 'max_choices');
        }

        return [$min, $max];
    }
}
