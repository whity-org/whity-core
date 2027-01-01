<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Settings;

use PHPUnit\Framework\TestCase;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingWhy;

/** #3480: the code of a refused setting is read off the sentence, so the two are held together here. */
final class SettingWhyTest extends TestCase
{
    public function testEveryRefusedValueOfTheRegistryHasACode(): void
    {
        $values = ['', 'x y!', '-1', '99999999999', '1.5', 'maybe', str_repeat('a', 400), 'ftp://x', '7,7', '0', 'a@', '{SEQ', '9999',
            str_repeat('a', 12000), '{}', '[]', '{"a":1}', '["a","a"]', '{"template":"x"}', '{"bakery.order":"x"}', '1,2,3,4', 'a,b,c,d,e,f,g,h,i', 'email,email'];
        $without = [];
        $codes = [];
        foreach (SettingsRegistry::textKeys() as $key) {
            foreach ($values as $value) {
                $sentence = SettingsRegistry::validate($key, $value);
                if ($sentence === null) {
                    continue;
                }
                $why = SettingWhy::of($sentence);
                if ($why === null) {
                    $without[] = $sentence;
                }
                if ($why !== null) {
                    $codes[$why['code']] = true;
                }
            }
        }

        self::assertSame([], $without);
        self::assertGreaterThan(30, count($codes));
    }

    public function testTheCodeCarriesTheNumbersItsWordsNeed(): void
    {
        $of = static fn (string $key, string $value): ?array => SettingWhy::of((string) SettingsRegistry::validate($key, $value));

        self::assertSame(['code' => 'out_of_range', 'min' => 1, 'max' => 65535], $of('mail.smtp.port', '70000'));
        self::assertSame(['code' => 'too_long', 'max' => 120], $of('site_name', str_repeat('a', 400)));
        self::assertSame(['code' => 'percent_high', 'max' => 100], $of('billing.tax_rate_bp', '10001'));
        self::assertSame(['code' => 'too_high', 'max' => 2160], $of('auth.desktop_login_max_hours', '9999'));
        self::assertSame(['code' => 'too_low', 'min' => 1], $of('documents.render_max_pages', '0'));
        self::assertSame(['code' => 'timezone_wrong'], $of('timezone', 'Friday'));
        self::assertSame(['code' => 'page_unknown', 'name' => 'x y!'], $of('navigation.hidden_ids', 'x y!'));
        self::assertSame(['code' => 'name_wrong', 'name' => 'x y!'], $of('documents.routing_notification_channels', 'x y!'));
        self::assertSame(['code' => 'too_many', 'max' => 8], $of('documents.routing_notification_channels', 'a,b,c,d,e,f,g,h,i'));
        self::assertNull(SettingWhy::of('Something a plugin wrote.'));
    }

    public function testTheSentencesStayAsTheyAre(): void
    {
        $sentences = ['timezone' => 'timezone must be a valid IANA time zone identifier.', 'x' => 'Something new.'];

        self::assertSame($sentences + ['reasons' => ['timezone' => ['code' => 'timezone_wrong']]], SettingWhy::details($sentences));
        self::assertSame(['x' => 'Something new.'], SettingWhy::details(['x' => 'Something new.']));
    }
}
