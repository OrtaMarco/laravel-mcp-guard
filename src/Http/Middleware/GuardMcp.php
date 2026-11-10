<?php

declare(strict_types=1);

namespace OrtaMarco\McpGuard\Http\Middleware;

use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Tool;
use OrtaMarco\McpGuard\Events\McpCallAudited;
use OrtaMarco\McpGuard\Guard;
use ReflectionClass;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rate limiting and audit for `tools/call`, placed AFTER the auth middleware:
 *
 *     Mcp::web('/mcp', MyServer::class)
 *         ->middleware(['auth:sanctum', 'mcp-guard:'.MyServer::class]);
 *
 * It also DENIES: a call whose token lacks the tool's abilities (attribute or
 * `mcp-guard.abilities`) is answered here with the same JSON-RPC error laravel/mcp
 * gives a tool that does not exist ("Tool [x] not found.", -32602), and never reaches
 * the tool. So a tool is protected even without the `GuardsAbilities` trait; the trait
 * stays useful to hide the tool from `tools/list`. A denial is audited once, here.
 *
 * Batches (a JSON array of requests): if any `tools/call` in it is denied the WHOLE
 * batch is rejected with a single -32600 error and nothing runs. Rate limiting still
 * answers 429 first. (laravel/mcp 1.0 does not execute batches itself.)
 *
 * Tools registered at runtime are not discovered (see `tools()`); for those only the
 * `mcp-guard.abilities` config map applies, by name, and calls are not audited as `called`.
 */
final class GuardMcp
{
    /** @var array<class-string, array<string, Tool>> */
    private static array $toolsByServer = [];

    public function __construct(
        private readonly Guard $guard,
        private readonly Repository $config,
        private readonly Dispatcher $events,
    ) {}

    public function handle(Request $request, Closure $next, string $server): Response
    {
        $calls = $this->toolCalls($request, $server);

        if ($calls === []) {
            return $next($request);
        }

        $actor = $this->guard->actor($request);
        $allowed = [];
        $denied = [];

        foreach ($calls as [$name, $arguments, $tool, $id]) {
            $abilities = $tool !== null ? $this->guard->abilitiesFor($tool) : $this->guard->configuredAbilitiesFor($name);

            if (($retryAfter = $this->hit($actor['key'], $name)) !== null) {
                $this->audit($request, $actor, $name, 'denied', 'rate_limited', $arguments, $abilities);

                return response()->json(
                    ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32000, 'message' => 'Rate limit exceeded.']],
                    429,
                    ['Retry-After' => $retryAfter],
                );
            }

            $permitted = $tool !== null
                ? $this->guard->allows($tool, $request->user(), $request)
                : $this->guard->allowsAbilities($abilities, $request->user(), $request);

            if (! $permitted) {
                $this->audit($request, $actor, $name, 'denied', 'missing_ability', $arguments, $abilities);
                $denied[] = [$name, $id];

                continue;
            }

