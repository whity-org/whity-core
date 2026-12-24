<?php

declare(strict_types=1);

namespace Whity\Core\Branding;

use PDO;
use Whity\Core\i18n\LocalizedTexts;

/**
 * What a phone or desktop app needs, beyond the web's branding, to dress
 * itself in a workspace's brand before anyone signs in (WHIT-1597):
 *
 * - `names`: the name per language, `{"en": "Example Bakery", "ar": "…"}`;
 * - `nameLanguage`: the language the original name is written in;
 * - `iconUrl`, `iconDarkUrl`: the square logo for an app icon, light and dark
 *   (the favicon when there is no square logo);
 * - `handle`: the workspace's @handle, or null for the instance itself.
 *
 * The name follows the public pages' rule ({@see BrandingService::forPublicPage()}):
 * the workspace's own product name when it set one, else the workspace's name
 * with its other-language names (#821), never the instance's. The instance
 * itself (tenant 0) has its product name in its main language.
 *
 * Only what the workspace's public pages already show anyone. Holds no
 * request state.
 */
final class AppBrandingFields
{
    public function __construct(
        private readonly PDO $db,
        private readonly BrandingService $branding,
    ) {
    }

    /**
     * @return array{names: array<string, string>, nameLanguage: string, iconUrl: ?string, iconDarkUrl: ?string, handle: ?string}
     */
    public function for(int $tenantId, Branding $effective): array
    {
        $icon = $effective->logoSquareUrl ?? $effective->faviconUrl;
        $iconDark = $effective->logoSquareDarkUrl ?? $icon;
        $mainLanguage = $this->branding->mainLanguage($tenantId);

        $tenant = $tenantId === 0 ? null : $this->tenant($tenantId);
        if ($tenant === null && $effective->skinNames() !== null) {
            // The product's name from its skin, which has one for each language.
            $names = $effective->skinNames();
            $language = 'en';
        } elseif ($tenant === null || $this->branding->hasOwnSiteName($tenantId)) {
            $names = [$mainLanguage => $effective->siteName];
            $language = $mainLanguage;
        } else {
            $language = $tenant['name_language'];
            $names = [$language => $tenant['name']]
                + ((new LocalizedTexts($this->db))->forTenants([$tenantId])[$tenantId] ?? []);
            ksort($names);
        }

        return [
            'names' => $names,
            'nameLanguage' => $language,
            'iconUrl' => $icon,
            'iconDarkUrl' => $iconDark,
            'handle' => $tenant['slug'] ?? null,
        ];
    }

    /** @return array{name: string, name_language: string, slug: ?string}|null */
    private function tenant(int $tenantId): ?array
    {
        // Tenants registry lookup by id: the name, its language and the handle,
        // which the workspace's public pages already show.
        $stmt = $this->db->prepare('SELECT name, name_language, slug FROM tenants WHERE id = :id');
        $stmt->execute([':id' => $tenantId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        $language = is_string($row['name_language'] ?? null) && $row['name_language'] !== '' ? $row['name_language'] : 'en';
        $slug = is_string($row['slug'] ?? null) && $row['slug'] !== '' ? $row['slug'] : null;

        return ['name' => (string) $row['name'], 'name_language' => $language, 'slug' => $slug];
    }
}
