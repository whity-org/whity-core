<?php

declare(strict_types=1);

namespace Whity\Core\Observability;

use Throwable;

/**
 * The built-in, zero-infrastructure error tracker (WC-error-tracking).
 *
 * Writes into the app's own database ({@see ErrorGroupRepository}) and surfaces
 * in the admin error inbox. No extra container, no external service, nothing
 * leaves the deployment — the option for operators who want error tracking
 * without running Sentry's cluster or trusting a third party with exception
 * text from a multi-tenant system.
 *
 * FAIL-SAFE ABOVE ALL. This runs on the error path, frequently while something
 * is already broken. It must never throw, never block, and never turn a handled
 * 500 into a fatal — so every step is guarded and failure degrades to the error
 * log, which is where the exception was going anyway.
 *
 * Alerting is decided here but PERFORMED elsewhere: a new or regressed error
 * enqueues a durable job rather than sending mail inline. Talking to SMTP inside
 * a failing request would add latency exactly when the system is least able to
 * afford it, and a broken mail server would then break error capture too.
 */
final class InternalErrorTracker implements ErrorTracker
{
    public function __construct(
        private readonly ErrorGroupRepository $groups,
        private readonly ErrorScrubber $scrubber,
        private readonly ?string $environment = null,
        /** Invoked with the group id when operators should be alerted; null disables alerting. */
        private readonly mixed $alerter = null,
        private readonly ?ErrorReferenceRepository $references = null,
    ) {
    }

    /**
     * @param array<string, mixed> $context
     */
    public function captureException(Throwable $e, array $context = []): void
    {
        try {
            // The place to look is where it broke, not the route that answered.
            $at = $e instanceof HandledServerError ? ($e->getPrevious() ?? $e) : $e;
            $scrubbedMessage = $this->scrubber->message($e->getMessage());
            if ($at !== $e) {
                $scrubbedMessage .= ' (' . $this->scrubber->message($at->getMessage()) . ')';
            }

            // From the cleaned message, so one bug met with many values stays one entry.
            $fingerprint = ErrorFingerprint::fromParts($at::class, $scrubbedMessage, $at->getFile(), $at->getLine());
            if ($e instanceof BrowserError && $this->browserErrorsAreFull($fingerprint)) {
                return;
            }

            $outcome = $this->groups->record(
                $fingerprint,
                $this->scrubber->text($at::class),
                $scrubbedMessage,
                $this->scrubber->text($at->getFile()),
                $at->getLine() > 0 ? $at->getLine() : null,
                $this->scrubber->trace($at),
                $this->scrubber->context($context),
                $this->environment,
            );

            $reference = $context['request_id'] ?? null;
            if ($this->references !== null && is_string($reference)) {
                $tenantId = $context['tenant_id'] ?? null;
                $this->references->add($outcome['id'], $reference, is_int($tenantId) ? $tenantId : null);
            }

            // Anyone can send one of these, so none of them sends mail (WHIT-1765).
            if ($e instanceof BrowserError) {
                return;
            }

            // A 503 is often an answer on purpose: not set up, or down for
            // upkeep. It is on the list, and nobody is emailed about it.
            if ($e instanceof HandledServerError && $e->status !== 500) {
                return;
            }

            // Only the transitions a human needs to know about. A repeat of a
            // known, still-open error emails nobody: alert fatigue is how real
            // alerts stop being read.
            if ($this->alerter !== null && in_array($outcome['outcome'], ['new', 'regressed'], true)) {
                ($this->alerter)($outcome['id'], $outcome['outcome']);
            }
        } catch (Throwable $inner) {
            \Whity\Core\Log\ScrubbedErrorLog::write(
                '[error-tracker] internal capture failed: ' . $inner->getMessage()
                . ' (while handling: ' . $e::class . ')'
            );
        }
    }

    /**
     * Whether this is a new kind of browser error and the list has no room for one
     * (WHIT-1765). The operator then sees one entry that says so, counting what was left out.
     */
    private function browserErrorsAreFull(string $fingerprint): bool
    {
        if ($this->groups->findByFingerprint($fingerprint) !== null || $this->groups->countOfType(BrowserError::class) < BrowserError::MAX_ENTRIES) {
            return false;
        }
        $this->groups->record(
            hash('sha256', BrowserError::LIMIT_TYPE),
            BrowserError::LIMIT_TYPE,
            'The list already holds ' . BrowserError::MAX_ENTRIES . ' different browser errors. New ones are left out until older ones expire; the ones listed are still counted.',
            null,
            null,
            null,
            [],
            $this->environment,
        );

        return true;
    }
}
