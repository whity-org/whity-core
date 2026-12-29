<?php

declare(strict_types=1);

namespace Whity\Mcp\Auth;

use Whity\Core\ApiKeys\ActiveApiKey;
use Whity\Core\ApiKeys\ApiKeyGate;
use Whity\Core\Request;

/**
 * Whether a request is a person signed in to Whity, and not an AI app, an agent
 * or an API key acting for one (WHIT-1892). Approving what an app asked for, and
 * choosing whether it asks at all, is only ever the person's own act: no app may
 * do it, also not another app of the same person.
 */
final class SignedInPerson
{
    public static function is(Request $request): bool
    {
        $type = is_object($request->user) ? ($request->user->type ?? null) : null;

        return McpCallerScope::active() === null
            && !$request->isAgent()
            && ActiveApiKey::current() === null
            && !in_array($type, ['mcp', ApiKeyGate::CLAIM_TYPE], true);
    }
}
