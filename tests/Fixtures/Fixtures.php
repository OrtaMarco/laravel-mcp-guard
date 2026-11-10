<?php

declare(strict_types=1);

namespace OrtaMarco\McpGuard\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Prompt;
use Laravel\Mcp\Server\Resource;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Laravel\Sanctum\HasApiTokens;
use OrtaMarco\McpGuard\Attributes\RequiresAbility;
use OrtaMarco\McpGuard\Concerns\GuardsAbilities;

class TestUser extends Authenticatable
{
    use HasApiTokens;

    protected $table = 'users';

    protected $guarded = [];
}

#[RequiresAbility('posts:read')]
#[IsReadOnly]
class ListPosts extends Tool
{
    use GuardsAbilities;

    public function handle(Request $request): Response
    {
        return Response::text('posts');
    }
}

#[RequiresAbility('posts:write', 'posts:publish')]
class PublishPost extends Tool
{
    use GuardsAbilities;

    public function handle(Request $request): Response
    {
        return Response::text('published');
    }
}

#[IsReadOnly]
class Ping extends Tool
{
    use GuardsAbilities;

    public function handle(Request $request): Response
    {
        return Response::text('pong');
    }
}

/** Gated only through the `mcp-guard.abilities` config map. */
class ConfigGated extends Tool
{
    use GuardsAbilities;

    public function handle(Request $request): Response
    {
        return Response::text('config');
    }
}

#[RequiresAbility('posts:read')]
class SummarizePrompt extends Prompt
{
    use GuardsAbilities;

    public function handle(Request $request): Response
    {
        return Response::text('summary');
    }
}

#[RequiresAbility('posts:read')]
class GuidelinesResource extends Resource
{
    use GuardsAbilities;

    protected string $uri = 'file://guidelines';

    protected string $mimeType = 'text/plain';

    public function handle(Request $request): Response
    {
        return Response::text('guidelines');
    }
}

class DemoServer extends Server
{
    protected array $tools = [ListPosts::class, PublishPost::class, Ping::class, ConfigGated::class];

    protected array $prompts = [SummarizePrompt::class];

    protected array $resources = [GuidelinesResource::class];
}

/** Counts executions, so a test can prove a denied tool did not run. */
final class Executions
{
    public static int $count = 0;
}

/** Ability required by attribute, and NO `GuardsAbilities` trait: only the middleware can deny it. */
#[RequiresAbility('posts:write')]
class BareAttributeTool extends Tool
{
    public function handle(Request $request): Response
    {
        Executions::$count++;

        return Response::text('bare-attribute');
    }
}

/** Ability required only through `mcp-guard.abilities`, and NO trait. */
class BareConfigTool extends Tool
{
    public function handle(Request $request): Response
    {
        Executions::$count++;

        return Response::text('bare-config');
    }
}

/** Not declared in `$tools`: registered at runtime by `BareServer::boot()`. */
class DynamicTool extends Tool
{
    public function handle(Request $request): Response
    {
        Executions::$count++;

        return Response::text('dynamic');
    }
}

/** Tools without the trait: the middleware is the only guard. */
class BareServer extends Server
{
    protected array $tools = [BareAttributeTool::class, BareConfigTool::class];

    protected function boot(): void
    {
        $this->tools[] = DynamicTool::class;
    }
}
