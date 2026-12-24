<?php

declare(strict_types=1);

namespace Whity\Core\Tenant\Export;

use PDO;
use Whity\Core\Http\FrontendUrls;
use Whity\Core\Identity\ProfileEmailRepository;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Mail\BrandedEmailSender;
use Whity\Core\Mail\EmailContent;
use Whity\Core\Mail\EmailOptions;
use Whity\Core\Notification\NotificationDispatcher;
use Whity\Core\Tenant\WorkspaceOwners;

/**
 * Tells a workspace's owners about a copy of everything in it (WHIT-1367): the
 * others when one is asked for and first downloaded, all of them when it is
 * ready, and whoever asked when it failed. In the app and by email.
 *
 * A notice leads to the workspace's page and never to the file. One that can't
 * be sent never stops the export.
 */
final class WorkspaceExportNotifier
{
    public const TYPE = 'workspace.export';

    private const WORDS = [
        'en' => [
            'asked.subject' => '{who} asked for a copy of everything in {workspace}',
            'asked.body' => 'It holds the records and files of the workspace, except what you can\'t read yourself. Only owners can download it, for 7 days. If you didn\'t expect this, ask them, and check who owns the workspace.',
            'ready.subject' => 'Your copy of {workspace} is ready',
            'ready.body' => 'Download it from the workspace\'s page. It is there for 7 days, and only owners can take it.',
            'ready.incomplete' => 'Some of it could not be read. The page and the README in the copy say what is missing.',
            'taken.subject' => '{who} downloaded the copy of {workspace}',
            'taken.body' => 'It holds the records and files of the workspace. If you didn\'t expect this, ask them, and check who owns the workspace.',
            'failed.subject' => 'The copy of {workspace} could not be made',
            'failed.body' => 'Nothing in the workspace changed. You can ask for it again from the workspace\'s page.',
            'cta' => 'Open the workspace\'s page',
        ],
        'ar' => [
            'asked.subject' => 'طلب {who} نسخة من كل ما في {workspace}',
            'asked.body' => 'تضم النسخة سجلات مساحة العمل وملفاتها، عدا ما لا يمكنك قراءته بنفسك. ولا يستطيع تنزيلها إلا المالكون، خلال 7 أيام. إن لم تكن تتوقع ذلك فاسأله، وراجع من يملك مساحة العمل.',
            'ready.subject' => 'نسختك من {workspace} جاهزة',
            'ready.body' => 'نزّلها من صفحة مساحة العمل. تبقى هناك 7 أيام، ولا يأخذها إلا المالكون.',
            'ready.incomplete' => 'تعذرت قراءة بعض محتوياتها. وتوضح الصفحة وملف README داخل النسخة ما ينقصها.',
            'taken.subject' => 'نزّل {who} نسخة {workspace}',
            'taken.body' => 'تضم النسخة سجلات مساحة العمل وملفاتها. إن لم تكن تتوقع ذلك فاسأله، وراجع من يملك مساحة العمل.',
            'failed.subject' => 'تعذر إعداد نسخة {workspace}',
            'failed.body' => 'لم يتغير شيء في مساحة العمل. يمكنك طلبها مرة أخرى من صفحة مساحة العمل.',
            'cta' => 'افتح صفحة مساحة العمل',
        ],
    ];

    public function __construct(
        private readonly PDO $db,
        private readonly NotificationDispatcher $dispatcher,
        private readonly FrontendUrls $urls,
        private readonly ?BrandedEmailSender $mail = null,
        private readonly ?ProfileEmailRepository $emails = null,
    ) {
    }

    public function asked(int $tenantId, int $exportId, int $byProfileId): void
    {
        $this->tell($tenantId, $exportId, $this->owners($tenantId, $byProfileId), 'asked', ['body'], $byProfileId);
    }

    public function ready(int $tenantId, int $exportId, bool $isComplete): void
    {
        $this->tell($tenantId, $exportId, $this->owners($tenantId), 'ready', $isComplete ? ['body'] : ['body', 'incomplete']);
    }

    public function taken(int $tenantId, int $exportId, int $byProfileId): void
    {
        $this->tell($tenantId, $exportId, $this->owners($tenantId, $byProfileId), 'taken', ['body'], $byProfileId);
    }

    public function failed(int $tenantId, int $exportId): void
    {
        $by = (new WorkspaceExports($this->db))->find($tenantId, $exportId)['requested_by_profile_id'] ?? null;
        if (is_int($by)) {
            $this->tell($tenantId, $exportId, [$by], 'failed', ['body']);
        }
    }

    /** @return list<int> */
    private function owners(int $tenantId, ?int $except = null): array
    {
        return array_values(array_filter(
            array_map('intval', array_column((new WorkspaceOwners($this->db))->list($tenantId), 'profile_id')),
            static fn (int $id): bool => $id !== $except
        ));
    }

    /**
     * @param list<int>    $to
     * @param list<string> $lines
     */
    private function tell(int $tenantId, int $exportId, array $to, string $what, array $lines, ?int $by = null): void
    {
        $language = $this->mail?->language($tenantId) === 'ar' ? 'ar' : 'en';
        $w = self::WORDS[$language];
        $workspace = $this->nameOf('SELECT name FROM tenants WHERE id = :id', $tenantId);
        $subject = strtr($w[$what . '.subject'], [
            '{workspace}' => $workspace,
            '{who}' => $by === null ? '' : $this->nameOf('SELECT display_name FROM profiles WHERE id = :id', $by),
        ]);
        $paragraphs = array_map(static fn (string $line): string => $w[$what . '.' . $line], $lines);
        $url = $this->urls->base() . '/workspaces/' . $tenantId;

        foreach ($to as $profileId) {
            try {
                $this->dispatcher->dispatch($tenantId, $profileId, self::TYPE . '.' . $what, [
                    'channels' => ['in_app'],
                    'subject'  => $subject,
                    'body'     => implode("\n", $paragraphs),
                    'data'     => ['export_id' => $exportId, 'url' => $url],
                ]);
            } catch (\Throwable $e) {
                ScrubbedErrorLog::failure('[workspace-export] in the app, to profile ' . $profileId, $e);
            }
            try {
                $email = trim((string) ($this->emails?->findPrimaryForProfile($profileId)['email'] ?? ''));
                if ($email !== '') {
                    $this->mail?->send($tenantId, $email, $subject, new EmailContent(
                        heading: $subject,
                        paragraphs: $paragraphs,
                        ctaLabel: $w['cta'],
                        ctaUrl: $url,
                        language: $language,
                    ), new EmailOptions(whileClosing: true));
                }
            } catch (\Throwable $e) {
                ScrubbedErrorLog::failure('[workspace-export] by email, to profile ' . $profileId, $e);
            }
        }
    }

    private function nameOf(string $sql, int $id): string
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute([':id' => $id]);
        $name = $stmt->fetchColumn();

        return is_string($name) ? $name : '';
    }
}
