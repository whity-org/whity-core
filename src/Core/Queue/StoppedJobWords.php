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
    /** Counting, reading and cleaning up. */
    public const NOTHING = 'nothing';
    public const SENT = 'sent';
    public const MONEY = 'money';
    public const OUTSIDE = 'outside';
    public const MADE = 'made';
    public const DELETED = 'deleted';
    public const COPY = 'copy';
    public const UNKNOWN = 'unknown';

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
            'en' => 'Some customers may have been charged or reminded already. Check the payments before you run it again.',
            'ar' => 'ربما دفع بعض العملاء أو وصلهم التذكير. تحقق من المدفوعات قبل تشغيلها مجددًا.',
        ],
        self::OUTSIDE => [
            'en' => 'The other system may have the change already.',
            'ar' => 'ربما وصل التغيير إلى النظام الآخر.',
        ],
        self::MADE => [
            'en' => 'Part of it may be made already. If it runs again, look for doubles.',
            'ar' => 'ربما أُنشئ جزء منها. إن شُغّلت مجددًا فابحث عن المكرر.',
        ],
        self::DELETED => [
            'en' => 'Part of the data may be deleted already. That can’t be undone.',
            'ar' => 'ربما حُذف جزء من البيانات. لا يمكن التراجع عن ذلك.',
        ],
        self::COPY => [
            'en' => 'The copy isn’t finished. The owner is told within hours, and can ask for a new one.',
            'ar' => 'لم تكتمل النسخة. سيصل المالك إشعار خلال ساعات، ويمكنه طلب نسخة جديدة.',
        ],
        self::UNKNOWN => [
            'en' => 'We don’t know what it had done. Check the app before you run it again.',
            'ar' => 'لا نعرف ما الذي أنجزته. تحقق من التطبيق قبل تشغيلها مجددًا.',
        ],
    ];

    /** @var array<string, array{0: string, 1: string, 2: string}> name => English, Arabic, what may be done */
    private const JOBS = [
        'core.account.fresh_start_email' => ['Email about a new start for an account', 'رسالة البداية الجديدة لحساب', self::SENT],
        'core.affiliate.accrue_commissions' => ['Commissions for referrals', 'عمولات الإحالات', self::MADE],
        'core.agents.daily_summary' => ['Daily summary of the agents', 'الملخص اليومي للمساعدين', self::SENT],
        'core.audit.seal' => ['Seal of the activity log', 'ختم سجل النشاط', self::MADE],
        'core.billing.cash_reminders' => ['Reminders of cash payments', 'التذكير بالدفعات النقدية', self::SENT],
        'core.billing.dunning' => ['Reminders to pay a subscription', 'التذكير بدفع الاشتراك', self::MONEY],
        'core.billing.reconcile_access' => ['Check of who has paid access', 'التحقق من الوصول المدفوع', self::NOTHING],
        'core.billing.run' => ['Subscription payments', 'دفعات الاشتراكات', self::MONEY],
        'core.billing.sync_device_quantity' => ['Number of devices on a subscription', 'عدد الأجهزة في الاشتراك', self::MONEY],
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
        'core.device_events.prune' => ['Clean-up of device events', 'تنظيف أحداث الأجهزة', self::NOTHING],
        'core.diagnostics.echo' => ['Test of the queue', 'اختبار قائمة الانتظار', self::NOTHING],
        'core.documents.issue_batch' => ['Making many documents', 'إصدار عدة مستندات', self::MADE],
        'core.documents.opinions_sweep' => ['Reminders to give an opinion', 'التذكير بإبداء الرأي', self::SENT],
        'core.documents.waiting_email' => ['Email about documents that wait', 'رسالة عن المستندات المنتظرة', self::SENT],
        'core.error_tracking.notify' => ['Notice about an error', 'إشعار عن خطأ', self::SENT],
        'core.errors.prune' => ['Clean-up of old errors', 'تنظيف الأخطاء القديمة', self::NOTHING],
        'core.forms.unfinished_reminders' => ['Reminders of unfinished forms', 'التذكير بالنماذج غير المكتملة', self::SENT],
        'core.goals.count_kpis' => ['Count for the goals', 'حساب أرقام الأهداف', self::NOTHING],
        'core.goals.daily' => ['Goal reminders', 'تذكيرات الأهداف', self::SENT],
        'core.inventory.lot_expiry' => ['Notices about expiring batches', 'إشعارات الدفعات التي تنتهي صلاحيتها', self::SENT],
        'core.looks.put_away' => ['Clean-up of old previews', 'تنظيف المعاينات القديمة', self::NOTHING],
        'core.loyalty.expiry' => ['Expiry of loyalty points', 'انتهاء نقاط الولاء', self::MADE],
        'core.loyalty.wallet' => ['Loyalty cards in phone wallets', 'بطاقات الولاء في محافظ الهواتف', self::OUTSIDE],
        'core.mcp.call_keys_prune' => ['Clean-up of the agents’ call keys', 'تنظيف مفاتيح طلبات المساعدين', self::NOTHING],
        'core.messages.deliver' => ['Message to a customer', 'رسالة إلى عميل', self::SENT],
        'core.notifications.deliver' => ['Notification', 'إشعار', self::SENT],
        'core.notifications.push_digest' => ['Summary of notifications', 'ملخص الإشعارات', self::SENT],
        'core.payments.sweep' => ['Check of open payments', 'فحص الدفعات المفتوحة', self::MONEY],
        'core.platform.vendor_payments' => ['Check of vendor payments', 'فحص دفعات البائعين', self::NOTHING],
        'core.plugin_automation.run' => ['A workspace’s automation', 'أتمتة في مساحة عمل', self::UNKNOWN],
        'core.plugins.purge_removed' => ['Deletion of a removed app’s data', 'حذف بيانات تطبيق أُزيل', self::DELETED],
        'core.plugins.refresh_store_marks' => ['Refresh of the app store', 'تحديث متجر التطبيقات', self::NOTHING],
        'core.proposals.monthly' => ['Monthly look at proposal prices', 'المراجعة الشهرية لأسعار العروض', self::MADE],
        'core.proposals.projects' => ['Projects from accepted proposals', 'مشاريع العروض المقبولة', self::MADE],
        'core.routes.finalise' => ['Final document of an approval', 'المستند النهائي لموافقة', self::MADE],
        'core.sales.quote_expiry' => ['Expiry of quotes', 'انتهاء عروض الأسعار', self::NOTHING],
        'core.usage.snapshot' => ['Count of what is used', 'حساب الاستخدام', self::NOTHING],
        'core.webhooks.prune' => ['Clean-up of the webhook log', 'تنظيف سجل خطافات الويب', self::NOTHING],
        'core.workspace.deletion_notice' => ['Notice that a workspace is being deleted', 'إشعار بحذف مساحة عمل', self::SENT],
        'core.workspace.export' => ['Copy of a workspace’s data', 'نسخة من بيانات مساحة عمل', self::COPY],
        'core.workspace.exports-sweep' => ['Clean-up of old copies', 'تنظيف النسخ القديمة', self::SENT],
        'core.workspace.purge' => ['Deletion of closed workspaces', 'حذف مساحات العمل المغلقة', self::DELETED],
    ];

    /** @return array{label: array{en: string, ar: string}, done: array{en: string, ar: string}} */
    public static function of(string $name): array
    {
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

    public static function knows(string $name): bool
    {
        return isset(self::JOBS[$name]);
    }
}
