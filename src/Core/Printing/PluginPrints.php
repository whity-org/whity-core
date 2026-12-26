<?php

declare(strict_types=1);

namespace Whity\Core\Printing;

use Closure;
use Whity\Core\Audit\Actor;
use Whity\Core\Audit\AuditContext;
use Whity\Core\Document\Render\DocumentRenderRejectedException;
use Whity\Core\Document\Render\RenderedDocument;
use Whity\Core\Document\Render\RenderServiceUnavailableException;
use Whity\Core\Plugin\SignedInPerson;
use Whity\Core\RateLimit\RateLimits;
use Whity\Core\RBAC\CorePermissions;
use Whity\Auth\RoleChecker;
use Whity\Core\Store\SharedStoreInterface;
use Whity\Sdk\Http\Request;
use Whity\Sdk\Printing\Label;
use Whity\Sdk\Printing\PrinterChoice;
use Whity\Sdk\Printing\Printing;
use Whity\Sdk\Printing\PrintRefused;
use Whity\Sdk\Printing\PrintStatus;
use Whity\Sdk\Printing\Receipt;

/**
 * What a plugin prints (WHIT-2155, SDK 1.291). `$plugin` is always the slug the
 * loader gave the plugin, and who asks is read from core's own record: never
 * from what the plugin says.
 *
 * @phpstan-import-type Printer from Printers
 * @phpstan-import-type Job from PrintJobs
 */
final class PluginPrints
{
    /** What {@see PrintJobs::create()} answers when it makes nothing, in the plugin's words. */
    private const REFUSALS = [
        PrintAccess::OFF => [PrintRefused::OFF, 'Printing is turned off in this workspace.'],
        PrintAccess::NO_PERMISSION => [PrintRefused::NO_PERMISSION, 'They may not print here.'],
        'key_reused' => [PrintRefused::KEY_REUSED, 'This key was already used for a different print. Use a new one for each print.'],
        'too_many_copies' => [PrintRefused::TOO_MANY_COPIES, 'That is more copies than this printer allows in one go.'],
        'bad_document' => [PrintRefused::BAD_CONTENT, 'This can\'t be printed.'],
        'not_a_receipt' => [PrintRefused::BAD_CONTENT, 'This is wider than a receipt.'],
        'too_long' => [PrintRefused::BAD_CONTENT, 'This receipt is too long.'],
        'renderer_outdated' => [PrintRefused::UNAVAILABLE, 'The print service needs an update.'],
        'renderer_away' => [PrintRefused::UNAVAILABLE, 'The print service isn\'t answering. Try again in a minute.'],
        'wrong_label_size' => [PrintRefused::WRONG_LABEL_SIZE, 'These labels are not the size this printer is set up for.'],
        'outside_print_area' => [PrintRefused::OUTSIDE_PRINT_AREA, 'Part of a label is where the printer can\'t print. Leave more room at the edges.'],
        'line_full' => [PrintRefused::LINE_FULL, 'Too many prints are waiting for this printer.'],
    ];

    /** @param Closure(array<string, mixed>): RenderedDocument $draw a receipt's payload, as a PDF */
    public function __construct(
        private readonly PrintJobs $jobs,
        private readonly Printers $printers,
        private readonly PrintAccess $access,
        private readonly PrintComputers $computers,
        private readonly RoleChecker $roles,
        private readonly PagesForPrinter $pages,
        private readonly Closure $draw,
        private readonly ?SharedStoreInterface $limits = null,
    ) {
    }

    /** @return list<PrinterChoice> */
    public function printers(int $tenantId, string $plugin, ?Request $request, string $purpose): array
    {
        $profileId = self::asker($plugin, $request);
        if ($profileId === null) {
            return [];
        }
        $online = [];
        foreach ($this->computers->list($tenantId) as $computer) {
            $online[$computer['id']] = $this->computers->isOnline($computer);
        }

        return array_map(static fn (array $printer): PrinterChoice => new PrinterChoice(
            $printer['id'],
            (string) $printer['name'],
            ($online[$printer['computer_id']] ?? false) && $printer['missing_since'] === null,
            Printers::maxCopies($printer),
        ), $this->fitting($tenantId, $plugin, $profileId, $purpose));
    }

