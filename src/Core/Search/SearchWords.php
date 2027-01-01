<?php

declare(strict_types=1);

namespace Whity\Core\Search;

use Whity\Core\Text\SearchText;

/**
 * Everyday words that mean the same thing, in English and Arabic (WHIT-2300).
 *
 * A search for one word of a line finds a record that holds another. Some lines
 * also name a kind of record or a state it can be in. Keep it to plain office
 * words: names, products and a trade's own terms belong to the workspace.
 */
final class SearchWords
{
    /** The search `type` a word names. */
    private const TYPES = [
        'document' => ['document', 'documents', 'paper', 'papers', 'مستند', 'مستندات', 'وثيقة', 'وثائق'],
        'form'     => ['form', 'forms', 'نموذج', 'نماذج', 'استمارة', 'استمارات'],
        'person'   => ['person', 'people', 'colleague', 'user', 'شخص', 'زميل', 'مستخدم'],
        'ou'       => ['unit', 'department', 'team', 'branch', 'قسم', 'أقسام', 'وحدة', 'فريق', 'فرع'],
        'item'     => ['item', 'items', 'product', 'products', 'stock', 'صنف', 'أصناف', 'منتج', 'منتجات', 'مخزون'],
        'deal'     => ['deal', 'deals', 'opportunity', 'صفقة', 'صفقات', 'فرصة'],
        'lead'     => ['lead', 'leads', 'enquiry', 'inquiry', 'استفسار'],
        'contact'  => ['contact', 'contacts', 'customer', 'customers', 'client', 'clients', 'زبون', 'زبائن', 'عميل', 'عملاء'],
        'invoice'  => ['invoice', 'invoices', 'bill', 'bills', 'inv', 'فاتورة', 'فواتير'],
        'bill'     => ['bill', 'bills', 'فاتورة', 'فواتير'],
        'quote'    => ['quote', 'quotes', 'quotation', 'estimate', 'offer', 'عرض سعر', 'عروض أسعار', 'عرض', 'عروض'],
        'booking'  => ['booking', 'bookings', 'appointment', 'appointments', 'meeting', 'reservation', 'موعد', 'مواعيد', 'حجز', 'حجوزات'],
        'message'  => ['message', 'messages', 'chat', 'رسالة', 'رسائل', 'محادثة', 'محادثات'],
        'chat'     => ['message', 'messages', 'chat', 'رسالة', 'رسائل', 'محادثة', 'محادثات', 'دردشة'],
    ];

    /** The states a source can say its record is in ({@see SearchableRecords::$states}). */
    private const STATES = [
        'unpaid'    => ['unpaid', 'not paid', 'owes', 'owed', 'outstanding', 'غير مدفوعة', 'غير مدفوع', 'لم تدفع', 'غير مسددة', 'مستحقة'],
        'overdue'   => ['overdue', 'late payment', 'past due', 'متأخرة', 'متأخرة الدفع'],
        'paid'      => ['paid', 'settled', 'مدفوعة', 'مدفوع', 'مسددة'],
        'draft'     => ['draft', 'drafts', 'unfinished', 'مسودة', 'مسودات'],
        'waiting'   => ['waiting', 'pending', 'no answer yet', 'waiting for an answer', 'waiting for answer', 'بانتظار الرد', 'بانتظار', 'قيد الانتظار', 'معلق', 'معلقة'],
        'accepted'  => ['accepted', 'approved', 'مقبول', 'مقبولة', 'موافق عليه'],
        'declined'  => ['declined', 'rejected', 'refused', 'مرفوض', 'مرفوضة'],
        'cancelled' => ['cancelled', 'canceled', 'ملغى', 'ملغي', 'ملغاة'],
        'won'       => ['won', 'رابحة', 'ناجحة'],
        'lost'      => ['lost', 'خاسرة'],
        'open'      => ['open', 'مفتوح', 'مفتوحة'],
        'supplier'  => ['supplier', 'suppliers', 'vendor', 'مورد', 'موردين'],
        'withdrawn' => ['withdrawn', 'مسحوب', 'مسحوبة'],
    ];

