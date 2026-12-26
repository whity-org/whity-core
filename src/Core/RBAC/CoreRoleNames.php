<?php

declare(strict_types=1);

namespace Whity\Core\RBAC;

use Whity\Core\Accounting\AccountingWorkspace;

/**
 * What the roles Whity makes itself are called in each language, beside the
 * names plugins give theirs. For display only: the stored name never changes,
 * and a name the workspace wrote in Translations still wins.
 *
 * The Accountant's description is here too, under its exact text, so one
 * somebody rewrote stays as they wrote it.
 */
final class CoreRoleNames
{
    /** @var array<string, array{en: string, ar: string}> */
    public const ALL = [
        'admin' => ['en' => 'admin', 'ar' => 'مسؤول'],
        'user' => ['en' => 'user', 'ar' => 'عضو'],
        AccountingWorkspace::ACCOUNTANT_ROLE => ['en' => AccountingWorkspace::ACCOUNTANT_ROLE, 'ar' => 'محاسب'],
        AccountingWorkspace::ACCOUNTANT_DESCRIPTION => [
            'en' => AccountingWorkspace::ACCOUNTANT_DESCRIPTION,
            'ar' => 'لمحاسبك: يرى الدفاتر والتقارير، ويرحّل القيود، ويقفل الأشهر. ولا يغيّر إعدادات المحاسبة.',
        ],
    ];
}