    public function receipt(int $tenantId, string $plugin, ?Request $request, Receipt $receipt, string $key, int $copies, ?int $printerId): PrintStatus
    {
        $payload = ReceiptPayload::of($receipt);
        if ($payload['content'] === []) {
            throw new PrintRefused(PrintRefused::BAD_CONTENT, 'There is nothing on this receipt.');
        }

        return $this->print($tenantId, $plugin, $request, Printing::RECEIPT, [$receipt->isRightToLeft(), $receipt->lines()], $key, $copies, $printerId, function (array $printer) use ($payload): array|string {
            try {
                $pdf = ($this->draw)($payload)->bytes;
            } catch (DocumentRenderRejectedException) {
                return 'bad_document';
            } catch (RenderServiceUnavailableException) {
                return 'renderer_away';
            }

            return $this->pages->make($pdf, $printer);
        });
    }

    /** @param array<mixed> $labels what the plugin gave: checked here */
    public function labels(int $tenantId, string $plugin, ?Request $request, array $labels, string $key, int $copies, ?int $printerId): PrintStatus
    {
        $first = $labels[array_key_first($labels) ?? 0] ?? null;
        $parts = [];
        foreach ($labels as $label) {
            if (!$label instanceof Label || !$first instanceof Label || $label->widthMm !== $first->widthMm || $label->heightMm !== $first->heightMm) {
                throw new PrintRefused(PrintRefused::BAD_CONTENT, 'Labels that print together are all of one size.');
            }
            $parts[] = $label->parts();
        }
        $document = LabelDocument::read(['width' => $first?->widthMm, 'height' => $first?->heightMm, 'labels' => $parts]);
        if (is_string($document)) {
            throw new PrintRefused(PrintRefused::BAD_CONTENT, $document);
        }

        return $this->print($tenantId, $plugin, $request, Printing::LABEL, $document->json, $key, $copies, $printerId, static fn (array $printer): array|string => LabelsForPrinter::make($document, $printer, $copies));
    }

    public function status(int $tenantId, string $plugin, ?Request $request, string $key): ?PrintStatus
    {
        $profileId = self::asker($plugin, $request);
        $this->jobs->settle($tenantId);
        $job = $this->jobs->ofPlugin($tenantId, $plugin, $key);

        return $job === null || $profileId === null || !$this->mayHear($job, $profileId) ? null : self::told($job, $profileId, true);
    }

    /**
     * Whether this person may hear about a print at all: their own, or one like
     * they could have made.
     *
     * @param Job $job
     */
    private function mayHear(array $job, int $profileId): bool
    {
        return $job['profile_id'] === $profileId || $this->roles->hasPermissionForProfile($profileId, CorePermissions::PRINTERS_PRINT, $job['tenant_id']);
    }

