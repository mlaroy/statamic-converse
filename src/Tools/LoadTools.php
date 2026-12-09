<?php

namespace Cascadia\StatamicConverse\Tools;

use Cascadia\StatamicConverse\Ai\ToolGroups;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;

/**
 * Pro: asks for a group of tools that isn't loaded yet (see ToolGroups).
 * It changes nothing; the group's tools arrive with the next step.
 */
class LoadTools implements Tool
{
    public function name(): string
    {
        return 'load_tools';
    }

    public function description(): Stringable|string
    {
        return 'Load more tools when the ones you have don\'t cover the request. Groups: '
            .collect(ToolGroups::GROUPS)->map(fn (array $group, string $name) => "{$name} ({$group['about']})")->implode('; ')
            .'. The tools are there from your next step.';
    }

    public function handle(Request $request): Stringable|string
    {
        $groups = array_values(array_intersect(array_map('strval', (array) ($request['groups'] ?? [])), array_keys(ToolGroups::GROUPS)));

        return json_encode($groups === []
            ? ['error' => 'Name one or more groups: '.implode(', ', array_keys(ToolGroups::GROUPS)).'.']
            : ['loaded' => $groups, 'tools' => collect(ToolGroups::GROUPS)->only($groups)->flatMap(fn (array $group) => $group['tools'])->values()->all()]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'groups' => $schema->array()->items($schema->string()->enum(array_keys(ToolGroups::GROUPS)))->required()->description('The tool groups to load.'),
        ];
    }
}
