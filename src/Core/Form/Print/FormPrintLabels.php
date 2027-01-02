<?php

declare(strict_types=1);

namespace Whity\Core\Form\Print;

use Whity\Core\i18n\NumberForms;
use Whity\Sdk\I18n\ArabicMonths;

/**
 * The words a form printout prints, in English and Arabic (design 3.4,
 * `DocFormPrintout`, `DocFormPrintoutMore`).
 *
 * In code rather than the request's catalogue because a printout's language is
 * the printout's, not the caller's: the worker that makes a final document has
 * no request, and a preview asked for in Arabic by an English-speaking admin
 * still prints in Arabic.
 *
 * Pure and stateless.
 */
final class FormPrintLabels
{
    private const WORDS = [
        'en' => [
            'notAnswered' => 'Not answered',
            'notApplicable' => 'Not applicable to this project',
            'allNa' => 'All {n} questions answered N/A: {names}.',
            'continued' => 'continued',
            'wordsOf' => '{n} of {max} words',
            'words' => '{n} words',
            'yes' => 'Yes',
            'no' => 'No',
            'na' => 'N/A',
            'item' => 'Item',
            'optional' => 'Optional.',
            'submittedBy' => 'Submitted through {workspace}’s Whity by {name} on {date}.',
            'submittedAnon' => 'Submitted through {workspace}’s Whity on {date}.',
            'approved' => 'Approved',
            'rejected' => 'Not approved',
            'revisions' => 'Revisions required',
            'withdrawn' => 'Withdrawn',
            'waiting' => 'Waiting for a decision',
            'reference' => 'Reference',
            'received' => 'Received',
            'decided' => 'Decided',
            'decision' => 'Decision',
            'project' => 'Title',
            'applicant' => 'Submitted by',
            'conditions' => 'Conditions',
            'none' => 'None',
            'fullDecision' => 'Full decision and approvals on the last page',
            'committeeDecision' => 'Decision',
            'approvals' => 'Approvals',
            'approvedWord' => 'Approved',
            'approvedInWhity' => 'Approved in Whity',
            'notCounted' => 'Not counted: {names}. People named on a form as its supervisors never decide on it.',
            'namedAs' => '{name}, named as {question}',
            'confirmed' => 'Confirmed in Whity · {at}',
            'notConfirmed' => 'Not confirmed yet',
            'noDrawing' => 'No drawn signature',
            'signature' => 'Signature · {name}',
            'date' => 'Date',
            'signHere' => 'Signature',
            'scanToVerify' => 'Scan to verify',
            'officeUse' => 'For official use',
            'by' => 'By',
            'answer' => 'Answer',
            'attachmentN' => 'Attachment {n}',
            'moreAnswers' => 'Further answers',
            'conditional' => 'Conditionally approved',
            'officeStrip' => 'For office use',
            'filesAttached' => '{n: one # file attached | other # files attached}',
            'certificate' => 'Certificate of approval',
            'certificateReference' => 'Certificate Reference',
            'quoted' => '“{text}”',
            'formalDecision' => 'Committee Decision',
            'decisionDate' => 'Decision Date',
            'validUntil' => 'Valid Until',
            'formalConditions' => 'Conditions / Remarks (if applicable)',
            'committeeSignatures' => 'COMMITTEE SIGNATURES',
            'signerName' => 'Name:',
            'certificateSubject' => 'Title',
            'certifyApproved' => 'This is to certify that {issuer} has reviewed the application below and approved it.',
            'certifyConditional' => 'This is to certify that {issuer} has reviewed the application below and approved it, subject to the conditions stated.',
            'certifyVerify' => 'Scan the code to check that this certificate is genuine.',
            'approvalValid' => 'Approval valid',
            'conditionsInFull' => '(In full in the decision on the last page.)',
            'to' => '{from} to {to}',
            'sectionN' => 'Section {n}: {title}',
            'officeOnly' => 'Office use only',
            'dateReceived' => 'Date received',
            'approvalNumber' => 'Approval no.',
            'filledOnApproval' => '(to be filled upon approval)',
            'attachment' => 'Attachment label',
            'dateOfDecision' => 'Date of decision',
            'dateOfRecommendation' => 'Date of recommendation',
            'confirmedBox' => 'Confirmed',
            'continuedShort' => '({word})',
            'referenceIs' => 'Reference {reference}',
            'scanToOpen' => 'Scan to open',
            // WHIT-2156: the certificate before it is issued, and a review on paper.
            'referencePreview' => 'Approved',
            // WHIT-2256: the number the next approval would give, never shown as given.
            'referenceExpected' => '{reference} (expected)',
            'previewOnlyExpected' => 'Preview only. This is not a certificate. Nothing is issued until the application is approved. The reference shown is the expected one; the final reference and the code to check it are given then.',
            'previewOnly' => 'Preview only. This is not a certificate. Nothing is issued until the application is approved. The reference and the code to check it are added then.',
            'reviewOnPaper' => 'Review on paper',
            'reviewApplication' => 'Application',
            'reviewDue' => 'Answer by',
            'reviewEnter' => 'Write here, then enter your answers in Whity. Nothing on this paper is sent until you do.',
            'reviewReviewer' => 'Reviewer',
            'reviewNotes' => 'Your notes',
            'reviewOverall' => 'Your opinion of the application as a whole',
            'reviewGood' => 'No changes needed',
            'reviewChanges' => 'It needs changes',
            'reviewAgainst' => 'It should not go ahead',
            'reviewWhy' => 'Why? What should change?',
            'reviewDecision' => 'Your decision',
            'reviewApprove' => 'Approve',
            'reviewReturn' => 'Return it to {who}, with a question',
            'reviewRefuse' => 'Refuse',
            'reviewReason' => 'The reason, if you refuse',
            'reviewReasonOrQuestion' => 'The reason if you refuse, or your question if you return it',
            'reviewReasonRead' => 'The applicant reads the reason of a refusal.',
            'reviewNow' => 'What should happen now?',
            'reviewSendBack' => 'Send it back to the applicant for changes',
            'reviewAsk' => 'Ask a reviewer first',
            'reviewPassOn' => 'Send it on for the decision',
            'reviewToChange' => 'What does the applicant need to change?',
            'reviewSummary' => 'Your summary for whoever decides',
        ],
        'ar' => [
            'notAnswered' => 'لم تتم الإجابة',
            'notApplicable' => 'لا ينطبق على هذا المشروع',
            'allNa' => 'أُجيب عن {n: one سؤال واحد | two السؤالين | other الأسئلة الـ# كلها} بـ«لا ينطبق»: {names}.',
            'continued' => 'تتمة',
            'wordsOf' => '{n} من {max: one كلمة واحدة | two كلمتين | few # كلمات | other # كلمة}',
            'words' => '{n} كلمة',
            'yes' => 'نعم',
            'no' => 'لا',
            'na' => 'لا ينطبق',
            'item' => 'البند',
            'optional' => 'اختياري.',
            'submittedBy' => 'قدّمه {name} عبر Whity لدى {workspace} في {date}.',
            'submittedAnon' => 'قُدّم عبر Whity لدى {workspace} في {date}.',
            'approved' => 'تمت الموافقة',
            'rejected' => 'لم تتم الموافقة',
            'revisions' => 'مطلوب تعديلات',
            'withdrawn' => 'مسحوب',
            'waiting' => 'بانتظار القرار',
            'reference' => 'المرجع',
            'received' => 'الاستلام',
            'decided' => 'تاريخ القرار',
            'decision' => 'القرار',
            'project' => 'العنوان',
            'applicant' => 'مقدّم الطلب',
            'conditions' => 'الشروط',
            'none' => 'لا يوجد',
            'fullDecision' => 'القرار الكامل والموافقات في الصفحة الأخيرة',
            'committeeDecision' => 'القرار',
            'approvals' => 'الموافقات',
            'approvedWord' => 'موافقة',
            'approvedInWhity' => 'وافق في Whity',
            'notCounted' => 'لم يُحتسب: {names}. من يُسمّى في النموذج مشرفًا عليه لا يصوّت عليه.',
            'namedAs' => '{name}، المُسمّى في «{question}»',
            'confirmed' => 'أُكّد في Whity · {at}',
            'notConfirmed' => 'لم يُؤكَّد بعد',
            'noDrawing' => 'لا توقيع مرسوم',
            'signature' => 'التوقيع · {name}',
            'date' => 'التاريخ',
            'signHere' => 'التوقيع',
            'scanToVerify' => 'امسح للتحقق',
            'officeUse' => 'للاستخدام الرسمي',
            'by' => 'من',
            'answer' => 'الإجابة',
            'attachmentN' => 'المرفق {n}',
            'moreAnswers' => 'إجابات أخرى',
            'conditional' => 'موافقة مشروطة',
            'officeStrip' => 'لاستخدام المكتب',
            'filesAttached' => '{n: zero لا ملفات مرفقة | one مرفق ملف واحد | two مرفق ملفان | few مرفقة # ملفات | many مرفق # ملفًا | other مرفق # ملف}',
            'certificate' => 'شهادة موافقة',
            'certificateReference' => 'مرجع الشهادة',
            'quoted' => '«{text}»',
            'formalDecision' => 'قرار اللجنة',
            'decisionDate' => 'تاريخ القرار',
            'validUntil' => 'سارية حتى',
            'formalConditions' => 'الشروط والملاحظات (إن وُجدت)',
            'committeeSignatures' => 'توقيعات اللجنة',
            'signerName' => 'الاسم:',
            'certificateSubject' => 'العنوان',
            'certifyApproved' => 'تشهد هذه الوثيقة بأنّ الطلب المبيّن أدناه قد رُوجع من قِبَل {issuer} وتمّت الموافقة عليه.',
            'certifyConditional' => 'تشهد هذه الوثيقة بأنّ الطلب المبيّن أدناه قد رُوجع من قِبَل {issuer} وتمّت الموافقة عليه وفق الشروط المذكورة.',
            'certifyVerify' => 'امسح الرمز للتحقق من صحة هذه الشهادة.',
            'approvalValid' => 'سريان الموافقة',
            'conditionsInFull' => '(النص الكامل في القرار في الصفحة الأخيرة.)',
            'to' => 'من {from} إلى {to}',
            'sectionN' => 'القسم {n}' . "\u{200F}" . ': {title}',
            'officeOnly' => 'لاستخدام المكتب فقط',
            'dateReceived' => 'تاريخ الاستلام',
            'approvalNumber' => 'رقم الموافقة',
            'filledOnApproval' => '(يُعبّأ عند الموافقة)',
            'attachment' => 'رقم المرفق',
            'dateOfDecision' => 'تاريخ القرار',
            'dateOfRecommendation' => 'تاريخ التوصية',
            'confirmedBox' => 'مؤكَّد',
            'continuedShort' => '({word})',
            'referenceIs' => 'المرجع {reference}',
            'scanToOpen' => 'امسح للفتح',
            'referencePreview' => 'تمت الموافقة',
            'referenceExpected' => '{reference} (متوقع)',
            'previewOnlyExpected' => 'معاينة فقط. هذه ليست شهادة. لا يصدر شيء قبل الموافقة على الطلب. المرجع الظاهر هو المتوقع، ويُعطى المرجع النهائي ورمز التحقق عند الموافقة.',
            'previewOnly' => 'معاينة فقط. هذه ليست شهادة. لا يصدر شيء قبل الموافقة على الطلب، وعندها يُضاف المرجع ورمز التحقق.',
            'reviewOnPaper' => 'المراجعة على الورق',
            'reviewApplication' => 'الطلب',
            'reviewDue' => 'الإجابة قبل',
            'reviewEnter' => 'اكتب هنا، ثم أدخل إجاباتك في Whity. لا يُرسل شيء من هذه الورقة قبل ذلك.',
            'reviewReviewer' => 'المراجع',
            'reviewNotes' => 'ملاحظاتك',
            'reviewOverall' => 'رأيك في الطلب ككل',
            'reviewGood' => 'لا يحتاج إلى تعديل',
            'reviewChanges' => 'يحتاج إلى تعديل',
            'reviewAgainst' => 'لا أنصح بالموافقة',
            'reviewWhy' => 'لماذا؟ وما الذي ينبغي تغييره؟',
            'reviewDecision' => 'قرارك',
            'reviewApprove' => 'الموافقة',
            'reviewReturn' => 'إعادته إلى {who} مع سؤال',
            'reviewRefuse' => 'الرفض',
            'reviewReason' => 'السبب إن رفضت',
            'reviewReasonOrQuestion' => 'السبب إن رفضت، أو سؤالك إن أعدته',
            'reviewReasonRead' => 'يقرأ مقدم الطلب سبب الرفض.',
            'reviewNow' => 'ما الذي ينبغي أن يحدث الآن؟',
            'reviewSendBack' => 'إعادته إلى مقدم الطلب للتعديل',
            'reviewAsk' => 'سؤال مراجع أولاً',
            'reviewPassOn' => 'إرساله لاتخاذ القرار',
            'reviewToChange' => 'ما الذي على مقدم الطلب تغييره؟',
            'reviewSummary' => 'ملخصك لمن يتخذ القرار',
        ],
    ];

