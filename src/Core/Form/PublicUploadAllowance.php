<?php

declare(strict_types=1);

namespace Whity\Core\Form;

use Whity\Core\RateLimit\RateLimits;
use Whity\Core\Response;
use Whity\Core\Store\SharedStoreInterface;

/**
 * How much one address may still upload to one public form (WHIT-2078).
 *
 * The caller has already counted the try against the address, before the link was
 * looked at ({@see RateLimits::publicFormUploadPerAddress()}). Reaching this class
 * took a live link, so nothing here can tell anybody whether a link exists.
 *
 * Files are counted before they are read. What a file takes up is counted once it
 * is accepted, all of it or nothing, and given back when it could not be stored.
 * An unknown address is bounded by the form's own ceilings, as on every public
 * form route.
 */
final class PublicUploadAllowance
{
    private readonly string $form;

    public function __construct(
        private readonly SharedStoreInterface $store,
        private readonly ?string $address,
        int $tenantId,
        int $formId,
        private readonly int $filesAsked,
    ) {
        $this->form = $tenantId . ':' . $formId;
    }

    /** One more file to this form, before it is read. */
    public function tryOne(): ?Response
    {
        if ($this->address !== null) {
            $refused = RateLimits::publicFormFilesWaitingPerAddress()->blocked($this->store, $this->waitingKey())
                ?? RateLimits::publicFormUploadPerAddressAndForm($this->filesAsked)
                    ->take($this->store, 'pubform:upload:ip:' . $this->address . ':form:' . $this->form);
            if ($refused !== null) {
                return $refused;
            }
        }

        return RateLimits::publicFormUploadPerForm($this->filesAsked)->take($this->store, 'pubform:upload:form:' . $this->form);
    }

    /** Room for an accepted file of this size, or why there is none. */
    public function keep(int $bytes): ?Response
    {
        $taken = [];
        foreach ($this->ceilings($bytes) as [$rule, $key, $amount]) {
            $refused = $rule->take($this->store, $key, $amount);
            if ($refused !== null) {
                foreach ($taken as [$takenKey, $takenAmount]) {
                    $this->store->decrement($takenKey, $takenAmount);
                }

                return $refused;
            }
            $taken[] = [$key, $amount];
        }

        return null;
    }

    /** The file was not stored after all. */
    public function giveBack(int $bytes): void
    {
        foreach ($this->ceilings($bytes) as [, $key, $amount]) {
            $this->store->decrement($key, $amount);
        }
    }

    /** A sent form took this many files with it, so they wait no longer. */
    public function sent(int $files): void
    {
        if ($this->address !== null && $files > 0) {
            $this->store->decrement($this->waitingKey(), $files);
        }
    }

    /** @return list<array{0: \Whity\Core\RateLimit\RateLimitRule, 1: string, 2: int}> */
    private function ceilings(int $bytes): array
    {
        $size = max(1, (int) ceil($bytes / 1024));
        $ceilings = [[RateLimits::publicFormUploadSizePerForm(), 'pubform:upload:size:form:' . $this->form, $size]];
        if ($this->address !== null) {
            $ceilings[] = [RateLimits::publicFormUploadSizePerAddress(), 'pubform:upload:size:ip:' . $this->address, $size];
            $ceilings[] = [RateLimits::publicFormUploadSizePerAddressDaily(), 'pubform:upload:size:ip:' . $this->address . ':day', $size];
            $ceilings[] = [RateLimits::publicFormFilesWaitingPerAddress(), $this->waitingKey(), 1];
        }

        return $ceilings;
    }

    private function waitingKey(): string
    {
        return 'pubform:upload:waiting:ip:' . $this->address;
    }
}
