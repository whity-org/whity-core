<?php

declare(strict_types=1);

namespace Whity\Core\EasyMode;

use InvalidArgumentException;
use PDO;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Easy\EasyMode;

/** The host's {@see EasyMode} (SDK 1.252, WHIT-1820), for the people of the workspace the call runs in. */
final class HostEasyMode implements EasyMode
{
    public function __construct(private readonly PDO $db, private readonly EasyModeStart $start)
    {
    }

    public function of(int $profileId): string
    {
        $tenantId = $this->workspaceOf($profileId);
        if ($tenantId === null) {
            return self::FULL;
        }
        // Profiles is a sanctioned GLOBAL identity table (ADR 0005 §1)
        $stmt = $this->db->prepare('SELECT app_mode FROM profiles WHERE id = ?');
        $stmt->execute([$profileId]);
        $answer = $stmt->fetchColumn();

        return $answer === self::EASY || $answer === self::FULL ? $answer : $this->start->startsWith($profileId, $tenantId);
    }

    public function adopt(int $profileId, string $mode, bool $dontAskAgain = false): bool
    {
        if (!in_array($mode, [self::EASY, self::FULL], true)) {
            throw new InvalidArgumentException('The mode is easy or full.');
        }
        if ($this->workspaceOf($profileId) === null) {
            return false;
        }
        // Profiles is a sanctioned GLOBAL identity table (ADR 0005 §1)
        $sql = 'UPDATE profiles SET app_mode = ?' . ($dontAskAgain ? ', ask_app_mode = FALSE' : '') . ' WHERE id = ? AND app_mode IS NULL';
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$mode, $profileId]);

        return $stmt->rowCount() === 1;
    }

    /** The workspace the call runs in, when the person is in it. */
    private function workspaceOf(int $profileId): ?int
    {
        $tenantId = TenantContext::getTenantId();
        if ($tenantId === null || $tenantId <= 0) {
            return null;
        }
        $stmt = $this->db->prepare("SELECT 1 FROM memberships WHERE tenant_id = :tenant_id AND profile_id = :profile_id AND status = 'active' LIMIT 1");
        $stmt->execute([':tenant_id' => $tenantId, ':profile_id' => $profileId]);

        return $stmt->fetchColumn() === false ? null : $tenantId;
    }
}
