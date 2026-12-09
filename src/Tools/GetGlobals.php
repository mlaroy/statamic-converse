<?php

namespace Cascadia\StatamicConverse\Tools;

use Cascadia\StatamicConverse\Support\CannotActException;
use Cascadia\StatamicConverse\Tools\Concerns\ActsAsStatamicUser;
use Cascadia\StatamicConverse\Tools\Concerns\EditsFields;
use Cascadia\StatamicConverse\Tools\Concerns\HandlesGlobals;
use Cascadia\StatamicConverse\Tools\Concerns\ProOnly;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;

/**
 * Pro: one global set's values on one site, with every field in its
 * blueprint (empty ones too) and which values come from another site.
 */
class GetGlobals implements Tool
{
    use ActsAsStatamicUser;
    use EditsFields;
    use HandlesGlobals;
    use ProOnly;

    public function name(): string
    {
        return 'get_globals';
    }

    public function description(): Stringable|string
    {
        return 'Get a global set\'s values on one site, with every field its blueprint has (empty ones included), whether you can set each one, and which values are inherited from another site.';
    }

    public function handle(Request $request): Stringable|string
    {
        if ($pro = $this->proRefusal()) {
            return json_encode(['error' => $pro]);
        }

        try {
            $user = $this->actingUser();
        } catch (CannotActException $e) {
            return $this->error($e->getMessage());
        }

        $variables = $this->findGlobals($user, (string) ($request['globals'] ?? ''), $request['site'] ?? null);

        if (is_string($variables)) {
            return $this->error($variables);
        }

        $readable = $this->readableGlobals($variables);

        return json_encode(array_filter([
            'handle' => $variables->globalSet()->handle(),
            'title' => $variables->globalSet()->title(),
            'site' => $variables->locale(),
            'inherits_from' => $variables->hasOrigin() ? $variables->origin()->locale() : null,
            'edit_url' => $variables->editUrl(),
            'values' => $readable['values'],
            'inherited' => $readable['inherited'] ?: null,
            'fields' => $readable['fields'],
        ], fn ($value) => $value !== null), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'globals' => $schema->string()->required()->description('The global set\'s handle or title.'),
            'site' => $schema->string()->description('On a multisite, the site handle. Defaults to the main site.'),
        ];
    }
}
