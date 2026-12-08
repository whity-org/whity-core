<?php

declare(strict_types=1);

namespace Whity\Core\Proposals\Host;

use Whity\Core\Proposals\Calibration as CoreCalibration;
use Whity\Core\Proposals\ProposalsRejectedException;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Proposals\Calibration;
use Whity\Sdk\Proposals\ProposalsRejected;

/** Calibration for plugins (SDK 1.188, WHIT-1484), in the workspace the call runs in, read on every call and never kept. */
final class HostCalibration implements Calibration
{
    public function __construct(private readonly CoreCalibration $calibration)
    {
    }

    public function options(?int $catalogId = null): array
    {
        return $this->calibration->options(self::tenant(), $catalogId);
    }

    public function project(int $proposalId): array
    {
        try {
            return $this->calibration->project(self::tenant(), $proposalId);
        } catch (ProposalsRejectedException $e) {
            throw new ProposalsRejected($e->clientMessage, $e->status, null, $e->status === 404 ? ProposalsRejected::NOT_FOUND : ProposalsRejected::INVALID);
        }
    }

    private static function tenant(): int
    {
        $id = TenantContext::getTenantId();
        if ($id === null || $id <= 0) {
            throw new ProposalsRejected('Proposals need a workspace, and this call has none.', 403, null, ProposalsRejected::NO_WORKSPACE);
        }

        return $id;
    }
}
