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
use Statamic\Contracts\Globals\GlobalSet as GlobalSetContract;
use Stringable;

/**
 * Pro: the global sets (site-wide settings like a phone number or an
 * announcement) the person can edit.
 */
class ListGlobals implements Tool
{
    use ActsAsStatamicUser;
    use EditsFields;
    use HandlesGlobals;
    use ProOnly;

    public function name(): string
    {
        return 'list_globals';
    }

    public function description(): Stringable|string
    {
        return 'List the global sets (site-wide settings such as contact details or an announcement) the person can edit, with their sites.';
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

        return json_encode([
            'globals' => $this->viewableGlobalSets($user)->map(fn (GlobalSetContract $set): array => [
                'handle' => $set->handle(),
                'title' => $set->title(),
                'sites' => $set->sites()->values()->all(),
            ])->all(),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
