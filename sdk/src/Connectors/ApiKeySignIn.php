<?php

declare(strict_types=1);

namespace Whity\Sdk\Connectors;

/**
 * Sign in with what a person types: an API key, and whatever else the product
 * needs to find the account, such as an Odoo address and database (SDK 1.214).
 *
 * Every value is stored encrypted, secret or not, and only
 * {@see Connection::credential()} reads it back. An address a person typed is
 * only ever reached through {@see Connection::http()}, which refuses private
 * and local addresses.
 */
final class ApiKeySignIn
{
    /**
     * @param list<array{key: string, label: array<string, string>, secret?: bool, url?: bool}> $fields
     *        `key` is lowercase letters, digits and `_`; `label` has `en` and `ar`;
     *        `secret` hides it as it is typed; `url` says it is an https address.
     */
    public function __construct(public readonly array $fields)
    {
        if ($fields === []) {
            throw new \InvalidArgumentException('ApiKeySignIn: give at least one field.');
        }
        foreach ($fields as $field) {
            if (preg_match('/^[a-z][a-z0-9_]{0,39}$/', $field['key']) !== 1) {
                throw new \InvalidArgumentException("ApiKeySignIn: field '{$field['key']}' is not 1 to 40 lowercase letters, digits and '_'.");
            }
        }
    }

    /** One secret field called `api_key`, the common case. */
    public static function key(string $en = 'API key', string $ar = 'مفتاح API'): self
    {
        return new self([['key' => 'api_key', 'label' => ['en' => $en, 'ar' => $ar], 'secret' => true]]);
    }
}
