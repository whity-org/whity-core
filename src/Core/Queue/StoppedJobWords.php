<?php

declare(strict_types=1);

namespace Whity\Core\Queue;

/**
 * What a stopped job is called for the operator, and what it may have done
 * before it was cut off (WHIT-2033). Kinds only: never a person, an address or
 * the text of a message.
 */
final class StoppedJobWords
{
    /** Counting, reading and cleaning up: a second run does no harm, so it is never shown ({@see AGAIN}). */
    public const NOTHING = 'nothing';
    public const SENT = 'sent';
    public const MONEY = 'money';
    public const OUTSIDE = 'outside';
    public const MADE = 'made';
    /** Each step is whole or not there at all, and a second run skips what is there. */
    public const WHOLE = 'whole';
    public const DELETED = 'deleted';
    public const COPY = 'copy';
    public const UNKNOWN = 'unknown';
    public const FOLLOWS = 'follows';

    /** Before the area of an event ({@see \Whity\Core\Events\FailedEvents}); no job is called so. */
    public const EVENT = '@event.';

    /** Workspaces named in one line; the rest is a number. */
    public const MOST_NAMED = 3;

    /** @var array<string, array{en: string, ar: string}> */
    public const DONE = [
        self::NOTHING => [
            'en' => 'It sends nothing and takes no money. Part of it may be done.',
            'ar' => 'لا ترسل شيئًا ولا تأخذ مالًا. ربما أُنجز جزء منها.',
        ],
        self::SENT => [
            'en' => 'Some people may have got the message already. If it runs again, they may get it twice.',
            'ar' => 'ربما وصلت الرسالة إلى بعض الأشخاص. إن شُغّلت مجددًا فقد تصلهم مرتين.',
        ],
        self::MONEY => [
            'en' => 'Some payments may have been taken, released or refunded already. Look at the payments before you run it again.',
            'ar' => 'ربما سُحبت بعض الدفعات أو أُلغي حجزها أو أُعيدت. راجع المدفوعات قبل تشغيلها مجددًا.',
        ],
        self::OUTSIDE => [
            'en' => 'The other system may have the change already.',
            'ar' => 'ربما وصل التغيير إلى النظام الآخر.',
        ],
        self::MADE => [
            'en' => 'Part of it may be made already. If it runs again, look for doubles.',
            'ar' => 'ربما أُنشئ جزء منها. إن شُغّلت مجددًا فابحث عن المكرر.',
        ],
        self::WHOLE => [
            'en' => 'Part of it may be done already. If it runs again, that part isn’t done twice.',
            'ar' => 'ربما أُنجز جزء منها. إن شُغّلت مجددًا فلن يتكرر ذلك الجزء.',
        ],
        self::DELETED => [
            'en' => 'Part of the data may be deleted already. That can’t be undone.',
            'ar' => 'ربما حُذف جزء من البيانات. لا يمكن التراجع عن ذلك.',
        ],
        self::COPY => [
            'en' => 'The copy isn’t finished. The owner is told within hours, and can ask for a new one.',
            'ar' => 'لم تكتمل النسخة. سيصل المالك إشعار خلال ساعات، ويمكنه طلب نسخة جديدة.',
        ],
        self::FOLLOWS => [
            'en' => 'Part of what follows a change may be done already, such as a message or a new record. If it runs again, that part may be done twice.',
            'ar' => 'ربما أُنجز جزء مما يتبع التغيير، مثل إرسال رسالة أو إنشاء سجل. إن شُغّل مجددًا فقد يتكرر ذلك الجزء.',
        ],
        self::UNKNOWN => [
            'en' => 'We don’t know what it had done. Check the app before you run it again.',
            'ar' => 'لا نعرف ما الذي أنجزته. تحقق من التطبيق قبل تشغيلها مجددًا.',
        ],
    ];