    /** Words that mean the same inside a text. */
    private const SAME = [
        ['contract', 'agreement', 'lease', 'عقد', 'عقود', 'اتفاقية'],
        ['rent', 'rental', 'lease', 'إيجار', 'أجرة'],
        ['holiday', 'leave', 'vacation', 'إجازة', 'إجازات', 'عطلة'],
        ['request', 'application', 'طلب', 'طلبات'],
        ['order', 'orders', 'طلب', 'طلبية', 'طلبيات'],
        ['complaint', 'complaints', 'complain', 'شكوى', 'شكاوى'],
        ['angry', 'upset', 'annoyed', 'زعلان', 'غاضب', 'منزعج'],
        ['problem', 'issue', 'broken', 'مشكلة', 'عطل', 'خربان'],
        ['staff', 'employee', 'employees', 'موظف', 'موظفين', 'موظفون'],
        ['handbook', 'manual', 'guide', 'دليل', 'كتيب'],
        ['policy', 'rules', 'سياسة', 'قواعد', 'تعليمات'],
        ['report', 'reports', 'تقرير', 'تقارير'],
        ['letter', 'letters', 'خطاب', 'رسالة', 'كتاب'],
        ['maintenance', 'repair', 'repairs', 'fix', 'fixes', 'service', 'صيانة', 'تصليح', 'إصلاح', 'مصلح'],
        ['oven', 'ovens', 'فرن', 'أفران'],
        ['kitchen', 'مطبخ'],
        ['shop', 'store', 'محل', 'متجر', 'دكان'],
        ['restaurant', 'مطعم'],
        ['delivery', 'توصيل', 'تسليم'],
        ['bread', 'خبز'],
        ['flour', 'طحين', 'دقيق'],
        ['butter', 'زبدة'],
        ['sugar', 'سكر'],
        ['yeast', 'خميرة'],
        ['milk', 'حليب'],
        ['cake', 'cakes', 'كيك', 'كعكة', 'كعك'],
        ['nuts', 'مكسرات'],
        ['wedding', 'زفاف', 'عرس'],
        ['birthday', 'عيد ميلاد'],
        ['tasting', 'تذوق'],
        ['supplies', 'مستلزمات', 'لوازم'],
        ['price', 'prices', 'سعر', 'أسعار'],
        ['offer', 'offers', 'discount', 'عرض', 'عروض', 'خصم'],
        ['payment', 'payments', 'دفعة', 'دفعات'],
        ['salary', 'salaries', 'payroll', 'راتب', 'رواتب'],
        ['receipt', 'receipts', 'إيصال', 'وصل'],
        ['certificate', 'شهادة', 'شهادات'],
        ['training', 'course', 'تدريب', 'دورة'],
        ['safety', 'سلامة'],
        ['insurance', 'تأمين'],
        ['car', 'vehicle', 'van', 'سيارة', 'مركبة'],
        ['phone', 'mobile', 'هاتف', 'موبايل', 'جوال'],
        ['address', 'عنوان'],
        ['ramadan', 'رمضان'],
        ['eid', 'عيد'],
        ['morning', 'صباح'],
        ['evening', 'مساء'],
    ];

    /** The months, by number. "عيد" and other common words are left out on purpose. */
    private const MONTHS = [
        1  => ['january', 'jan', 'يناير', 'كانون الثاني'],
        2  => ['february', 'feb', 'فبراير', 'شباط'],
        3  => ['march', 'مارس', 'آذار'],
        4  => ['april', 'apr', 'أبريل', 'إبريل', 'نيسان'],
        5  => ['may', 'مايو', 'أيار'],
        6  => ['june', 'jun', 'يونيو', 'حزيران'],
        7  => ['july', 'jul', 'يوليو', 'تموز'],
        8  => ['august', 'aug', 'أغسطس', 'آب'],
        9  => ['september', 'sept', 'sep', 'سبتمبر', 'أيلول'],
        10 => ['october', 'oct', 'أكتوبر', 'تشرين الأول'],
        11 => ['november', 'nov', 'نوفمبر', 'تشرين الثاني'],
        12 => ['december', 'dec', 'ديسمبر', 'كانون الأول'],
    ];

