<?php

namespace Cascadia\StatamicConverse\Tools;

use Illuminate\Contracts\Container\Container;
use Laravel\Ai\Contracts\Tool;

/**
 * The tools a site's bot can pick up in one call: the add-on's basic tools,
 * anything listed in config('statamic-converse.tools'), and anything another
 * package registers from its service provider:
 *
 *     $this->app->make(ToolRegistry::class)->register(MyPackTool::class);
 *
 * An agent then returns app(ToolRegistry::class)->tools() from tools().
 */
class ToolRegistry
{
    /** @var array<string, class-string<Tool>> */
    protected array $tools = [];

    public function __construct(protected Container $container) {}

    /**
     * @param  class-string<Tool>|list<class-string<Tool>>  $tools
     */
    public function register(string|array $tools): static
    {
        foreach ((array) $tools as $tool) {
            $this->tools[$tool] = $tool;
        }

        return $this;
    }

    /**
     * @param  class-string<Tool>  $tool
     */
    public function forget(string $tool): static
    {
        unset($this->tools[$tool]);

        return $this;
    }

    /**
     * @return list<class-string<Tool>>
     */
    public function classes(): array
    {
        return array_values(array_unique([
            ...(array) config('statamic-converse.tools', []),
            ...array_values($this->tools),
        ]));
    }

    /**
     * Fresh instances of every registered tool.
     *
     * @return list<Tool>
     */
    public function tools(): array
    {
        return array_map(fn (string $tool): Tool => $this->container->make($tool), $this->classes());
    }
}
