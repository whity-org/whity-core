<?php

declare(strict_types=1);

namespace Whity\Sdk\Loyalty;

/**
 * Puts a customer's loyalty card in their phone's wallet (SDK 1.199, design
 * section 45 §11, register MK.29): Apple Wallet, Google Wallet, or both.
 *
 * An issuer makes cards and nothing else. Core keeps the programme and the
 * ledger, and says what a customer has in a {@see WalletPass}. An issuer never
 * adds points and never works a balance out.
 *
 * Every call names the workspace, because the certificate or the wallet account
 * is the workspace's own. Never fall back to the operator's.
 *
 * Throw {@see WalletPassException} when a card can't be made or changed. Run
 * {@see \Whity\Sdk\Testing\WalletPassIssuerContractTestCase} against yours;
 * {@see \Whity\Sdk\Testing\FakeWalletPassIssuer} stands in for a wallet in tests.
 *
 * Offer yours with {@see \Whity\Sdk\Contribute\PluginWalletPassIssuersInterface}
 * (SDK 1.201). Core has none of its own. When the wallet itself calls back,
 * implement {@see WalletPassServer}.
 */
interface WalletPassIssuer
{
    public const APPLE = 'apple';
    public const GOOGLE = 'google';

    /** Lowercase letters, digits and `-`, 2 to 40 of them. It never changes. */
    public function key(): string;

    /**
     * What staff read in settings, by language: `en` and `ar`.
     *
     * @return array<string, string>
     */
    public function label(): array;

    /**
     * The wallets this workspace has set up, {@see APPLE} and {@see GOOGLE}; none
     * when it hasn't set it up.
     *
     * @return list<string>
     */
    public function wallets(int $tenantId): array;

    /**
     * Make the card, or find the one already made for this {@see WalletPass::$id},
     * and say where the customer adds it. Asked twice, there is still one card.
     *
     * @param string $wallet one of {@see wallets()}
     * @return string an https address to open on their phone. It opens this card
     *                and no other, so it can't be guessed from another one.
     */
    public function issue(WalletPass $pass, string $wallet): string;

    /**
     * Show what the customer has now on every card made for it. Nothing happens
     * when there is none. Called from a background job, and may come late or
     * twice: the latest `asOf` wins.
     */
    public function update(WalletPass $pass): void;

    /** Mark the customer's cards as no longer valid. Nothing happens when there is none. */
    public function withdraw(int $tenantId, string $passId): void;
}
