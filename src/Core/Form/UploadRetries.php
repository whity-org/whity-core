<?php

declare(strict_types=1);

namespace Whity\Core\Form;

use Whity\Core\Request;
use Whity\Core\Store\SharedStoreInterface;

/**
 * An upload sent again because its answer never arrived gets the first answer, not a
 * second copy (WHIT-2078).
 *
 * The page names each file it sends with a random id of its own (`X-Upload-Id`, 32
 * hex characters) and keeps it when it tries again. The id finds the earlier upload
 * only for the same form, the same person (or nobody), the same bytes, and while no
 * submission has taken it. Anything else is an ordinary new upload, so an id that is
 * guessed or shared shows nobody a file.
 *
 * What is kept is the upload's row number under a hash of the id, for a day.
 */
final class UploadRetries
{
    private const HEADER = 'X-Upload-Id';
    private const KEPT_SECONDS = 86400;

    public function __construct(
        private readonly SharedStoreInterface $store,
        private readonly FormUploadRepository $uploads,
    ) {
    }

    /**
     * The upload this request already made, or null.
     *
     * @return array{storage_key: string, content_type: string, byte_size: int, checksum_sha256: string, filename: ?string}|null
     */
    public function earlier(Request $request, int $tenantId, int $formId, ?int $profileId, string $bytes): ?array
    {
        $key = self::key($request, $tenantId, $formId, $profileId);
        $id = $key === null ? 0 : $this->store->count($key);

        return $id === 0 ? null : $this->uploads->sentAgain($tenantId, $formId, $profileId, $id, hash('sha256', $bytes));
    }

    public function remember(Request $request, int $tenantId, int $formId, ?int $profileId, int $uploadId): void
    {
        $key = self::key($request, $tenantId, $formId, $profileId);
        if ($key !== null) {
            $this->store->delete($key);
            $this->store->increment($key, self::KEPT_SECONDS, $uploadId);
        }
    }

    private static function key(Request $request, int $tenantId, int $formId, ?int $profileId): ?string
    {
        $id = (string) ($request->getHeader(self::HEADER) ?? '');

        return preg_match('/^[a-f0-9]{32}$/D', $id) === 1
            ? 'formupload:again:' . hash('sha256', $tenantId . ':' . $formId . ':' . ($profileId ?? '-') . ':' . $id)
            : null;
    }
}