    /**
     * Kinds that run again by themselves when their worker was gone, up to their
     * number of tries. Each one's code was read for WHIT-2033: a second run
     * finds what the first did and leaves it. Not on the list: the operator
     * decides. Add one only after reading what a second run does.
     *
     * The old copies' clean-up tells an owner that a copy failed, once: it notes
     * that before it tells.
     */
    public const AGAIN = [
        'core.agents.decided_secrets',
        'core.agents.held_proposal_sweep',
        'core.auth.sign_in_limits',
        'core.billing.reconcile_access',
        'core.calendar.attendance_auto_mark',
        'core.calendar.booking_hold_expiry',
        'core.calendar.booking_reminder_sweep',
        'core.calendar.busy_check_prune',
        'core.chat.link',
        'core.chat.list_refresh',
        'core.chat.lists_check',
        'core.connectors.due',
        'core.connectors.prune',
        'core.device_events.prune',
        'core.diagnostics.echo',
        'core.errors.prune',
        'core.forms.count_unsent_uploads',
        'core.forms.uploads-sweep',
        'core.goals.count_kpis',
        'core.looks.put_away',
        'core.mcp.call_keys_prune',
        'core.platform.vendor_payments',
        'core.plugins.refresh_store_marks',
        'core.printing.sweep',
        'core.sales.quote_expiry',
        'core.usage.snapshot',
        'core.webhooks.prune',
        'core.workspace.exports-sweep',
        // These reach people, and note it before they do.
        'core.agents.held_proposal',
        'core.calendar.booking_reminder',
        'core.calendar.event_reminder',
        'core.messages.deliver',
        'core.notifications.deliver',
        'core.routes.finalise',
    ];