    private const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

    public readonly string $lang;

    /** Where the workspace is: a moment prints in its time, not UTC. */
    private readonly \DateTimeZone $zone;

    private readonly ArabicMonths $arabicMonths;

    /**
     * @param ?string $timezone the workspace's IANA time zone (setting `timezone`);
     *        stored moments are UTC
     * @param ?ArabicMonths $arabicMonths كانون الأول or ديسمبر, by the workspace's
     *        country (WHIT-1837); ديسمبر when not given
     */
    public function __construct(string $lang, ?string $timezone = null, ?ArabicMonths $arabicMonths = null)
    {
        $this->arabicMonths = $arabicMonths ?? ArabicMonths::forCountry(null);
        $this->lang = $lang === 'ar' ? 'ar' : 'en';
        try {
            $this->zone = new \DateTimeZone($timezone !== null && $timezone !== '' ? $timezone : 'UTC');
        } catch (\Exception) {
            $this->zone = new \DateTimeZone('UTC');
        }
    }

    /** @param array<string, string|int> $with */
    public function get(string $key, array $with = []): string
    {
        $text = self::WORDS[$this->lang][$key] ?? self::WORDS['en'][$key] ?? $key;
        // Numbers first: a name put in may look like a hole too.
        $text = NumberForms::fill($text, array_filter($with, is_int(...)), $this->lang);
        foreach ($with as $name => $value) {
            $text = str_replace('{' . $name . '}', (string) $value, $text);
        }

        return $text;
    }

