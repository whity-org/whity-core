<?php

declare(strict_types=1);

namespace Whity\Core\Look;

use PDO;
use Whity\Core\Branding\BrandingService;
use Whity\Core\Privacy\PrivatePeople;
use Whity\Core\Settings\SettingsRegistry as Keys;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Skin\SkinResolver;

/**
 * Who can take part when looks are compared (WHIT-1819): staff, in a workspace
 * without a look of its own. A workspace that looks like itself would show the
 * compared look half and half, or not at all.
 */
final class LookAudience
{
    /** What a workspace sets to look like itself, in the operator's words. */
    private const OWN = [
        'name' => [Keys::SITE_NAME],
        'logo' => [Keys::BRANDING_LOGO_WIDE, Keys::BRANDING_LOGO_WIDE_DARK, Keys::BRANDING_LOGO_SQUARE, Keys::BRANDING_LOGO_SQUARE_DARK, Keys::BRANDING_FAVICON],
        'look' => [Keys::BRANDING_SKIN],
        'theme' => [Keys::BRANDING_THEME, Keys::BRANDING_THEME_OVERRIDES],
        'colour' => [Keys::BRANDING_MAIN_COLOR],
    ];

    public function __construct(
        private readonly PDO $db,
        private readonly SettingsService $settings,
        private readonly BrandingService $branding,
    ) {
    }

    /** Somebody working there: never a customer, and never somebody private. */
    private static function staff(): string
    {
        return "m.kind = 'member' AND m.status = 'active' AND NOT " . PrivatePeople::condition('m.profile_id', 'm.tenant_id');
    }

    public function isStaff(int $tenantId, int $profileId): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM memberships m WHERE m.tenant_id = :tid AND m.profile_id = :pid AND ' . self::staff() . ' LIMIT 1');
        $stmt->execute([':tid' => $tenantId, ':pid' => $profileId]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * What this workspace has set to look like itself; empty when it follows the installation.
     *
     * @return list<string> of name, logo, look, theme and colour
     */
    public function ownLook(int $tenantId): array
    {
        $values = $this->settings->effective($tenantId);
        $installation = trim($this->settings->getGlobal()[Keys::BRANDING_SKIN] ?? '');
        $set = array_filter(
            $this->settings->overriddenKeys($tenantId),
            static fn (string $key): bool => trim($values[$key] ?? '') !== '' && !($key === Keys::BRANDING_SKIN && trim($values[$key]) === $installation)
        );
        // A name or logo its plan doesn't let it show in the app changes nothing on the screen.
        if ($this->branding->keepsProductBrand($tenantId)) {
            $set = array_diff($set, SkinResolver::BRAND);
        }

        return array_keys(array_filter(self::OWN, static fn (array $keys): bool => array_intersect($keys, $set) !== []));
    }

    /**
     * Who would take part, for the operator before the start. A person in two workspaces counts once.
     *
     * @param list<int>|null $tenantIds null for every workspace
     * @return array{workspaces: int, people: int, in_several: int, taking_part: list<array{id: int, name: string, people: int}>, left_out: list<array{id: int, name: string, own: list<string>, people: int}>}
     */
    public function preview(?array $tenantIds): array
    {
        $rows = $this->db->query(
            'SELECT t.id, t.name, m.profile_id FROM tenants t LEFT JOIN memberships m ON m.tenant_id = t.id AND ' . self::staff() . ' WHERE t.id > 0 ORDER BY t.name, t.id'
        );
        $workspaces = [];
        foreach ($rows === false ? [] : $rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id = (int) $row['id'];
            if ($tenantIds !== null && !in_array($id, $tenantIds, true)) {
                continue;
            }
            $workspaces[$id] ??= ['name' => (string) $row['name'], 'people' => []];
            if ($row['profile_id'] !== null) {
                $workspaces[$id]['people'][(int) $row['profile_id']] = true;
            }
        }
        $people = $leftOut = $takingPart = [];
        foreach ($workspaces as $id => $workspace) {
            $own = $this->ownLook($id);
            if ($own !== [] || $workspace['people'] === []) {
                $leftOut[] = ['id' => $id, 'name' => $workspace['name'], 'own' => $own, 'people' => count($workspace['people'])];
                continue;
            }
            $takingPart[] = ['id' => $id, 'name' => $workspace['name'], 'people' => count($workspace['people'])];
            foreach (array_keys($workspace['people']) as $person) {
                $people[$person] = ($people[$person] ?? 0) + 1;
            }
        }

        return ['workspaces' => count($takingPart), 'people' => count($people), 'in_several' => count(array_filter($people, static fn (int $in): bool => $in > 1)), 'taking_part' => $takingPart, 'left_out' => $leftOut];
    }
}