    /**
     * @param array<mixed> $content what is on it, for telling another print with the same key apart
     * @param Closure(Printer): (array{type: string, bytes: string}|string) $make
     */
    private function print(int $tenantId, string $plugin, ?Request $request, string $purpose, array $content, string $key, int $copies, ?int $printerId, Closure $make): PrintStatus
    {
        if (preg_match('/^[\x21-\x7E]{8,100}$/D', $key) !== 1) {
            throw new PrintRefused(PrintRefused::BAD_KEY, 'A key has 8 to 100 letters, digits or signs, without spaces.');
        }
        $profileId = self::asker($plugin, $request);
        if ($profileId === null) {
            throw new PrintRefused(PrintRefused::NOT_THEM, 'Only a signed-in person, or the plugin itself in its own job, can print.');
        }
        $asked = hash('sha256', json_encode([$purpose, $content], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        // Before a printer is looked for: it may be another one by now, or none.
        $before = $this->jobs->ofPlugin($tenantId, $plugin, $key);
        if ($before !== null) {
            if (!$this->mayHear($before, $profileId)) {
                throw self::refused(PrintAccess::NO_PERMISSION);
            }
            if ($before['asked_sha256'] !== $asked || $before['copies'] !== $copies || ($printerId !== null && $printerId !== $before['printer_id'])) {
                throw self::refused('key_reused');
            }
            $this->jobs->settle($tenantId);

            return self::told($this->jobs->ofPlugin($tenantId, $plugin, $key) ?? $before, $profileId, true);
        }
        $printer = $this->choose($tenantId, $plugin, $profileId, $purpose, $printerId);
        if ($this->limits !== null && RateLimits::printsPerPerson()->take($this->limits, "printing:person:{$tenantId}:{$profileId}") !== null) {
            throw new PrintRefused(PrintRefused::TOO_FAST, 'That is too many prints in a minute.');
        }
        $made = $this->jobs->create($tenantId, $profileId, $printer, $purpose, $key, $copies, static fn (): array|string => $make($printer), $plugin, asked: $asked);
        if (is_string($made)) {
            throw self::refused($made);
        }

        return self::told($made['job'], $profileId, !$made['new']);
    }

    /**
     * The person who made this request, or in a job the plugin's own account.
     * An AI app, an API key and another plugin's job are nobody here.
     */
    private static function asker(string $plugin, ?Request $request): ?int
    {
        if ($request !== null) {
            return SignedInPerson::of($request);
        }
        $actor = AuditContext::getActor();

        return $actor->kind === Actor::PLUGIN && $actor->plugin === $plugin ? $actor->profileId : null;
    }

    /** @return Printer */
    private function choose(int $tenantId, string $plugin, int $profileId, string $purpose, ?int $printerId): array
    {
        $fitting = $this->fitting($tenantId, $plugin, $profileId, $purpose);
        if ($printerId !== null) {
            $fitting = array_values(array_filter($fitting, static fn (array $printer): bool => $printer['id'] === $printerId));
        }
        if (count($fitting) > 1) {
            throw new PrintRefused(PrintRefused::CHOOSE, 'More than one printer fits. Let the person choose one.');
        }
        if ($fitting !== []) {
            return $fitting[0];
        }
        if (!$this->access->isOn($tenantId)) {
            throw self::refused(PrintAccess::OFF);
        }
        if (!$this->roles->hasPermissionForProfile($profileId, CorePermissions::PRINTERS_PRINT, $tenantId)) {
            throw self::refused(PrintAccess::NO_PERMISSION);
        }

        throw self::refused(PrintAccess::PRINTER_OFF);
    }

    /** @return list<Printer> the ones this plugin may use for this person */
    private function fitting(int $tenantId, string $plugin, int $profileId, string $purpose): array
    {
        if (!in_array($purpose, [Printing::RECEIPT, Printing::LABEL], true)) {
            return [];
        }

        return array_values(array_filter(
            $this->printers->all($tenantId),
            fn (array $printer): bool => $printer['kind'] === $purpose && $this->access->refusal($tenantId, $profileId, $printer, $purpose, $plugin) === null,
        ));
    }

    /**
     * Somebody else's print is its state and nothing more: not where it came
     * out, nor what about that person stopped it.
     *
     * @param Job $job
     */
    private static function told(array $job, int $profileId, bool $already): PrintStatus
    {
        $theirs = $job['profile_id'] === $profileId;

        return new PrintStatus($job['state'], $theirs ? $job['reason'] : null, $theirs ? $job['printer_name'] : '', $already);
    }

    private static function refused(string $code): PrintRefused
    {
        // The rest is about one printer that can't be used (any more).
        return new PrintRefused(...(self::REFUSALS[$code] ?? [PrintRefused::NO_PRINTER, 'No printer for this may be used here. An admin can allow one in Settings, under Printers.']));
    }
}
