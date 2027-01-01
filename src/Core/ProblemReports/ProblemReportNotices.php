<?php

declare(strict_types=1);

namespace Whity\Core\ProblemReports;

use PDO;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Mail\BrandedEmailSender;
use Whity\Core\Mail\EmailContent;
use Whity\Core\Mail\EmailOptions;
use Whity\Core\Mail\ReaderLanguage;
use Whity\Core\Mail\WorkspaceRecipients;
use Whity\Core\Notification\NotificationDispatcher;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Settings\SettingsService;

/**
 * Who hears about a problem report (WHIT-2180).
 *
 * An Inbox line names the report by its number and never repeats a word of it:
 * the line outlives the report. The one place words go out is the answer to a
 * visitor, who has no account to read it in, and only to an address they gave
 * for that. Nothing is sent to them before a person answers, or anyone could
 * have Whity write to anyone.
 *
 * The report and the answer stand whether or not the notice goes.
 */
final class ProblemReportNotices
{
    public const RECEIVED = 'problem_report.received';
    public const WRITTEN_BACK = 'problem_report.written_back';
    public const ANSWERED = 'problem_report.answered';
    public const PASSED_ON = 'problem_report.passed_on';

    public function __construct(
        private readonly PDO $db,
        private readonly NotificationDispatcher $notifications,
        private readonly WorkspaceRecipients $recipients,
        private readonly BrandedEmailSender $email,
    ) {
    }

    /** To the admins, except whoever sent it. */
    public function received(int $tenantId, int $number, ?int $sender): void
    {
        $label = ProblemReports::label($number);
        $this->tellAdmins($tenantId, $number, $sender, self::RECEIVED, [
            "New problem report {$label}", 'Somebody reported a problem. Open it to read it and answer.',
            "بلاغ جديد عن مشكلة {$label}", 'أبلغ أحدهم عن مشكلة. افتح البلاغ لتقرأه وتردّ عليه.',
        ]);
    }

    /** To the admins: the person who reported it wrote again. */
    public function writtenBack(int $tenantId, int $number, int $sender): void
    {
        $label = ProblemReports::label($number);
        $this->tellAdmins($tenantId, $number, $sender, self::WRITTEN_BACK, [
            "New message in problem report {$label}", 'The person who reported it wrote back.',
            "رسالة جديدة في البلاغ {$label}", 'كتب صاحب البلاغ من جديد.',
        ]);
    }

    /** To the person who reported it, in their Inbox and by email. */
    public function answeredPerson(int $tenantId, int $number, int $profileId): void
    {
        $label = ProblemReports::label($number);
        $this->tell($tenantId, $profileId, self::ANSWERED, ['in_app', 'email'], '/problem-reports/' . $number, [
            "There is an answer to your report {$label}", 'Open your report to read it. You can write back there.',
            "وصل رد على بلاغك {$label}", 'افتح بلاغك لتقرأ الرد. يمكنك أن تكتب من هناك.',
        ]);
    }

    /** To a visitor who left an address, in the language they used. Whether it went. */
    public function answeredVisitor(int $tenantId, int $number, string $to, string $language, string $answer): bool
    {
        if (!$this->email->canDeliver()) {
            return false;
        }
        $ar = $language === 'ar';
        $label = ProblemReports::label($number);
        $heading = $ar ? 'رد على المشكلة التي أبلغت عنها' : 'An answer to the problem you reported';

        return $this->email->send($tenantId, $to, $heading . ' (' . $label . ')', new EmailContent(
            heading: $heading,
            paragraphs: [$ar ? "هذا الرد على بلاغك {$label}:" : "This is the answer to your report {$label}:"],
            notice: $ar
                ? 'وصلتك هذه الرسالة لأن هذا البريد كُتب عند الإبلاغ عن مشكلة. إن لم تكن أنت من كتبه، فتجاهلها.'
                : 'You got this because this address was typed when a problem was reported. If it wasn’t you, ignore this email.',
            language: $ar ? 'ar' : 'en',
            quote: $answer,
        ), new EmailOptions(replyTo: $this->email->workspaceContact($tenantId, $ar ? 'ar' : 'en')['replyTo']));
    }

    /** To the platform administrators: an admin passed a report on to them. */
    public function passedOn(int $reportId, string $workspace): void
    {
        $system = SettingsService::SYSTEM_TENANT_ID;
        foreach ($this->holding($system, CorePermissions::SETTINGS_MANAGE) as $profileId) {
            $this->tell($system, $profileId, self::PASSED_ON, ['in_app'], '/admin/passed-on-problem-reports/' . $reportId, [
                "{$workspace} passed on a problem report", 'Open it to read what happened.',
                "أحالت {$workspace} بلاغًا عن مشكلة", 'افتحه لتقرأ ما حدث.',
            ]);
        }
    }

    /** @param array{0: string, 1: string, 2: string, 3: string} $words */
    private function tellAdmins(int $tenantId, int $number, ?int $except, string $type, array $words): void
    {
        foreach (array_diff($this->holding($tenantId, CorePermissions::PROBLEM_REPORTS_MANAGE), [$except]) as $profileId) {
            $this->tell($tenantId, $profileId, $type, ['in_app'], '/admin/problem-reports/' . $number, $words);
        }
    }

    /** @return list<int> */
    private function holding(int $tenantId, string $permission): array
    {
        try {
            return $this->recipients->profilesHolding($tenantId, $permission);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[problem-reports] who to tell could not be read', $e);

            return [];
        }
    }

    /**
     * @param list<string> $channels
     * @param array{0: string, 1: string, 2: string, 3: string} $words subject and body in English, then in Arabic
     */
    private function tell(int $tenantId, int $profileId, string $type, array $channels, string $url, array $words): void
    {
        try {
            $this->notifications->dispatch($tenantId, $profileId, $type, [
                'channels' => $channels,
                'subject' => mb_substr($words[0], 0, 250),
                'body' => $words[1],
                'locale' => ReaderLanguage::of($this->db, $profileId),
                'data' => ['subjectAr' => mb_substr($words[2], 0, 250), 'bodyAr' => $words[3], 'url' => $url],
            ]);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[problem-reports] a notice did not go', $e);
        }
    }
}
