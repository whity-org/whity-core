<?php

declare(strict_types=1);

namespace Whity\Core\Security;

use Whity\Core\Response;

/**
 * A stored secret belongs to the address it was typed for (WHIT-2060). Whoever
 * saves an address beside a stored secret asks here whether it moved, comparing
 * the values that count before and after (defaults included), and then has the
 * secret typed again.
 */
final class SecretAddress
{
    /**
     * Whether any field of the address gets another value. A missing, null and
     * empty value are the same.
     *
     * @param array<string, mixed> $stored What counts now; other fields are ignored.
     * @param array<string, mixed> $asked  The address fields about to be saved.
     */
    public static function moved(array $stored, array $asked): bool
    {
        foreach ($asked as $field => $value) {
            if (($value ?? '') !== ($stored[$field] ?? '')) {
                return true;
            }
        }

        return false;
    }

    /** Whether a connection that was encrypted no longer would be. */
    public static function encryptionDropped(string $before, string $after): bool
    {
        return $before !== 'none' && $after === 'none';
    }

    /** The refusal every address gets when its secret was not typed again. */
    public static function askAgain(string $message, string $field): Response
    {
        return Response::error($message, 422, ['field' => $field]);
    }
}
