<?php

declare(strict_types=1);

namespace Whity\Core\Mail;

use Closure;

/**
 * A {@see Mailer} that defers construction of the real transport until send time
 * (WC-email).
 *
 * The mail transport is settings-driven, so building it requires reading the
 * global settings from the database. Doing that at worker BOOT would (a) make a
 * transient DB issue or a lagging migration crash every FrankenPHP worker, and
 * (b) freeze the transport for the worker's lifetime, so a settings change would
 * need a restart. Wrapping the factory in this decorator fixes both: the mailer
 * is built fresh on each {@see send()}, so it always reflects the current
 * settings and a build failure is isolated to the individual send (email is a
 * best-effort side channel) rather than taking down the process.
 *
 * The factory itself ({@see MailerFactory::fromSettings}) is written to never
 * throw on a settings-read failure — it degrades to {@see NullMailer} — so a send
 * only ever surfaces a genuine transport error ({@see MailException}), which
 * callers already treat as non-fatal.
 */
final class LazyMailer implements Mailer, ThreadedMailer
{
    /** @var Closure(): Mailer */
    private Closure $factory;

    /**
     * @param Closure(): Mailer $factory Builds the concrete transport on demand.
     * @param MailFailures|null $failures Where a send that failed is counted, for the operator (WHIT-2074).
     */
    public function __construct(Closure $factory, private readonly ?MailFailures $failures = null)
    {
        $this->factory = $factory;
    }

    /**
     * Whether a message sent now would leave this server. False when email is
     * off (no transport, or an unfinished one) or only written to the log.
     */
    public function delivers(): bool
    {
        $mailer = ($this->factory)();

        return !$mailer instanceof NullMailer && !$mailer instanceof LogMailer;
    }

    public function send(string $toEmail, string $subject, string $textBody, ?string $htmlBody = null): void
    {
        // WHIT-991: no mail from a proposal preview.
        \Whity\Core\Sandbox\SideEffectGuard::assertAllowed('Sending mail');
        $this->counted(fn () => ($this->factory)()->send($toEmail, $subject, $textBody, $htmlBody));
    }

    /**
     * Messages (ADR 0016). A transport that cannot carry the headers still
     * sends the mail; only its threading is lost.
     */
    public function sendThreaded(OutgoingEmail $email): void
    {
        \Whity\Core\Sandbox\SideEffectGuard::assertAllowed('Sending mail');
        $this->counted(function () use ($email): void {
            $mailer = ($this->factory)();
            if ($mailer instanceof ThreadedMailer) {
                $mailer->sendThreaded($email);

                return;
            }
            $mailer->send($email->to, $email->subject, $email->textBody, $email->htmlBody);
        });
    }

    /** @param Closure(): void $send */
    private function counted(Closure $send): void
    {
        try {
            $send();
        } catch (\Throwable $e) {
            $this->failures?->note();

            throw $e;
        }
    }
}