    /** @var array<string, array{0: string, 1: string, 2: string}> name => English, Arabic, what may be done */
    private const JOBS = [
        'core.account.fresh_start_email' => ['Email about a new start for an account', 'رسالة البداية الجديدة لحساب', self::SENT],
        'core.affiliate.accrue_commissions' => ['Commissions for referrals', 'عمولات الإحالات', self::WHOLE],
        'core.agents.daily_summary' => ['Daily summary of the agents', 'الملخص اليومي للمساعدين', self::SENT],
        'core.agents.held_proposal' => ['Something approved that was to go after its wait', 'ما تمت الموافقة عليه وكان سيُرسل بعد انتظاره', self::WHOLE],
        'core.agents.held_proposal_sweep' => ['Check for approved items that were not done', 'فحص ما تمت الموافقة عليه ولم يُنفَّذ', self::NOTHING],
        'core.agents.decided_secrets' => ['Clean-up of secrets in finished AI app requests', 'تنظيف الأسرار من طلبات تطبيقات الذكاء الاصطناعي المنتهية', self::NOTHING],
        'core.audit.seal' => ['Seal of the activity log', 'ختم سجل النشاط', self::WHOLE],
        'core.auth.sign_in_limits' => ['Sign-ins stopped by a limit, written to the activity log', 'تدوين إيقاف تسجيل الدخول في سجل النشاط', self::NOTHING],
        'core.billing.cash_reminders' => ['Reminders of cash payments', 'التذكير بالدفعات النقدية', self::SENT],
        'core.billing.dunning' => ['Locking of workspaces that haven’t paid', 'إيقاف مساحات العمل غير المدفوعة', self::WHOLE],
        'core.billing.reconcile_access' => ['Check of who has paid access', 'التحقق من الوصول المدفوع', self::NOTHING],
        'core.billing.run' => ['Subscription invoices', 'فواتير الاشتراكات', self::WHOLE],
        'core.billing.sync_device_quantity' => ['Number of devices on a subscription', 'عدد الأجهزة في الاشتراك', self::OUTSIDE],
        'core.calendar.attendance_auto_mark' => ['Attendance marks', 'تسجيل الحضور', self::NOTHING],
        'core.calendar.booking_hold_expiry' => ['Release of unpaid bookings', 'إلغاء الحجوزات غير المدفوعة', self::NOTHING],
        'core.calendar.booking_reminder' => ['Booking reminder', 'تذكير بحجز', self::SENT],
        'core.calendar.booking_reminder_sweep' => ['Check for booking reminders', 'البحث عن تذكيرات الحجوزات', self::NOTHING],
        'core.calendar.busy_check_prune' => ['Clean-up of calendar checks', 'تنظيف فحوص التقويم', self::NOTHING],
        'core.calendar.event_reminder' => ['Event reminder', 'تذكير بموعد', self::SENT],
        'core.chat.invites' => ['Chat invitations', 'دعوات المحادثات', self::SENT],
        'core.chat.later' => ['Chat reminders', 'تذكيرات المحادثات', self::SENT],
        'core.chat.link' => ['Preview of a link in a chat', 'معاينة رابط في محادثة', self::NOTHING],
        'core.chat.list_refresh' => ['Refresh of a chat list', 'تحديث قائمة محادثات', self::NOTHING],
        'core.chat.lists_check' => ['Check of the chat lists', 'فحص قوائم المحادثات', self::NOTHING],
        'core.chat.private_daily' => ['Daily news of private chats', 'الأخبار اليومية للمحادثات الخاصة', self::SENT],
        'core.chat.private_email' => ['Email about private chats', 'رسالة عن المحادثات الخاصة', self::SENT],
        'core.chat.private_keeping' => ['Removal of old private chats', 'حذف المحادثات الخاصة القديمة', self::DELETED],
        'core.chat.private_kept_words' => ['Removal of old words of private chats', 'حذف الكلمات القديمة من المحادثات الخاصة', self::DELETED],
        'core.chat.private_news' => ['News of private chats', 'أخبار المحادثات الخاصة', self::SENT],
        'core.chat.private_push' => ['Notification about private chats', 'إشعار عن المحادثات الخاصة', self::SENT],
        'core.connectors.due' => ['Check for syncs that are due', 'البحث عن المزامنات المستحقة', self::NOTHING],
        'core.connectors.prune' => ['Clean-up of the sync log', 'تنظيف سجل المزامنة', self::NOTHING],
        'core.connectors.sync' => ['Sync with a connected product', 'المزامنة مع منتج متصل', self::OUTSIDE],
        'core.crm.deals_quiet' => ['Notices about quiet deals', 'إشعارات الصفقات الساكنة', self::SENT],
        'core.delegation.stand_in_gone' => ['Notices that a stand-in is gone', 'إشعارات عن نائب لم يعد متاحًا', self::WHOLE],
        'core.device_events.prune' => ['Clean-up of device events', 'تنظيف أحداث الأجهزة', self::NOTHING],
        'core.diagnostics.echo' => ['Test of the queue', 'اختبار قائمة الانتظار', self::NOTHING],
        'core.documents.waiting_for_nobody' => ['Notices about steps nobody can do', 'إشعارات الخطوات التي لا أحد لها', self::SENT],
        'core.documents.late_answers' => ['Notices about late answers', 'إشعارات الردود المتأخرة', self::SENT],
        'core.documents.issue_batch' => ['Making many documents', 'إصدار عدة مستندات', self::WHOLE],
        'core.documents.opinions_sweep' => ['Reminders to give an opinion', 'التذكير بإبداء الرأي', self::SENT],
        'core.documents.waiting_email' => ['Email about documents that wait', 'رسالة عن المستندات المنتظرة', self::SENT],
        'core.error_tracking.notify' => ['Notice about an error', 'إشعار عن خطأ', self::SENT],
        'core.errors.prune' => ['Clean-up of old errors', 'تنظيف الأخطاء القديمة', self::NOTHING],
        'core.forms.count_unsent_uploads' => ['Count of files attached to forms that were never sent', 'عدّ الملفات المرفقة بنماذج لم تُرسل', self::NOTHING],
        'core.forms.uploads-sweep' => ['Clean-up of files attached to forms that were never sent', 'حذف الملفات المرفقة بنماذج لم تُرسل', self::NOTHING],
        'core.forms.unfinished_reminders' => ['Reminders of unfinished forms', 'التذكير بالنماذج غير المكتملة', self::SENT],
        'core.goals.count_kpis' => ['Count for the goals', 'حساب أرقام الأهداف', self::NOTHING],
        'core.goals.daily' => ['Goal reminders', 'تذكيرات الأهداف', self::SENT],
        'core.inventory.lot_expiry' => ['Notices about expiring batches', 'إشعارات الدفعات التي تنتهي صلاحيتها', self::SENT],
        'core.looks.put_away' => ['Clean-up of old previews', 'تنظيف المعاينات القديمة', self::NOTHING],
        'core.loyalty.expiry' => ['Expiry of loyalty points', 'انتهاء نقاط الولاء', self::WHOLE],
        'core.loyalty.wallet' => ['Loyalty cards in phone wallets', 'بطاقات الولاء في محافظ الهواتف', self::OUTSIDE],
        'core.mcp.call_keys_prune' => ['Clean-up of the agents’ call keys', 'تنظيف مفاتيح طلبات المساعدين', self::NOTHING],
        'core.messages.deliver' => ['Message to a customer', 'رسالة إلى عميل', self::SENT],
        'core.messages.notice' => ['Notice that a customer wrote', 'إشعار بأن عميلًا كتب', self::SENT],
        'core.notifications.deliver' => ['Notification', 'إشعار', self::SENT],
        'core.notifications.push_digest' => ['Summary of notifications', 'ملخص الإشعارات', self::SENT],
        'core.payments.sweep' => ['Check of open payments', 'فحص الدفعات المفتوحة', self::MONEY],
        'core.platform.vendor_payments' => ['Check of vendor payments', 'فحص دفعات البائعين', self::NOTHING],
        'core.plugin_automation.run' => ['A workspace’s automation', 'أتمتة في مساحة عمل', self::UNKNOWN],
        'core.plugins.purge_removed' => ['Deletion of a removed app’s data', 'حذف بيانات تطبيق أُزيل', self::DELETED],
        'core.plugins.refresh_store_marks' => ['Refresh of the app store', 'تحديث متجر التطبيقات', self::NOTHING],
        'core.printing.sweep' => ['Clean-up of prints that ran out of time', 'تنظيف ما انتهى وقته من الطباعة', self::NOTHING],
        'core.problem_reports.clean_up' => ['Deletion of old problem reports', 'حذف بلاغات المشاكل القديمة', self::DELETED],
        'core.proposals.monthly' => ['Monthly look at proposal prices', 'المراجعة الشهرية لأسعار العروض', self::WHOLE],
        'core.proposals.projects' => ['Projects from accepted proposals', 'مشاريع العروض المقبولة', self::MADE],
        'core.routes.finalise' => ['Final document of an approval', 'المستند النهائي لموافقة', self::WHOLE],
        'core.sales.quote_expiry' => ['Expiry of quotes', 'انتهاء عروض الأسعار', self::NOTHING],
        'core.storage.delete_unused_files' => ['Deletion of files nothing uses any more', 'حذف الملفات التي لم يعد شيء يستخدمها', self::DELETED],
        'core.usage.snapshot' => ['Count of what is used', 'حساب الاستخدام', self::NOTHING],
        'core.webhooks.prune' => ['Clean-up of the webhook log', 'تنظيف سجل خطافات الويب', self::NOTHING],
        'core.website.request_email' => ['Email about a request from the website', 'رسالة عن طلب من الموقع', self::SENT],
        'core.workspace.deletion_notice' => ['Notice that a workspace is being deleted', 'إشعار بحذف مساحة عمل', self::SENT],
        'core.workspace.export' => ['Copy of a workspace’s data', 'نسخة من بيانات مساحة عمل', self::COPY],
        'core.workspace.exports-sweep' => ['Clean-up of old copies', 'تنظيف النسخ القديمة', self::NOTHING],
        'core.workspace.purge' => ['Deletion of closed workspaces', 'حذف مساحات العمل المغلقة', self::DELETED],
    ];

