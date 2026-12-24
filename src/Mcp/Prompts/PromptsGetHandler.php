<?php

declare(strict_types=1);

namespace Whity\Mcp\Prompts;

use Whity\Auth\RoleChecker;
use Whity\Auth\TokenValidator;
use Whity\Core\Tenant\TenantContext;
use Whity\Mcp\Auth\AgentScopeGrant;
use Whity\Mcp\Auth\OAuth\OAuthTokenRefusedException;
use Whity\Mcp\JsonRpc\ErrorCode;
use Whity\Mcp\JsonRpc\McpException;
use Whity\Mcp\JsonRpc\MethodHandler;
use Whity\Mcp\Auth\McpScope;
use Whity\Mcp\Auth\McpPrincipal;
use Whity\Mcp\Tools\ToolSurfaceRequest;

/**
 * MCP prompts/get handler (WC-7755fc38).
 *
 * Retrieves a named prompt template, validates any required arguments, enforces
 * RBAC for protected prompts, substitutes {{arg_name}} placeholders with
 * caller-supplied values, and returns the rendered messages in MCP format.
 *
 * Open prompts (no requiredRole / requiredPermission) can be retrieved by any
 * caller including unauthenticated ones. Protected prompts throw UNAUTHENTICATED
 * when the bearer token is absent and FORBIDDEN when the caller lacks the grant.
 */
final class PromptsGetHandler implements MethodHandler
{
    public function __construct(
        private readonly PromptRegistry $registry,
        private readonly RoleChecker    $roleChecker,
        private readonly TokenValidator $tokenValidator,
        // SDK 1.80 (WHIT-993): whether a plugin is still granted agent context,
        // asked on every call so a revoke applies at once. Null: trust the registry.
        private readonly ?\Closure $pluginGranted = null,
    ) {}

    /**
     * @param array<string, mixed>|null $params
     * @throws McpException On validation failures, unknown prompt name, or RBAC denial.
     */
    public function __invoke(?array $params, ?string $bearerToken): mixed
    {
        // 1. Validate name parameter.
        $name = $params['name'] ?? null;
        if (!is_string($name) || $name === '') {
            throw new McpException(ErrorCode::INVALID_PARAMS, 'Missing required parameter: name');
        }

        // 2. Look up the prompt.
        $prompt = $this->registry->find($name);
        // WHIT-1730: on a split, a prompt outside it doesn't exist.
        if ($prompt === null || !ToolSurfaceRequest::fromParams($params)->serves($prompt->toolset)
            || ($prompt->plugin !== null && $this->pluginGranted !== null && !($this->pluginGranted)($prompt->plugin))) {
            throw new McpException(ErrorCode::METHOD_NOT_FOUND, "Unknown prompt: {$name}");
        }

        // 3. The areas the person chose, for open prompts too (WHIT-1730).
        $principal = $this->principalOf($bearerToken);
        if ($principal !== null && !McpScope::of($principal)->reachesInto($prompt->toolset)) {
            throw new McpException(ErrorCode::FORBIDDEN, 'Forbidden');
        }

        // 4. Enforce RBAC for protected prompts.
        if (!$prompt->isOpen()) {
            if ($principal === null) {
                throw new McpException(ErrorCode::UNAUTHENTICATED, 'Unauthenticated');
            }
            $tenantId = TenantContext::getTenantId();
            if ($tenantId === null) {
                throw new McpException(ErrorCode::UNAUTHENTICATED, 'No tenant context');
            }
            if (!McpScope::of($principal)->allowsPermission($prompt->requiredPermission)) {
                throw new McpException(ErrorCode::FORBIDDEN, 'Forbidden');
            }
            // #2266: an agent's grant holds here as on tools/call. No approval
            // flow, so only Allowed passes.
            if (!AgentScopeGrant::permitsRead($principal, $prompt->requiredPermission)) {
                throw new McpException(ErrorCode::FORBIDDEN, 'This agent is not granted this operation.');
            }
            if ($prompt->requiredPermission !== null) {
                if (!$this->roleChecker->hasPermissionForProfile($principal->userId, $prompt->requiredPermission, $tenantId)) {
                    throw new McpException(ErrorCode::FORBIDDEN, 'Forbidden');
                }
            } elseif ($prompt->requiredRole !== null) {
                if (!$this->roleChecker->hasRoleForProfile($principal->userId, $prompt->requiredRole, $tenantId)) {
                    throw new McpException(ErrorCode::FORBIDDEN, 'Forbidden');
                }
            }
        }

        // 5. Collect and validate arguments.
        /** @var array<string, string> $arguments */
        $arguments = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];

        foreach ($prompt->arguments as $arg) {
            if ($arg->required && !array_key_exists($arg->name, $arguments)) {
                throw new McpException(
                    ErrorCode::INVALID_PARAMS,
                    "Missing required argument: {$arg->name}",
                );
            }
        }

        // 6. Render messages with argument substitution.
        $messages = [];
        foreach ($prompt->messages as $message) {
            $text       = $this->substituteArguments($message->content, $arguments);
            $messages[] = [
                'role'    => $message->role,
                'content' => ['type' => 'text', 'text' => $text],
            ];
        }

        return [
            'description' => $prompt->description,
            'messages'    => $messages,
        ];
    }

    /** The caller, by every bearer the Dispatcher accepts, not only MCP tokens (#2202), or null. */
    private function principalOf(?string $bearerToken): ?McpPrincipal
    {
        if ($bearerToken === null) {
            return null;
        }
        try {
            return $this->tokenValidator->validateBearerForMcp($bearerToken);
        } catch (OAuthTokenRefusedException) {
            return null;
        }
    }

    /**
     * Replace {{arg_name}} placeholders with provided argument values.
     * Unmatched placeholders (optional args not supplied) are left unchanged.
     *
     * @param array<string, string> $arguments
     */
    private function substituteArguments(string $template, array $arguments): string
    {
        return (string) preg_replace_callback(
            '#\{\{([a-zA-Z_][a-zA-Z0-9_]*)\}\}#',
            static fn (array $m): string => $arguments[$m[1]] ?? $m[0],
            $template,
        );
    }
}
