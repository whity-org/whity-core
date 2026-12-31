<?php

declare(strict_types=1);

namespace Whity\Core\Identity;

use PDO;
use Whity\Core\Privacy\PrivatePeople;
use Whity\Core\Storage\PictureMetadata;

/**
 * The picture a person chose for themselves (M.34, WHIT-2301): another pattern,
 * or a photo. Without one, every screen draws the pattern of their id.
 *
 * It is theirs in every workspace, and only they change it. The app redraws a
 * photo as a small square before it is sent; {@see self::photo()} takes nothing
 * larger, and nothing that still carries a camera's notes.
 */
final class PersonPicture
{
    /** The most people asked about at once. */
    public const MAX_ASKED = 100;
    /** Side of a photo in pixels: the largest picture on a screen is 168, twice as sharp on a phone. */
    public const PHOTO_SIDE = 400;
    public const PHOTO_MAX_BYTES = 200_000;

    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * A pattern picked in the app. The start of it is fixed, so nobody can pick
     * the pattern that somebody else has from their id.
     */
    public static function isSeed(string $seed): bool
    {
        return preg_match('/\Aown-[a-z0-9]{6,24}\z/', $seed) === 1;
    }

    /** The photo to keep, or null when it is not a small square JPEG without a camera's notes. */
    public static function photo(string $bytes): ?string
    {
        if ($bytes === '' || strlen($bytes) > self::PHOTO_MAX_BYTES) {
            return null;
        }
        $size = @getimagesizefromstring($bytes);
        if ($size === false || $size[2] !== IMAGETYPE_JPEG || $size[0] !== $size[1] || $size[0] < 1 || $size[0] > self::PHOTO_SIDE) {
            return null;
        }
        $clean = PictureMetadata::strip($bytes);

        // Notes in a place the cleaner does not follow, such as a second picture behind the first.
        return preg_match('/Exif\x00\x00|ns\.adobe\.com\/xap|Photoshop 3\.0/', $clean) === 1 ? null : $clean;
    }

    /** @return array{seed: string|null, photo: string|null} the photo by its version */
    public function of(int $profileId): array
    {
        // person_pictures is a sanctioned GLOBAL table: the person's own, in every workspace.
        $stmt = $this->db->prepare('SELECT seed, photo_version FROM person_pictures WHERE profile_id = ?');
        $stmt->execute([$profileId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return ['seed' => is_array($row) ? $row['seed'] : null, 'photo' => is_array($row) ? $row['photo_version'] : null];
    }

    /** A pattern takes the photo's place. Null goes back to the pattern of their id. */
    public function usePattern(int $profileId, ?string $seed): void
    {
        if ($seed === null) {
            $this->db->prepare('DELETE FROM person_pictures WHERE profile_id = ?')->execute([$profileId]);

            return;
        }
        $this->db->prepare(
            'INSERT INTO person_pictures (profile_id, seed, photo, photo_version, updated_at) VALUES (?, ?, NULL, NULL, NOW())
             ON CONFLICT (profile_id) DO UPDATE SET seed = excluded.seed, photo = NULL, photo_version = NULL, updated_at = excluded.updated_at'
        )->execute([$profileId, $seed]);
    }

    /** @param string $photo what {@see self::photo()} gave */
    public function usePhoto(int $profileId, string $photo): void
    {
        $this->db->prepare(
            'INSERT INTO person_pictures (profile_id, seed, photo, photo_version, updated_at) VALUES (?, NULL, ?, ?, NOW())
             ON CONFLICT (profile_id) DO UPDATE SET photo = excluded.photo, photo_version = excluded.photo_version, updated_at = excluded.updated_at'
        )->execute([$profileId, base64_encode($photo), bin2hex(random_bytes(8))]);
    }

    /** The photo goes; the pattern they had before it is back. */
    public function removePhoto(int $profileId): void
    {
        $this->db->prepare('DELETE FROM person_pictures WHERE profile_id = ? AND seed IS NULL')->execute([$profileId]);
        $this->db->prepare('UPDATE person_pictures SET photo = NULL, photo_version = NULL, updated_at = NOW() WHERE profile_id = ?')
            ->execute([$profileId]);
    }

    /**
     * Those of these people who chose a picture, as far as the viewer may see
     * them: themselves, and for the workspace's own people everybody in it.
     *
     * @param list<int> $profileIds
     * @return list<array{id: int, seed: string|null, photo: string|null}>
     */
    public function chosenBy(array $profileIds, int $viewerId, int $tenantId): array
    {
        $ids = array_values(array_unique(array_filter($profileIds, static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }
        $marks = implode(', ', array_fill(0, count($ids), '?'));
        $stmt = $this->db->prepare(
            "SELECT pp.profile_id, pp.seed, pp.photo_version FROM person_pictures pp
              WHERE pp.profile_id IN ({$marks}) AND (pp.profile_id = ? OR {$this->isInWorkspace($viewerId, $tenantId)})
              ORDER BY pp.profile_id"
        );
        $stmt->execute([...$ids, $viewerId, $tenantId]);

        $chosen = [];
        while (is_array($row = $stmt->fetch(PDO::FETCH_ASSOC))) {
            $chosen[] = ['id' => (int) $row['profile_id'], 'seed' => $row['seed'], 'photo' => $row['photo_version']];
        }

        return $chosen;
    }

    /** Somebody's photo, or null when there is none or it is not the viewer's to see. */
    public function photoFor(int $profileId, int $viewerId, int $tenantId): ?string
    {
        $stmt = $this->db->prepare(
            "SELECT pp.photo FROM person_pictures pp
              WHERE pp.profile_id = ? AND pp.photo IS NOT NULL AND (pp.profile_id = ? OR {$this->isInWorkspace($viewerId, $tenantId)})"
        );
        $stmt->execute([$profileId, $viewerId, $tenantId]);
        $photo = $stmt->fetchColumn();
        $bytes = is_string($photo) ? base64_decode($photo, true) : false;

        return $bytes === false ? null : $bytes;
    }

    /**
     * SQL: the person of `pp` is in the workspace (one bound value, its id).
     * Never true for a customer or a private person (WHIT-1735), who see no
     * list of colleagues either.
     */
    private function isInWorkspace(int $viewerId, int $tenantId): string
    {
        $sees = MemberStanding::activeStaff($this->db, $tenantId, $viewerId) && !PrivatePeople::includes($this->db, $viewerId, $tenantId);

        return 'EXISTS (SELECT 1 FROM memberships m WHERE m.tenant_id = ? AND m.profile_id = pp.profile_id'
            . PrivatePeople::leaveOut('m.profile_id', 'm.tenant_id') . ($sees ? '' : ' AND 1 = 0') . ')';
    }
}
