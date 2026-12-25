# AI models

Whity can ask a hosted AI model for an answer: Anthropic's Claude, Google's Gemini, or a model runner installed on the server. Agents, the assistant and plugins all go through one host service, `Whity\Sdk\Ai\Models` (SDK 1.222, WHIT-1631), so a workspace switches provider without anything else changing.

**Nothing an AI model says changes anything by itself.** A model can only answer or ask for a tool; running that tool is the agent's job, and every action still goes through the agent's setting for it: Off, Ask first or Allowed. Switching provider never changes those settings.

## Where the keys go

| Key | Where to enter it | Who it serves |
|---|---|---|
| Operator key (Anthropic or Google) | Sign in to the system workspace, **Settings › AI models** | The system workspace; every other workspace too once **Share with workspaces** is on |
| Workspace key | That workspace's **Settings › AI models** | Only that workspace. It wins over the operator's key |
| Self-hosters | `ANTHROPIC_API_KEY`, `GEMINI_API_KEY` (or `GOOGLE_API_KEY`) in the server's environment | Same as an operator key. A key saved in Settings wins over the environment |

- A key is **write-only**: once saved, only its last four characters are ever shown, in the screen and in the API. It is stored encrypted with the key ring (`ENCRYPTION_KEY`), the same as other secrets, and never written to a log.
- **Test connection** checks a key without spending tokens: it counts the tokens of a one-word prompt. A key can be tested before it is saved.
- Adding, changing and removing a key are in the audit trail ("added an AI provider key", "replaced…", "removed…"), with the provider and whether it was the operator's or the workspace's, never the key.
- Sharing is off by default, so an operator's key is never spent on other workspaces until the operator chooses so. `WHITY_AI_SHARE_INSTANCE_KEYS=true` sets the default for self-hosters; the switch in Settings, once used, wins.

## Which model answers

A caller asks for a tier, not a model:

| Tier | Anthropic | Google |
|---|---|---|
| `best` | `claude-opus-5-5` | `gemini-4-carbon` |
| `balanced` (default) | `claude-sonnet-5-5` | `gemini-4-neon` |
| `fast` | `claude-haiku-5-5` | `gemini-4-hydrogen` |

The provider is the workspace's choice in Settings when it has a key for it, otherwise the first that has one: Anthropic, then Google, then the local runner. A caller may also name a provider or an exact model id.

Requests to Claude's Opus and Sonnet include Anthropic's server-side fallback, so a request one model declines is answered by another. Calls time out after `WHITY_AI_TIMEOUT_SECONDS` (default 120) and are retried twice on rate limits and server errors, waiting as long as the provider asks. Errors name the provider and what went wrong in plain words; they never contain the key.

## Usage

Every answer records its tokens in `ai_usage`: the workspace, provider, model, whose key paid (workspace, operator or environment), what it was for, the agent and the person. The workspace's Settings › AI models shows the last 30 days.

## Self-hosting

- Outbound HTTPS from the app and the queue worker to `api.anthropic.com` and `generativelanguage.googleapis.com`.
- **Two kinds of key.** A workspace's or self-hoster's own provider key goes straight to Anthropic or Google. Whity-supplied models go through Whity ID's model gateway (ADR 0003), which holds the provider keys and meters each workspace; this server never holds those. `WHITY_AI_ANTHROPIC_BASE_URL` (Whity ID's `<issuer>/assistant`) and `WHITY_AI_GOOGLE_BASE_URL` (its Gemini route, WHIT-1573) point the providers at the gateway. The key entered is then the gateway's key, sent as a bearer as well as in the provider's header. Https only; Anthropic's server-side fallbacks are left to the gateway.
- `WHITY_AI_LOCAL_COMMAND` runs a model on the server, for example `claude -p --output-format json`. The prompt goes on stdin, without a shell. It answers text only: no tools, no streaming. Claude Code is started with `--strict-mcp-config --tools ""` unless the command names those options itself; turn the tools of any other program off yourself, because whoever may ask the model writes its prompt. The program starts in a new empty folder, removed after each answer, and gets `PATH`, `HOME`, the proxy and certificate variables, and its own (`ANTHROPIC_`, `CLAUDE_`, `CODEX_`, `OPENAI_`, `OLLAMA_`), none of the server's other settings. It counts as an operator key, so it serves other workspaces only when sharing is on.

## For plugins and apps

```php
use Whity\Sdk\Ai\Models;
use Whity\Sdk\Ai\ModelMessage;
use Whity\Sdk\Ai\ModelRequest;

$models = \Whity\app(Models::class);
$reply = $models->ask(new ModelRequest(
    messages: [ModelMessage::user('Summarise this order in one line.')],
    model: Models::FAST,
    purpose: 'orders.summary',
));
echo $reply->text;
```

- `ask()` waits for the whole answer; `stream()` hands each piece of text, and each tool call, to a callback as it arrives; `countTokens()` costs nothing.
- Tools are described with `ModelTool` and come back as `ToolCall`s. Run them through the agent's approvals, then answer with `ModelMessage::toolResults(...)` after `ModelMessage::fromReply($reply)`.
- A refusal is a `ModelRefused` with a `reason`: `no_key`, `not_available`, `key_rejected`, `rate_limited`, `provider_unavailable`, `timeout` or `bad_request`. Its message is safe to show.
- In tests, `Whity\Sdk\Testing\FakeModels` answers from a script and records the requests. Never call a real provider from a test.
