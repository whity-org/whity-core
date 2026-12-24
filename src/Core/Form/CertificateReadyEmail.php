<?php

declare(strict_types=1);

namespace Whity\Core\Form;

use PDO;
use Whity\Core\Document\RouteTemplate\GuidedReviewEmail;
use Whity\Core\i18n\LocalizedText;
use Whity\Core\Identity\ProfileEmailRepository;
use Whity\Core\Mail\BrandedEmailSender;
use Whity\Core\Mail\EmailContent;
use Whity\Core\Mail\EmailOptions;

/**
 * "Your certificate is ready" (WHIT-1866): the one email that tells an applicant
 * their application was approved, where the certificate is signed by hand. It
 * says where to collect it; the certificate itself is not in it.
 *
 * Whoever sends it reads it first: {@see preview()} and {@see send()} are made of
 * the same {@see letter()}. It is a decision, so the same choice turns it off.
 */
final class CertificateReadyEmail
{
    public function __construct(
        private readonly PDO $db,
        private readonly GuidedReviewEmail $reviews,
        private readonly ProfileEmailRepository $emails,
        private readonly BrandedEmailSender $sender,
        /** The app's base URL ("https://app.example.com"). */
        private readonly string $appUrl,
    ) {
    }

    /**
     * Every word of it but the place. Null when nobody is known to have sent it.
     *
     * @param array<string, mixed> $route
     * @return array{emailed: bool, email: array{language: string, subject: string, heading: string, before: string, title: string, after: string, button: string}}|null
     */
    public function preview(int $tenantId, array $route): ?array
    {
        $letter = $this->letter($tenantId, $route, true);

        return $letter === null ? null : ['emailed' => $this->sender->canDeliver() && $letter['to'] !== null, 'email' => $letter['words']];
    }

    /** @param array<string, mixed> $route */
    public function send(int $tenantId, array $route, string $place): bool
    {
        $letter = $this->letter($tenantId, $route);
        if ($letter === null || $letter['to'] === null) {
            return false;
        }
        $words = $letter['words'];
        ['address' => $address, 'replyTo' => $replyTo] = $this->sender->workspaceContact($tenantId, $words['language']);

        return $this->sender->send(
            $tenantId,
            $letter['to'],
            $words['subject'],
            new EmailContent(
                heading: $words['heading'],
                ctaLabel: $words['button'],
                ctaUrl: rtrim($this->appUrl, '/') . '/admin/x/my-form-submissions?id=' . (int) $route['subject_id'],
                notice: implode(' · ', array_filter([$this->sender->branding($tenantId)->siteName, $address])),
                language: $words['language'],
                leadLine: ['before' => $words['before'], 'strong' => $words['title'], 'after' => $words['after']],
                quote: $place,
            ),
            new EmailOptions(replyTo: $replyTo),
        );
    }

    /**
     * @param array<string, mixed> $route
     * @param bool $shown for somebody else to read, rather than to be sent
     * @return array{to: string|null, words: array{language: string, subject: string, heading: string, before: string, title: string, after: string, button: string}}|null
     */
    private function letter(int $tenantId, array $route, bool $shown = false): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT s.submitted_by_profile_id, f.name AS form_name
               FROM form_submissions s JOIN forms f ON f.id = s.form_id AND f.tenant_id = s.tenant_id
              WHERE s.tenant_id = :tid AND s.id = :id'
        );
        $stmt->execute([':tid' => $tenantId, ':id' => (int) $route['subject_id']]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || $row['submitted_by_profile_id'] === null) {
            return null;
        }
        $applicant = (int) $row['submitted_by_profile_id'];
        $to = $this->sender->gate()->allows($tenantId, $applicant, FormDecisionEmail::TYPE)
            ? trim((string) ($this->emails->findPrimaryForProfile($applicant)['email'] ?? ''))
            : '';
        $language = $this->sender->language($tenantId);
        $ar = $language === 'ar';
        $form = LocalizedText::decode((string) $row['form_name'], languages: LocalizedText::BILINGUAL);
        $title = $this->reviews->titleOf($tenantId, (int) $route['subject_id'])
            ?? (($form[$language] ?? '') !== '' ? $form[$language] : LocalizedText::resolve($form));
        $name = $this->reviews->nameOf($tenantId, $applicant, $shown);
        $heading = $ar ? 'شهادتك جاهزة' : 'Your certificate is ready';

        return [
            'to' => $to !== '' ? $to : null,
            'words' => [
                'language' => $language,
                // A mail server may refuse a very long line.
                'subject' => mb_substr($heading . ': ' . $title, 0, 200),
                'heading' => $heading,
                'before' => $ar ? ($name !== '' ? "مرحباً {$name}، " : '') . 'تمت الموافقة على ' : ($name !== '' ? "Hello {$name}, " : ''),
                'title' => $title,
                'after' => $ar ? '. الشهادة الموقّعة بانتظارك هنا:' : ' is approved. The signed certificate waits for you here:',
                'button' => $ar ? 'اعرض ما أرسلته' : 'See what you sent',
            ],
        ];
    }
}