    /** @var array<string, array{0: string, 1: string}> the first word of an event's name => English, Arabic */
    private const AREAS = [
        'accounting' => ['Accounting', 'المحاسبة'],
        'booking' => ['Bookings', 'الحجوزات'],
        'calendar' => ['Calendar', 'التقويم'],
        'catalogue' => ['Catalogue', 'الكتالوج'],
        'contacts' => ['Contacts', 'جهات الاتصال'],
        'crm' => ['Leads and deals', 'العملاء المحتملون والصفقات'],
        'customer' => ['Customers', 'العملاء'],
        'document' => ['Documents', 'المستندات'],
        'form' => ['Forms', 'النماذج'],
        'inventory' => ['Inventory', 'المخزون'],
        'loyalty' => ['Loyalty', 'الولاء'],
        'ou' => ['Units', 'الوحدات'],
        'payment' => ['Payments', 'المدفوعات'],
        'platform' => ['Vendors', 'البائعون'],
        'proposals' => ['Proposals', 'عروض المشاريع'],
        'referral' => ['Referrals', 'الإحالات'],
        'role' => ['Roles', 'الأدوار'],
        'route' => ['Approvals', 'الموافقات'],
        'sales' => ['Quotes and orders', 'عروض الأسعار والطلبات'],
        'stock' => ['Stock', 'الكميات'],
        'submission' => ['Form answers', 'إجابات النماذج'],
        'tenant' => ['Workspaces', 'مساحات العمل'],
        'time' => ['Time', 'الوقت'],
        'user' => ['People', 'الأشخاص'],
    ];

