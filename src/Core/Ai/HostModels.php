<?php

declare(strict_types=1);

namespace Whity\Core\Ai;

use Whity\Core\Audit\AuditContext;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Ai\ModelEvent;
use Whity\Sdk\Ai\ModelRefused;
use Whity\Sdk\Ai\ModelReply;
use Whity\Sdk\Ai\ModelRequest;
use Whity\Sdk\Ai\Models;

/**
 * The host's {@see Models} (SDK 1.222, WHIT-1631): one interface over the
 * Anthropic Messages API, the Google Gemini API and the local runner.
 *
 * For each call it takes the workspace from the request it runs in, picks the
 * provider (the request's, else the workspace's choice in
 * {@see self::DEFAULT_PROVIDER_SETTING}, else the first that has a key:
 * Anthropic, Google, then the local runner), picks the key ({@see AiKeys}),
 * resolves a tier to that provider's model, calls it and records the tokens
 * in {@see AiUsageLedger}.
 *
 * It runs no tool. Tool calls come back in the reply for the caller, whose
 * own approval rules (proposals, an agent's Off / Ask first / Allowed) decide
 * what happens; which provider answered changes none of that.
 */
final class HostModels implements Models
{
    public const DEFAULT_PROVIDER_SETTING = 'ai.default_provider';

    /** @var array<string, Provider> */
    private readonly array $providers;
    private readonly \Closure $workspace;
    private readonly \Closure $person;

    /**
     * @param list<Provider>          $providers
     * @param (\Closure(): ?int)|null $workspace the call's workspace; {@see TenantContext} by default
     * @param (\Closure(): ?int)|null $person    the person it runs for; {@see AuditContext} by default
     */
    public function __construct(
        array $providers,
        private readonly AiKeys $keys,
        private readonly AiUsageLedger $ledger,
        private readonly TenantSettingsRepository $settings,
        ?\Closure $workspace = null,
        ?\Closure $person = null,
    ) {
        $byId = [];
        foreach ($providers as $provider) {
            $byId[$provider->id()] = $provider;
        }
        $this->providers = $byId;
        $this->workspace = $workspace ?? static fn (): ?int => TenantContext::getTenantId();
        $this->person = $person ?? static fn (): ?int => AuditContext::getActorUserId();
    }

    public function available(): array
    {
        $tenantId = ($this->workspace)();
        if ($tenantId === null) {
            return [];
        }
        $out = [];
        foreach ($this->order($tenantId) as $id) {
            $source = $this->source($tenantId, $id);
            if ($source === null) {
                continue;
            }
            $provider = $this->providers[$id];
            $out[] = [
                'provider' => $id,
                'models' => $provider->models(),
                'source' => $source,
                'tools' => $provider->supportsTools(),
                'streams' => $provider->streams(),
            ];
        }

        return $out;
    }

    public function ask(ModelRequest $request): ModelReply
    {
        return $this->call($request, null);
    }

    public function stream(ModelRequest $request, callable $onEvent): ModelReply
    {
        return $this->call($request, $onEvent);
    }

    public function countTokens(ModelRequest $request): int
    {
        [$provider, $key] = $this->pick($request);

        return $provider->countTokens($request, $this->model($provider, $request), $key['key']);
    }

    /** @param (callable(ModelEvent): void)|null $onEvent */
    private function call(ModelRequest $request, ?callable $onEvent): ModelReply
    {
        [$provider, $key, $tenantId] = $this->pick($request);
        if ($request->tools !== [] && !$provider->supportsTools()) {
            throw new ModelRefused(ModelRefused::NOT_AVAILABLE, 'This provider can\'t offer tools to the model.', $provider->id());
        }
        $reply = $provider->send($request, $this->model($provider, $request), $key['key'], $onEvent);
        $this->ledger->record($tenantId, $reply, $key['source'], $request->purpose, $request->agentId, ($this->person)());

        return $reply;
    }

    /**
     * @return array{0: Provider, 1: array{key: string, source: string}, 2: int}
     * @throws ModelRefused
     */
    private function pick(ModelRequest $request): array
    {
        $tenantId = ($this->workspace)();
        if ($tenantId === null) {
            throw new ModelRefused(ModelRefused::NOT_AVAILABLE, 'A model is asked from inside a workspace.');
        }
        $candidates = $request->provider !== null ? [$request->provider] : $this->order($tenantId);
        foreach ($candidates as $id) {
            $provider = $this->providers[$id] ?? null;
            if ($provider === null) {
                continue;
            }
            if ($provider instanceof LocalRunnerProvider) {
                if ($this->localServes($provider, $tenantId)) {
                    return [$provider, ['key' => '', 'source' => 'local'], $tenantId];
                }
                continue;
            }
            $key = $this->keys->resolve($tenantId, $id);
            if ($key !== null) {
                return [$provider, $key, $tenantId];
            }
        }

        throw new ModelRefused(
            ModelRefused::NO_KEY,
            $request->provider !== null
                ? 'There is no key for this provider in this workspace.'
                : 'No AI model is set up for this workspace yet. Add a key under Settings, AI models.',
            $request->provider,
        );
    }

    private function model(Provider $provider, ModelRequest $request): string
    {
        return $request->isTier() ? $provider->models()[$request->model] : $request->model;
    }

    /** @return list<string> the providers in the order this workspace tries them */
    private function order(int $tenantId): array
    {
        $chosen = $this->settings->valuesFor($tenantId, [self::DEFAULT_PROVIDER_SETTING])[self::DEFAULT_PROVIDER_SETTING] ?? null;
        $order = [Models::ANTHROPIC, Models::GOOGLE, Models::LOCAL];
        if (is_string($chosen) && in_array($chosen, $order, true)) {
            $order = array_values(array_unique([$chosen, ...$order]));
        }

        return array_values(array_filter($order, fn (string $id): bool => isset($this->providers[$id])));
    }

    /** The server's own runner is the operator's, shared like the operator's keys. */
    private function localServes(LocalRunnerProvider $provider, int $tenantId): bool
    {
        return $provider->configured()
            && ($tenantId === SettingsService::SYSTEM_TENANT_ID || $this->keys->sharesInstanceKeys());
    }

    /** @return 'workspace'|'instance'|'environment'|'local'|null */
    private function source(int $tenantId, string $id): ?string
    {
        $provider = $this->providers[$id];
        if ($provider instanceof LocalRunnerProvider) {
            return $this->localServes($provider, $tenantId) ? 'local' : null;
        }

        return $this->keys->resolve($tenantId, $id)['source'] ?? null;
    }
}