    /** Days, weeks, months and years counted from now: [unit, how many away]. */
    private const TIMES = [
        ['day', 0, ['today', 'اليوم']],
        ['day', -1, ['yesterday', 'أمس', 'مبارح']],
        ['day', 1, ['tomorrow', 'غدا', 'بكرا']],
        ['week', 0, ['this week', 'هذا الأسبوع']],
        ['week', -1, ['last week', 'الأسبوع الماضي']],
        ['week', 1, ['next week', 'الأسبوع القادم', 'الأسبوع المقبل']],
        ['month', 0, ['this month', 'هذا الشهر', 'الشهر الحالي']],
        ['month', -1, ['last month', 'الشهر الماضي', 'الشهر الفائت']],
        ['month', 1, ['next month', 'الشهر القادم', 'الشهر المقبل']],
        ['year', 0, ['this year', 'هذه السنة', 'هذا العام', 'السنة الحالية']],
        ['year', -1, ['last year', 'السنة الماضية', 'العام الماضي']],
        ['year', 1, ['next year', 'السنة القادمة', 'العام القادم']],
    ];

    /** Words that say nothing about the record. Left out unless nothing else was typed. */
    private const FILLERS = [
        'the', 'a', 'an', 'of', 'for', 'from', 'to', 'in', 'on', 'at', 'by', 'with', 'about', 'and', 'or', 'is', 'are', 'was', 'were',
        'that', 'this', 'who', 'which', 'what', 'where', 'when', 'we', 'our', 'my', 'me', 'i', 'it', 'his', 'her', 'their', 'your',
        'guy', 'man', 'woman', 'someone', 'something', 'thing', 'one', 'some', 'any', 'up', 'find', 'show', 'please',
        'من', 'في', 'على', 'عن', 'إلى', 'الى', 'مع', 'هذا', 'هذه', 'الذي', 'التي', 'اللي', 'و', 'أو', 'هو', 'هي', 'كان', 'كانت', 'يا', 'لي', 'شي', 'شيء',
    ];

    /** @var array<string, array{words: list<string>, types: list<string>, states: list<string>, month: ?int, time: ?array{string, int}}>|null */
    private static ?array $known = null;

    /** The most words one meaning is written with, so a reader knows how far to look ahead. */
    public const LONGEST = 4;

    /**
     * What a folded word or phrase is known to mean, or null.
     *
     * @return array{words: list<string>, types: list<string>, states: list<string>, month: ?int, time: ?array{string, int}}|null
     */
    public static function meaning(string $folded): ?array
    {
        return self::known()[$folded] ?? null;
    }

    public static function isFiller(string $folded): bool
    {
        static $fillers = null;
        $fillers ??= array_fill_keys(array_map(SearchText::fold(...), self::FILLERS), true);

        return isset($fillers[$folded]);
    }

    /** @return array<string, array{words: list<string>, types: list<string>, states: list<string>, month: ?int, time: ?array{string, int}}> */
    private static function known(): array
    {
        if (self::$known !== null) {
            return self::$known;
        }
        $known = [];
        foreach (self::TYPES as $type => $line) {
            self::learn($known, $line, type: $type);
        }
        foreach (self::STATES as $state => $line) {
            self::learn($known, $line, state: $state);
        }
        foreach (self::SAME as $line) {
            self::learn($known, $line);
        }
        foreach (self::MONTHS as $month => $line) {
            self::learn($known, $line, month: $month);
        }
        foreach (self::TIMES as [$unit, $away, $line]) {
            self::learn($known, $line, time: [$unit, $away]);
        }

        return self::$known = $known;
    }

    /**
     * @param array<string, array{words: list<string>, types: list<string>, states: list<string>, month: ?int, time: ?array{string, int}}> $known
     * @param list<string>             $line
     * @param array{string, int}|null  $time
     */
    private static function learn(array &$known, array $line, ?string $type = null, ?string $state = null, ?int $month = null, ?array $time = null): void
    {
        $folded = array_map(SearchText::fold(...), $line);
        foreach ($folded as $word) {
            $before = $known[$word] ?? ['words' => [], 'types' => [], 'states' => [], 'month' => null, 'time' => null];
            $known[$word] = [
                'words'  => array_values(array_unique([...$before['words'], ...$folded])),
                'types'  => $type === null ? $before['types'] : [...$before['types'], $type],
                'states' => $state === null ? $before['states'] : [...$before['states'], $state],
                'month'  => $before['month'] ?? $month,
                'time'   => $before['time'] ?? $time,
            ];
        }
    }
}