    /** @return array{label: array{en: string, ar: string}, done: array{en: string, ar: string}} */
    public static function of(string $name): array
    {
        if (str_starts_with($name, self::EVENT)) {
            $area = substr($name, strlen(self::EVENT));
            [$en, $ar] = self::AREAS[$area] ?? ["the app {$area}", "تطبيق {$area}"];

            return ['label' => ['en' => "What follows a change in: {$en}", 'ar' => "ما يتبع تغييرًا في: {$ar}"], 'done' => self::DONE[self::FOLLOWS]];
        }
        $job = self::JOBS[$name] ?? null;
        if ($job !== null) {
            return ['label' => ['en' => $job[0], 'ar' => $job[1]], 'done' => self::DONE[$job[2]]];
        }
        $app = strstr($name, JobRegistry::NAMESPACE_SEPARATOR, true);
        $label = $app === false
            ? ['en' => 'A background job', 'ar' => 'مهمة في الخلفية']
            : ['en' => "A job of the app {$app}", 'ar' => "مهمة من تطبيق {$app}"];

        return ['label' => $label, 'done' => self::DONE[self::UNKNOWN]];
    }

    /**
     * The deletion of closed workspaces says how far it got.
     *
     * @param list<array{name: string, begun: bool, rows: int, files: int, rows_left: ?int, files_left: ?int}> $workspaces
     * @return array{en: string, ar: string}
     */
    public static function deletions(array $workspaces): array
    {
        $en = $ar = [];
        // Around a name of either language, so the numbers beside it keep their place.
        $name = static fn (string $n): string => "\u{2068}{$n}\u{2069}";
        foreach (array_slice($workspaces, 0, self::MOST_NAMED) as $w) {
            $n = $name($w['name']);
            if (!$w['begun']) {
                $en[] = "{$n}: nothing is deleted yet.";
                $ar[] = "{$n}: لم يُحذف شيء بعد.";
                continue;
            }
            [$rowsEn, $rowsAr] = $w['rows_left'] === null ? ['too many to count here', 'أكثر من أن تُعد هنا'] : [$w['rows_left'], $w['rows_left']];
            [$filesEn, $filesAr] = $w['files_left'] === null ? ['not counted yet', 'لم تُعد بعد'] : ["at most {$w['files_left']}", "{$w['files_left']} على الأكثر"];
            $en[] = "{$n}: records deleted: {$w['rows']}, files deleted: at least {$w['files']}. Still there: records: {$rowsEn}, files: {$filesEn}.";
            $ar[] = "{$n}: السجلات المحذوفة: {$w['rows']}، الملفات المحذوفة: {$w['files']} على الأقل. المتبقي: السجلات: {$rowsAr}، الملفات: {$filesAr}.";
        }
        if (($more = count($workspaces) - self::MOST_NAMED) > 0) {
            $en[] = "Other workspaces: {$more}.";
            $ar[] = "ومساحات عمل أخرى عددها {$more}.";
        }
        if ($workspaces === []) {
            return ['en' => 'It has been finished since. Nothing is left to delete.', 'ar' => 'اكتمل الحذف بعد ذلك. لم يبقَ شيء لحذفه.'];
        }
        $en[] = 'If it runs again, it deletes only what is left. What is deleted can’t be brought back.';
        $ar[] = 'إن شُغّلت مجددًا فستحذف المتبقي فقط. لا يمكن استرجاع ما حُذف.';

        return ['en' => implode(' ', $en), 'ar' => implode(' ', $ar)];
    }

    /** Nobody misses anything when it gives up: its next run does it. */
    public static function sendsNothing(string $name): bool
    {
        return (self::JOBS[$name][2] ?? null) === self::NOTHING;
    }

    /**
     * Kinds whose next run makes up for a failed one, or shows that the trouble is
     * over: a failure is shown until one succeeds, not for ever (WHIT-2143). A
     * notification that failed keeps its own record.
     */
    public static function recovers(string $name): bool
    {
        return self::sendsNothing($name) || $name === 'core.notifications.deliver';
    }

    public static function knows(string $name): bool
    {
        return isset(self::JOBS[$name]);
    }
}
