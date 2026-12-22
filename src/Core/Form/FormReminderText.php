<?php

declare(strict_types=1);

namespace Whity\Core\Form;

use Whity\Core\Mail\EmailContent;

/**
 * The words of a reminder about an unfinished form (WHIT-1762), in the person's
 * language: that it has not been sent, when it was last saved, where they stopped and
 * one button that opens it there.
 */
final class FormReminderText
{
    /**
     * @param array{number: int, total: int, review: bool} $at
     * @param string $stepTitle The step's own title, '' when it has none.
     */
    public function __construct(
        private readonly bool $arabic,
        private readonly string $form,
        private readonly string $workspace,
        private readonly string $name,
        private readonly array $at,
        private readonly string $stepTitle,
        private readonly ?string $savedAt,
        /** Whether another reminder may follow this one. */
        private readonly bool $another,
    ) {
    }

    public function subject(): string
    {
        return ($this->arabic ? 'لم يُرسل بعد: ' : 'Not sent yet: ') . $this->form;
    }

    /** "Step 9 of 10: Attachments", or null for a form without steps. */
    public function step(): ?string
    {
        if ($this->at['total'] <= 1) {
            return null;
        }
        $title = $this->at['review'] ? ($this->arabic ? 'المراجعة' : 'Review') : $this->stepTitle;

        return ($this->arabic
            ? 'الخطوة ' . $this->at['number'] . ' من ' . $this->at['total']
            : 'Step ' . $this->at['number'] . ' of ' . $this->at['total']) . ($title !== '' ? ': ' . $title : '');
    }

    /** The notice in the app: one line under the subject. */
    public function notice(): string
    {
        $step = $this->step();

        return $this->arabic
            ? ($step !== null ? 'توقفت عند: ' . $step . '. ' : '') . 'إجاباتك محفوظة، افتحه لتكمل.'
            : ($step !== null ? 'You stopped at: ' . $step . '. ' : '') . 'Your answers are saved. Open it to carry on.';
    }

    public function email(string $openUrl, string $stopUrl, ?string $address): EmailContent
    {
        $ar = $this->arabic;
        $rows = [];
        if ($this->savedAt !== null) {
            $rows[] = [$ar ? 'آخر حفظ' : 'Last saved', $this->savedAt];
        }
        $step = $this->step();
        if ($step !== null) {
            $rows[] = [$ar ? 'توقفت عند' : 'You stopped at', $step];
        }
        $hello = $this->name === '' ? '' : ($ar ? 'مرحباً ' . $this->name . '، ' : 'Hello ' . $this->name . ', ');

        return new EmailContent(
            heading: $ar ? 'لم تُرسل طلبك بعد' : 'You have not sent it yet',
            paragraphs: [$ar
                ? $hello . 'بدأت تعبئة «' . $this->form . '» لدى ' . $this->workspace . '، لكن طلبك لم يُرسل بعد، ولن يصل إليهم حتى ترسله.'
                : ($hello === '' ? 'You' : $hello . 'you') . ' started “' . $this->form . '” with ' . $this->workspace . ', but it has not been sent yet. They will not receive it until you send it.'],
            ctaLabel: $ar ? 'أكمل من حيث توقفت' : 'Carry on where you stopped',
            ctaUrl: $openUrl,
            footnote: $ar
                ? 'إجاباتك وملفاتك محفوظة، ويمكنك إكمال الباقي على أكثر من مرة.'
                : 'Your answers and files are saved. You can finish the rest in more than one go.',
            preheader: $ar ? 'إجاباتك محفوظة. أكمل من حيث توقفت.' : 'Your answers are saved. Carry on where you stopped.',
            rows: $rows,
            notice: implode(' · ', array_filter([$this->workspace, $address])),
            language: $ar ? 'ar' : 'en',
            linkLine: $this->another ? [
                'before' => $ar ? 'قد نذكّرك مرة أخيرة. لا تريد ذلك؟ ' : 'We may remind you one last time. Rather not? ',
                'label' => $ar ? 'أوقف التذكير بهذا النموذج' : 'Stop reminders about this form',
                'url' => $stopUrl,
                'after' => '',
            ] : null,
            smallNote: $this->another ? null : ($ar ? 'لن نذكّرك بهذا النموذج مرة أخرى.' : 'We will not remind you about this form again.'),
        );
    }
}
