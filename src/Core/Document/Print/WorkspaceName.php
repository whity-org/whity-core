<?php

declare(strict_types=1);

namespace Whity\Core\Document\Print;

use PDO;
use Whity\Core\i18n\LocalizedText;
use Whity\Core\i18n\LocalizedTexts;

/**
 * A workspace's own name, for a letterhead that has nothing better.
 *
 * The letterhead prints the company name, then the white-label site name. A
 * workspace that has set neither got Whity's default site name, so its invoice
 * said "Whity" at the top. The workspace's own name ("Example Bakery") is the
 * honest fallback: it is what the people issuing the document call it.
 */
final class WorkspaceName
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function of(int $tenantId): ?string
    {
        $stmt = $this->pdo->prepare('SELECT name FROM tenants WHERE id = :id');
        $stmt->execute(['id' => $tenantId]);
        $name = $stmt->fetchColumn();

        return is_string($name) && trim($name) !== '' ? trim($name) : null;
    }

    /**
     * The name in every language it was written in, language => name; empty for
     * a workspace that has none.
     *
     * @return array<string, string>
     */
    public function all(int $tenantId): array
    {
        $stmt = $this->pdo->prepare('SELECT name, name_language FROM tenants WHERE id = :id');
        $stmt->execute(['id' => $tenantId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || trim((string) $row['name']) === '') {
            return [];
        }
        $language = is_string($row['name_language'] ?? null) && $row['name_language'] !== '' ? $row['name_language'] : 'en';

        return LocalizedText::merge(trim((string) $row['name']), $language, (new LocalizedTexts($this->pdo))->forTenants([$tenantId])[$tenantId] ?? []);
    }

    /** The name in the reader's language when the workspace gave one, else as it was first written. */
    public function in(int $tenantId, string $language): ?string
    {
        return $this->all($tenantId)[$language] ?? $this->of($tenantId);
    }
}
