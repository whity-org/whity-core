<?php

declare(strict_types=1);

namespace Whity\Core\Customers;

use Whity\Sdk\Customers\ConsentPurpose;
use Whity\Sdk\Customers\Consents;

/**
 * What a customer can be asked to agree to (WHIT-1593, design section 45 §5.3,
 * §5.4): core's purposes and those of the plugins on in a workspace.
 *
 * `fulfil` is never asked: a vendor gets what it needs for the person's own
 * orders without a consent box, so it is shown as information and can't be
 * given or taken back.
 */
final class ConsentPurposes
{
    /** The version of core's words. A change to them is a new version. */
    public const CORE_VERSION = '2026-12-11';

    /**
     * @param \Closure(int): list<ConsentPurpose> $plugins the purposes of the plugins on in a workspace
     */
    public function __construct(private readonly \Closure $plugins)
    {
    }

    /**
     * Core's purposes, by key.
     *
     * @return array<string, ConsentPurpose>
     */
    public static function core(): array
    {
        return [
            Consents::MARKETING => new ConsentPurpose(
                Consents::MARKETING,
                ['en' => 'Marketing', 'ar' => 'التسويق'],
                [
                    'en' => 'They may keep you as a contact and send you offers and news. Turn it off at any time.',
                    'ar' => 'يمكنهم الاحتفاظ بك جهة اتصال وإرسال العروض والأخبار إليك. يمكنك إيقاف ذلك في أي وقت.',
                ],
                self::CORE_VERSION,
                ConsentPurpose::WORKSPACE,
            ),
            Consents::PROFILE_SHARE => new ConsentPurpose(
                Consents::PROFILE_SHARE,
                ['en' => 'Share my profile with vendors', 'ar' => 'مشاركة ملفي مع التجّار'],
                [
                    'en' => 'The platform may give your name and contact details to its vendors beyond what your orders need.',
                    'ar' => 'يمكن للمنصة أن تعطي اسمك وبيانات التواصل معك لتجّارها بما يتجاوز ما تحتاجه طلباتك.',
                ],
                self::CORE_VERSION,
                ConsentPurpose::PLATFORM,
            ),
        ];
    }

    /**
     * What the person can turn on or off for one workspace.
     *
     * @return array<string, ConsentPurpose>
     */
    public function forWorkspace(int $tenantId): array
    {
        $out = [];
        foreach ([...array_values(self::core()), ...($this->plugins)($tenantId)] as $purpose) {
            if ($purpose->scope === ConsentPurpose::WORKSPACE || $purpose->key() === Consents::MARKETING) {
                $out[$purpose->key()] = $purpose;
            }
        }

        return $out;
    }

    /**
     * What the person can turn on or off for a platform: core's marketing and
     * profile sharing, and the platform purposes of the plugins on in the
     * owner's workspace.
     *
     * @return array<string, ConsentPurpose>
     */
    public function forPlatform(int $ownerTenantId): array
    {
        $out = [];
        foreach ([...array_values(self::core()), ...($this->plugins)($ownerTenantId)] as $purpose) {
            if ($purpose->scope === ConsentPurpose::PLATFORM || $purpose->key() === Consents::MARKETING) {
                $out[$purpose->key()] = $purpose;
            }
        }

        return $out;
    }

    /**
     * A purpose for the screen.
     *
     * @return array{key: string, label: array{en: string, ar: string}, text: array{en: string, ar: string}, version: string}
     */
    public static function present(ConsentPurpose $purpose): array
    {
        return ['key' => $purpose->key(), 'label' => $purpose->label(), 'text' => $purpose->text(), 'version' => $purpose->version];
    }
}
