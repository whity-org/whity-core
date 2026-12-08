<?php

declare(strict_types=1);

namespace Whity\Sdk\Testing;

use Whity\Sdk\Catalogue\CatalogueRejected;
use Whity\Sdk\Catalogue\Section;
use Whity\Sdk\Catalogue\Sections;

/**
 * The menu's sections, in memory, for a plugin's tests (SDK 1.208,
 * WHIT-1578). It keeps them in order as the host does; it doesn't check who
 * acts, and `listingCount` is what {@see self::count()} was told.
 */
final class FakeSections implements Sections
{
    /** @var list<array{id: int, name: array<string, string>}> in order */
    private array $sections = [];
    /** @var array<int, int> */
    private array $counts = [];
    private int $lastId = 0;

    /** How many listings a section has, for a test that reads `listingCount`. */
    public function count(int $sectionId, int $listings): self
    {
        $this->counts[$sectionId] = $listings;

        return $this;
    }

    public function list(): array
    {
        $out = [];
        foreach ($this->sections as $at => $s) {
            $out[] = new Section($s['id'], $s['name'], $at, $this->counts[$s['id']] ?? 0);
        }

        return $out;
    }

    public function get(int $sectionId): ?Section
    {
        foreach ($this->list() as $section) {
            if ($section->id === $sectionId) {
                return $section;
            }
        }

        return null;
    }

    public function create(array $data, int $actingProfileId): Section
    {
        $this->sections[] = ['id' => ++$this->lastId, 'name' => FakeCatalogueText::of($data['name'] ?? null, 'name')];

        return $this->get($this->lastId) ?? throw new \LogicException('just added');
    }

    public function update(int $sectionId, array $changes, int $actingProfileId): Section
    {
        $at = $this->at($sectionId);
        if (array_key_exists('name', $changes)) {
            $this->sections[$at]['name'] = FakeCatalogueText::of($changes['name'], 'name');
        }
        if (array_key_exists('position', $changes)) {
            $to = $changes['position'];
            if (!is_int($to) || $to < 0) {
                throw new CatalogueRejected('position is a whole number from 0', 422, 'position');
            }
            [$moved] = array_splice($this->sections, $at, 1);
            array_splice($this->sections, min($to, count($this->sections)), 0, [$moved]);
        }

        return $this->get($sectionId) ?? throw new \LogicException('just changed');
    }

    public function delete(int $sectionId, int $actingProfileId): void
    {
        array_splice($this->sections, $this->at($sectionId), 1);
        unset($this->counts[$sectionId]);
    }

    private function at(int $sectionId): int
    {
        foreach ($this->sections as $at => $s) {
            if ($s['id'] === $sectionId) {
                return $at;
            }
        }

        throw new CatalogueRejected('Section not found', 404, null, CatalogueRejected::NOT_FOUND);
    }
}
