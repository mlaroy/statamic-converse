<?php

namespace Cascadia\StatamicConverse\Tools;

use Illuminate\Contracts\Container\Container;
use Laravel\Ai\Contracts\Tool;
use Laravel\Converse\Thread;
use Laravel\Converse\ThreadContext;

/**
 * The tools a site's bot can pick up in one call: the add-on's basic tools,
 * the Pro content tools (on Pro only, see ContentTools),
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
        $classes = array_values(array_unique([
            ...(array) config('statamic-converse.tools', []),
            ...ContentTools::classes(),
            ...array_values($this->tools),
        ]));

        // Pro tools listed by hand stay out on a free site.
        return ContentTools::enabled() ? $classes : array_values(array_diff($classes, ContentTools::TOOLS));
    }

    /**
     * Fresh instances of every registered tool. Inside a conversation, tools
     * whose shouldRegister(Thread) says no are left out (write tools on
     * scheduled turns, for example), as Converse does for its own tools.
     *
     * @return list<Tool>
     */
    public function tools(): array
    {
        $thread = $this->container->make(ThreadContext::class)->thread();

        $tools = array_map(fn (string $tool): Tool => $this->container->make($tool), $this->classes());

        return array_values(array_filter($tools, fn (Tool $tool): bool => ! $thread instanceof Thread
            || ! method_exists($tool, 'shouldRegister')
            || $this->container->call([$tool, 'shouldRegister'], [Thread::class => $thread]) === true));
    }
}
