<?php

declare(strict_types=1);

namespace Tests\Core\Audit;

use PHPUnit\Framework\TestCase;
use Whity\Core\Audit\SecretFields;

/** What counts as a secret field, in the log, on a card and in an export (WHIT-2052). */
final class SecretFieldsTest extends TestCase
{
    public function testTheNamesThatAreSecretAndTheOnesThatOnlyLookIt(): void
    {
        foreach (['password', 'smtpPassword', 'smtp_pass', 'client_secret', 'access_token', 'bot-token', 'credentials', 'API key', 'apiKey', 'private_key', 'signing_key', 'password_hash', 'otp', 'backup_code', 'backupCodes', 'totp_code', 'Verification code', 'gift_card_code'] as $name) {
            self::assertTrue(SecretFields::isSecret($name), $name);
        }
        foreach (['code', 'currency_code', 'currencyCode', 'reason_code', 'country_code', 'postal_code', 'secretary', 'hashtag', 'credentials_revoked', 'shipping', 'public_key', 'idempotency_key', 'passenger', 'name', 'العنوان'] as $name) {
            self::assertFalse(SecretFields::isSecret($name), $name);
        }
    }

    public function testValuesAreCoveredHoweverDeepAndInsideText(): void
    {
        $covered = SecretFields::cover([
            'name'     => 'Main mailbox',
            'config'   => ['host' => 'mail.example.test', 'list' => [['api_key' => 'made-up']]],
            'body'     => '{"client_secret":"made-up","currency_code":"JOD"}',
            'sending'  => '{not json',
            'smtp_pwd' => ['made-up'],
            'token'    => null,
            'password' => '',
            'value'    => 'made-up',
        ], ['value']);

        self::assertStringNotContainsString('made-up', (string) json_encode($covered));
        self::assertSame('mail.example.test', $covered['config']['host']);
        self::assertSame('{"client_secret":"•••","currency_code":"JOD"}', $covered['body']);
        self::assertSame('{not json', $covered['sending']);
        self::assertNull($covered['token'], 'nothing there is nothing to cover');
        self::assertSame('', $covered['password']);
    }

    public function testAPreviewsRowsAreCoveredByTheirName(): void
    {
        self::assertSame(
            [['label' => 'API key', 'before' => '•••', 'after' => '•••'], ['field' => 'name', 'after' => 'Main']],
            SecretFields::coverRows([['label' => 'API key', 'before' => 'old', 'after' => 'new'], ['field' => 'name', 'after' => 'Main']]),
        );
        self::assertSame(['kind' => 'impact', 'hash' => 'abc'], SecretFields::coverRows(['kind' => 'impact', 'hash' => 'abc']), 'a plan core wrote stays whole');
    }

    public function testAnOperationsOwnDescriptionCounts(): void
    {
        self::assertSame(['value', 'pin_text'], SecretFields::markedIn(['type' => 'object', 'properties' => [
            'value' => ['type' => 'string', 'writeOnly' => true],
            'name'  => ['type' => 'string'],
            'extra' => ['type' => 'object', 'properties' => ['pin_text' => ['type' => 'string', 'format' => 'password']]],
        ]]));
    }

    public function testTheLogNamesOnlyTheOperationsOwnFieldsAndCountsTheRest(): void
    {
        $schema = ['type' => 'object', 'properties' => [
            'name'  => ['type' => 'string'],
            'to'    => ['type' => 'array', 'items' => ['type' => 'string']],
            'lines' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['quantity' => ['type' => 'integer']]]],
            'where' => ['anyOf' => [['type' => 'string'], ['type' => 'object', 'properties' => ['city' => ['type' => 'string']]]]],
            'free'  => ['type' => 'object'],
        ]];
        $sent = SecretFields::sent([
            'name' => 'Lina', 'to' => ['lina@example.test'],
            'lines' => [['quantity' => 1], ['quantity' => 2, 'made_up' => 3]],
            'where' => ['city' => 'Amman'],
            'free' => ['lina@example.test' => 1, 'plausible_name' => 1],
            '0791234567' => 1, 'made_up_too' => ['name' => 'x'],
        ], $schema);

        self::assertSame(['fields' => ['name', 'to', 'lines', 'lines.quantity', 'where', 'where.city', 'free'], 'other_fields' => 5], $sent);
        self::assertSame(['fields' => []], SecretFields::sent([], $schema));
        self::assertSame(['fields' => [], 'other_fields' => 1], SecretFields::sent(['name' => 1], []), 'an operation that declares nothing');
    }
}
