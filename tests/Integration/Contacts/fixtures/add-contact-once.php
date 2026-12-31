<?php

declare(strict_types=1);

/**
 * One request adding a supplier unless its code is taken, on its own connection,
 * for the race in PluginContactsRealEngineTest. Prints the contact's id.
 *
 *   php add-contact-once.php <dsn> <user> <password> <schema> <start> <transaction: 0|1>
 */

use Whity\Core\Contacts\ContactFieldProvider;
use Whity\Core\Contacts\ContactRepository;
use Whity\Core\Contacts\ContactService;
use Whity\Core\Contacts\ContactTags;
use Whity\Core\Contacts\HostContacts;
use Whity\Core\CustomFields\CustomFieldRecordType;
use Whity\Core\CustomFields\CustomFieldRecordTypes;
use Whity\Core\CustomFields\CustomFieldRepository;
use Whity\Core\CustomFields\CustomFieldService;

require dirname(__DIR__, 4) . '/vendor/autoload.php';

[, $dsn, $user, $password, $schema, $start, $inTransaction] = $argv;
$pdo = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('SET search_path TO "' . str_replace('"', '""', $schema) . '", public');

$repo = new ContactRepository($pdo);
$types = new CustomFieldRecordTypes();
$types->register(new CustomFieldRecordType('contact', 'Contacts', 'جهات الاتصال', 'contacts:read', 'contacts:write',
    static fn (int $t, int $id): bool => $repo->find($t, $id) !== null, ContactFieldProvider::reservedKeys()));
$fields = new CustomFieldService($pdo, new CustomFieldRepository($pdo), $types);
$tags = new ContactTags($pdo);
$contacts = new HostContacts(new ContactService($repo, $tags, $fields), $repo, $tags, $fields, static fn (): bool => true);

// Everybody at the same moment.
time_sleep_until(max(microtime(true) + 0.001, (float) $start));
if ($inTransaction === '1') {
    $pdo->beginTransaction();
}
$contact = $contacts->createUnlessExists(1, [
    'name' => 'Example Components', 'is_supplier' => true, 'fields' => ['northwind.supplier_code' => 'DK-' . $inTransaction],
], 'northwind.supplier_code', 11);
if ($inTransaction === '1') {
    usleep(50_000);
    $pdo->commit();
}
echo $contact->id;
