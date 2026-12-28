# Changelog

## 0.1.1 — 2026-12-27

- **Security fix:** the `mcp-guard` middleware now denies by itself. Before, a `tools/call` without the required ability was logged as `denied / missing_ability` but still executed unless the tool used the `GuardsAbilities` trait (a tool gated only by `mcp-guard.abilities` or by `#[RequiresAbility]` without the trait ran anyway). It now answers `-32602` "Tool [x] not found." and the tool never runs; the denial is audited once.
- JSON-RPC batches: if any `tools/call` in the batch is denied, the whole batch is rejected (`-32600`) and none runs.
- Tools registered at runtime (not in the server's `$tools`) are now denied by name when listed in `mcp-guard.abilities`; documented that attributes and the `called` audit do not reach them.

## 0.1.0

- `#[RequiresAbility]` attribute and `mcp-guard.abilities` config map: Sanctum abilities per tool, prompt and resource.
- `GuardsAbilities` trait: hides what the token cannot use from `*/list` and makes it uncallable.
- `mcp-guard` route middleware: per-token rate limit (global and per tool) for `tools/call`, audit of writes and of denied attempts via the `McpCallAudited` event and a log channel.
- Tested on Laravel 12 and 13 with `laravel/mcp` 1.0.
