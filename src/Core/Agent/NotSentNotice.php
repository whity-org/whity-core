<?php

declare(strict_types=1);

namespace Whity\Core\Agent;

use PDO;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Notification\NotificationDispatcher;
use Whity\Core\Tenant\LeavingNotifier;

/**
 * Tells the person that something they approved, and that waited half an hour,
 * was not done (WHIT-2154), and why. They have left the page by then, so without
 * this they would believe it was. "Sent" is never said: an order is only handed
 * in, and a quote may have made no more than a link. When they may no longer act here, the
 * workspace's administrators are told instead.
 */
final class NotSentNotice
{
    public const TYPE = 'agent.not_sent';

    /** Why, as a person reads it. */
    private const WHY = [
        HeldBack::WORKSPACE_CLOSED => ['This workspace is closing. Nothing was done, and it waits for you again.', 'مساحة العمل هذه قيد الإغلاق. لم يُنفَّذ شيء، وهو بانتظارك من جديد.'],
        HeldBack::AGENT_OFF        => ['The assistant that asked is paused or may no longer do this for you. Nothing was done, and it waits for you again.', 'المساعد الذي طلب ذلك متوقّف مؤقتًا أو لم يعد مسموحًا له بهذا نيابةً عنك. لم يُنفَّذ شيء، وهو بانتظارك من جديد.'],
        HeldBack::NOT_ALLOWED      => ['You may no longer do this here. Nothing was done, and it waits for you again.', 'لم يعد مسموحًا لك بهذا هنا. لم يُنفَّذ شيء، وهو بانتظارك من جديد.'],
        HeldBack::CHANGED          => ['It changed after you approved it. Nothing was done. Read it again before you approve it.', 'تغيّر بعد أن وافقتَ عليه. لم يُنفَّذ شيء. اقرأه من جديد قبل أن توافق عليه.'],
        HeldBack::TOTAL            => ['Its total is no longer what its lines add up to. Nothing was done. Send it back to be corrected.', 'لم يعد مجموعه مطابقًا لبنوده. لم يُنفَّذ شيء. أعده ليُصحَّح.'],
        HeldBack::TOO_LATE         => ['It could not be done at its time, and that was long ago. Nothing was done. Check that you still want it.', 'تعذّر تنفيذه في موعده، وقد مضى على ذلك وقت طويل. لم يُنفَّذ شيء. تأكد أنك ما زلت تريده.'],
        HeldBack::NOT_CHECKED      => ['Something went wrong on our side before it could be done. Nothing was done, and it waits for you again.', 'حدث خطأ لدينا قبل أن يُنفَّذ. لم يُنفَّذ شيء، وهو بانتظارك من جديد.'],
        HeldBack::REFUSED          => ['It was refused when it was about to be done. Open it to see why before you try again.', 'رُفض عندما كان على وشك التنفيذ. افتحه لترى السبب قبل أن تحاول مرة أخرى.'],
        HeldBack::UNKNOWN          => ["We don't know if it was done. Check before you do it again.", 'لا نعلم إن كان قد نُفّذ. تحقّق قبل أن تعيده.'],
    ];

    public function __construct(
        private readonly NotificationDispatcher $notifications,
        private readonly ProposalSubjects $subjects,
        private readonly PDO $db,
    ) {
    }

    /**
     * @param array<string, mixed> $proposal
     * @param string $why one of {@see HeldBack}
     */
    public function tell(int $tenantId, int $profileId, array $proposal, string $why): void
    {
        $what = $this->subjects->one($tenantId, $proposal);
        if ($why === HeldBack::PERSON_OUT) {
            $this->tellAdministrators($tenantId, $profileId, $proposal, $what);

            return;
        }
        [$body, $bodyAr] = self::WHY[$why] ?? self::WHY[HeldBack::REFUSED];
        [$subject, $subjectAr] = $why === HeldBack::UNKNOWN
            ? ['Something you approved may not have been done', 'قد لا يكون شيء وافقتَ عليه قد نُفّذ']
            : ['Something you approved was not done', 'لم يُنفَّذ شيء وافقتَ عليه'];
        $this->send($tenantId, $profileId, $proposal, $what, [$subject, $subjectAr], [$body, $bodyAr], '/admin/approvals');
    }

    /** @param array<string, mixed> $proposal */
    private function tellAdministrators(int $tenantId, int $profileId, array $proposal, ?string $what): void
    {
        $stmt = $this->db->prepare('SELECT display_name FROM profiles WHERE id = :id');
        $stmt->execute([':id' => $profileId]);
        $name = (string) $stmt->fetchColumn();
        foreach (LeavingNotifier::adminsOf($this->db, $tenantId, $profileId) as $adminId) {
            try {
                $this->send(
                    $tenantId,
                    $adminId,
                    $proposal,
                    $what,
                    ['Something approved here was not done', 'لم يُنفَّذ شيء تمت الموافقة عليه هنا'],
                    [
                        "{$name} approved it, and can no longer act in this workspace. Nothing was done. If it is still wanted, somebody else has to ask for it.",
                        "تمت الموافقة عليه من \u{2068}{$name}\u{2069}، ولم يعد لصاحب الموافقة صلاحية هنا. لم يُنفَّذ شيء. إن كان ما زال مطلوبًا فعلى شخص آخر أن يطلبه.",
                    ],
                    '/admin/users',
                );
            } catch (\Throwable $e) {
                ScrubbedErrorLog::failure("[NotSentNotice] to profile {$adminId}", $e);
            }
        }
    }

    /**
     * @param array<string, mixed>       $proposal
     * @param array{0: string, 1: string} $subject English, Arabic
     * @param array{0: string, 1: string} $body    English, Arabic
     */
    private function send(int $tenantId, int $to, array $proposal, ?string $what, array $subject, array $body, string $url): void
    {
        $this->notifications->dispatch($tenantId, $to, self::TYPE, [
            'channels' => ['in_app', 'email'],
            'subject'  => $subject[0] . ($what !== null ? ": {$what}" : ''),
            'body'     => $body[0],
            'data'     => [
                'subjectAr'   => $subject[1] . ($what !== null ? ": \u{2068}{$what}\u{2069}" : ''),
                'bodyAr'      => $body[1],
                'url'         => $url,
                'proposal_id' => (int) $proposal['id'],
            ],
        ]);
    }
}
