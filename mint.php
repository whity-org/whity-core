<?php
// Test copy only: a person signed in by a provider who belongs to no workspace, without a real provider.
require '/app/vendor/autoload.php';
$e = getenv(); $email = $argv[1];
$db = new PDO("pgsql:host={$e['DB_HOST']};port={$e['DB_PORT']};dbname={$e['DB_NAME']}", $e['DB_USER'], $e['DB_PASSWORD'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec("INSERT INTO identity_providers (tenant_id, provider_key, display_name, client_id, issuer) VALUES (0,'walk','Walk','walk','https://id.example.test') ON CONFLICT DO NOTHING");
$provider = (int) $db->query("SELECT id FROM identity_providers WHERE tenant_id = 0 AND provider_key = 'walk'")->fetchColumn();
$s = $db->prepare("INSERT INTO profiles (display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at) VALUES ('Walk Person', '', false, 0, 0, NOW(), NOW()) RETURNING id"); $s->execute(); $id = (int) $s->fetchColumn();
$db->prepare('INSERT INTO profile_emails (profile_id, email, verified, is_primary, created_at) VALUES (?, ?, true, true, NOW())')->execute([$id, $email]);
echo (new Whity\Auth\JwtParser($e['JWT_SECRET']))->create(['profile_id' => $id, 'email' => $email, 'provider_id' => $provider], 900, 'workspace_setup');