    /** "1 file attached" or "3 files attached". */
    public function files(int $n): string
    {
        return $this->get('filesAttached', ['n' => $n]);
    }

    /**
     * A date as "12 Nov 2026", with Western digits in both languages (CLAUDE.md:
     * numbers stay Western), or with the time as "12 Nov 2026, 10:14".
     *
     * A stored moment ("2026-11-12 08:14:00", UTC) prints in the workspace's
     * time zone, so an approval given at 10:14 in Amman reads 10:14. A bare
     * date ("2026-08-01", a date question's answer) is a day, not a moment,
     * and prints as written.
     */
    public function date(?string $iso, bool $withTime = false): string
    {
        if ($iso === null || $iso === '') {
            return '';
        }
        $iso = trim($iso);
        $day = preg_match('/^\d{4}-\d{2}-\d{2}$/', $iso) === 1;
        try {
            $at = new \DateTimeImmutable($iso, new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return $iso;
        }
        if (!$day) {
            $at = $at->setTimezone($this->zone);
        }
        $text = $this->lang === 'ar'
            ? $this->arabicMonths->date($at)
            : $at->format('j') . ' ' . self::MONTHS[(int) $at->format('n') - 1] . ' ' . $at->format('Y');

        return $withTime && !$day ? $text . ($this->lang === 'ar' ? '، ' : ', ') . $at->format('H:i') : $text;
    }

    /**
     * "30 Dec 2026 to 30 Dec 2027": so many months from the day of a stored
     * moment, in the workspace's time zone. A month too short for that day ends
     * on its last one. Empty without a date.
     */
    public function period(?string $iso, int $months): string
    {
        $days = $this->days($iso, $months);

        return $days === null ? '' : $this->get('to', ['from' => $this->date($days[0]->format('Y-m-d')), 'to' => $this->date($days[1]->format('Y-m-d'))]);
    }

    /** "03-Nov-2026", so many months after the day of a stored moment; in Arabic, the date as elsewhere. */
    public function shortDate(?string $iso, int $months = 0): string
    {
        $day = $this->days($iso, $months)[1] ?? null;

        return match (true) {
            $day === null => '',
            $this->lang === 'ar' => $this->date($day->format('Y-m-d')),
            default => $day->format('d-') . self::MONTHS[(int) $day->format('n') - 1] . $day->format('-Y'),
        };
    }

    /** "2026-11-03", the day of a stored moment here, or so many months after it. */
    public function day(?string $iso, int $months = 0): ?string
    {
        return ($this->days($iso, $months)[1] ?? null)?->format('Y-m-d');
    }

    /** @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable}|null the day, and the day so many months later */
    private function days(?string $iso, int $months): ?array
    {
        if ($iso === null || trim($iso) === '') {
            return null;
        }
        $iso = trim($iso);
        try {
            $from = new \DateTimeImmutable($iso, new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return null;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $iso) !== 1) {
            $from = $from->setTimezone($this->zone);
        }
        $month = $from->modify('first day of this month')->modify("+{$months} months");
        return [$from, $month->setDate((int) $month->format('Y'), (int) $month->format('n'), min((int) $from->format('j'), (int) $month->format('t')))];
    }

    /** A localized {en, ar} label in this printout's language, falling back to the other. */
    public function pick(mixed $label): string
    {
        if (is_string($label)) {
            return $label;
        }
        if (!is_array($label)) {
            return '';
        }
        foreach ([$this->lang, 'en', 'ar'] as $code) {
            if (is_string($label[$code] ?? null) && trim($label[$code]) !== '') {
                return trim($label[$code]);
            }
        }
        foreach ($label as $text) {
            if (is_string($text) && trim($text) !== '') {
                return trim($text);
            }
        }

        return '';
    }
}
