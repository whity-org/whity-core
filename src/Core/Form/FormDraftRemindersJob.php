<?php

declare(strict_types=1);

namespace Whity\Core\Form;

use Whity\Sdk\JobInterface;

/** Queued hourly by the scheduler: {@see FormDraftReminders::run()} (WHIT-1762). */
final class FormDraftRemindersJob implements JobInterface
{
    public const NAME = 'core.forms.unfinished_reminders';

    /** @param \Closure(): FormDraftReminders $reminders */
    public function __construct(private readonly \Closure $reminders)
    {
    }

    public function handle(array $payload): array
    {
        return ['reminded' => ($this->reminders)()->run()];
    }
}
