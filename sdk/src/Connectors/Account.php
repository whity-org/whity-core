<?php

declare(strict_types=1);

namespace Whity\Sdk\Connectors;

/** The outside account a sign-in reached (SDK 1.214): a HubSpot portal, an Odoo database. */
final class Account
{
    /** @param string $label what people read, such as the company's name in the other system */
    public function __construct(
        public readonly string $id,
        public readonly string $label,
    ) {
        if ($id === '' || strlen($id) > 255) {
            throw new \InvalidArgumentException('Account: the id is 1 to 255 bytes.');
        }
    }
}