            if ($tool !== null) {
                $allowed[] = [$name, $arguments, $tool, $abilities];
            }
            // unknown tool: laravel/mcp answers "not found" (or runs a runtime-registered one).
        }

        if ($denied !== []) {
            return $this->deny($denied, $this->isBatch($request));
        }

        $response = $next($request);

        foreach ($allowed as [$name, $arguments, $tool, $abilities]) {
            if ($this->guard->isWrite($tool) || $this->config->get('mcp-guard.audit.include_reads', false)) {
                $this->audit($request, $actor, $name, 'called', null, $arguments, $abilities);
            }
        }

        return $response;
    }

    /**
     * Same answer laravel/mcp gives for a tool that does not exist, so a denied tool
     * is indistinguishable from a missing one. A batch is rejected as a whole.
     *
     * @param  list<array{0: string, 1: mixed}>  $denied  name and JSON-RPC id of each denied call
     */
    private function deny(array $denied, bool $batch): Response
    {
        if ($batch) {
            return response()->json(['jsonrpc' => '2.0', 'id' => null, 'error' => [
                'code' => -32600,
                'message' => 'Invalid Request: the batch contains a call that is not allowed; none was executed.',
            ]]);
        }

        [$name, $id] = $denied[0];

        return response()->json(['jsonrpc' => '2.0', 'id' => is_int($id) || is_string($id) ? $id : null, 'error' => [
            'code' => -32602,
            'message' => "Tool [{$name}] not found.",
        ]]);
    }

    private function isBatch(Request $request): bool
    {
        $payload = $request->json()->all();

        return $payload !== [] && array_is_list($payload);
    }

    /**
     * @return list<array{0: string, 1: array<string, mixed>, 2: Tool|null, 3: mixed}>
     */
    private function toolCalls(Request $request, string $server): array
    {
        $payload = $request->json()->all();
        $messages = array_is_list($payload) ? $payload : [$payload];
        $calls = [];

        foreach ($messages as $message) {
            if (! is_array($message) || ($message['method'] ?? null) !== 'tools/call') {
                continue;
            }

            $name = (string) ($message['params']['name'] ?? '');
            $arguments = $message['params']['arguments'] ?? [];

            $calls[] = [$name, is_array($arguments) ? $arguments : [], $this->tools($server)[$name] ?? null, $message['id'] ?? null];
        }

        return $calls;
    }

    /**
     * The tools the server declares, by name. Read from its default `$tools`
     * (flattening ToolSearch groups) so no server instance is needed.
     *
     * @return array<string, Tool>
     */
    private function tools(string $server): array
    {
        return self::$toolsByServer[$server] ??= (function () use ($server): array {
            $declared = (new ReflectionClass($server))->getDefaultProperties()['tools'] ?? [];
            $tools = [];

            array_walk_recursive($declared, function (mixed $tool) use (&$tools): void {
                $tool = is_string($tool) ? app($tool) : $tool;

                if ($tool instanceof Tool) {
                    $tools[$tool->name()] = $tool;
                }
            });

            return $tools;
        })();
    }

    /**
     * Counts the call and returns the seconds to wait when a limit is exceeded.
     */
    private function hit(string $actorKey, string $tool): ?int
    {
        $buckets = [
            ['mcp-guard:'.$actorKey, $this->config->get('mcp-guard.rate_limit.per_minute')],
            ['mcp-guard:'.$actorKey.':'.$tool, $this->config->get('mcp-guard.rate_limit.tools', [])[$tool] ?? null],
        ];

        foreach ($buckets as [$key, $max]) {
            if ($max === null) {
                continue;
            }

            if (RateLimiter::tooManyAttempts($key, (int) $max)) {
                return RateLimiter::availableIn($key);
            }

            RateLimiter::hit($key, 60);
        }

        return null;
    }

    /**
     * @param  array{token_id: int|string|null, client: string, user_id: int|string|null, key: string}  $actor
     * @param  array<string, mixed>  $arguments
     * @param  list<string>  $abilities
     */
    private function audit(Request $request, array $actor, string $tool, string $outcome, ?string $reason, array $arguments, array $abilities): void
    {
        $this->events->dispatch(new McpCallAudited(
            $tool, $outcome, $reason, $actor['client'], $actor['token_id'], $actor['user_id'],
            $request->ip(), $this->redact($arguments), $abilities,
        ));
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    private function redact(array $data): array
    {
        $hidden = array_map('strtolower', $this->config->get('mcp-guard.audit.redact', []));
        $max = (int) $this->config->get('mcp-guard.audit.max_string_length', 500);

        foreach ($data as $key => $value) {
            if (is_string($key) && in_array(strtolower($key), $hidden, true)) {
                $data[$key] = '[redacted]';
            } elseif (is_array($value)) {
                $data[$key] = $this->redact($value);
            } elseif (is_string($value) && $max > 0 && mb_strlen($value) > $max) {
                $data[$key] = mb_substr($value, 0, $max).'…[truncated]';
            }
        }

        return $data;
    }
}
