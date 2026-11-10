<?php

use OrtaMarco\McpGuard\Tests\Fixtures\Executions;

it('denies in the middleware a tool gated by attribute that does not use the trait', function (): void {
    $this->rpc('tools/call', ['name' => 'bare-attribute-tool'], $this->bearer(['posts:read']), '/mcp-bare')
        ->assertJsonPath('error.code', -32602)
        ->assertJsonPath('error.message', 'Tool [bare-attribute-tool] not found.')
        ->assertJsonPath('id', 1)
        ->assertJsonMissingPath('result');

    expect(Executions::$count)->toBe(0)
        ->and($this->audited)->toHaveCount(1)
        ->and($this->audited[0]->outcome)->toBe('denied')
        ->and($this->audited[0]->reason)->toBe('missing_ability');
});

it('denies in the middleware a tool gated only by the config map that does not use the trait', function (): void {
    config(['mcp-guard.abilities' => ['bare-config-tool' => ['ops:run']]]);

    $this->rpc('tools/call', ['name' => 'bare-config-tool'], $this->bearer(['posts:read']), '/mcp-bare')
        ->assertJsonPath('error.message', 'Tool [bare-config-tool] not found.')
        ->assertJsonMissingPath('result');

    expect(Executions::$count)->toBe(0)
        ->and($this->audited)->toHaveCount(1)
        ->and($this->audited[0]->reason)->toBe('missing_ability');
});

it('still runs a trait-less tool when the token has the ability', function (): void {
    config(['mcp-guard.abilities' => ['bare-config-tool' => ['ops:run']]]);

    $this->rpc('tools/call', ['name' => 'bare-attribute-tool'], $this->bearer(['posts:write']), '/mcp-bare')
        ->assertJsonPath('result.content.0.text', 'bare-attribute');
    $this->rpc('tools/call', ['name' => 'bare-config-tool'], $this->bearer(['ops:run']), '/mcp-bare')
        ->assertJsonPath('result.content.0.text', 'bare-config');

    expect(Executions::$count)->toBe(2);
});

it('audits a denial once when the tool also uses the trait', function (): void {
    $this->rpc('tools/call', ['name' => 'publish-post'], $this->bearer(['posts:read']))
        ->assertJsonPath('error.message', 'Tool [publish-post] not found.');

    expect($this->audited)->toHaveCount(1);
});

it('gates a tool registered at runtime by its config-map name (fail closed)', function (): void {
    config(['mcp-guard.abilities' => ['dynamic-tool' => ['ops:run']]]);

    $this->rpc('tools/call', ['name' => 'dynamic-tool'], $this->bearer([]), '/mcp-bare')
        ->assertJsonPath('error.message', 'Tool [dynamic-tool] not found.')
        ->assertJsonMissingPath('result');

    expect(Executions::$count)->toBe(0)
        ->and($this->audited)->toHaveCount(1)
        ->and($this->audited[0]->reason)->toBe('missing_ability');

    $this->rpc('tools/call', ['name' => 'dynamic-tool'], $this->bearer(['ops:run']), '/mcp-bare')
        ->assertJsonPath('result.content.0.text', 'dynamic');
});

it('rejects a whole batch when one of its calls is denied, executing none', function (): void {
    $this->app['auth']->forgetGuards();

    $response = $this->postJson('/mcp-bare', [
        ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'bare-config-tool']],
        ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'bare-attribute-tool']],
    ], $this->bearer(['posts:read']) + ['Accept' => 'application/json']);

    $response->assertJsonPath('error.code', -32600)->assertJsonPath('id', null);

    expect(Executions::$count)->toBe(0)
        ->and(collect($this->audited)->pluck('tool')->all())->toBe(['bare-attribute-tool']);
});
