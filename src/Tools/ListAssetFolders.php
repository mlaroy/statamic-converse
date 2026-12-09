<?php

namespace Cascadia\StatamicConverse\Tools;

use Cascadia\StatamicConverse\Support\CannotActException;
use Cascadia\StatamicConverse\Tools\Concerns\ActsAsStatamicUser;
use Cascadia\StatamicConverse\Tools\Concerns\ProOnly;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Statamic\Contracts\Assets\AssetContainer as ContainerContract;
use Statamic\Facades\AssetContainer;
use Stringable;

/**
 * Pro: the folders in the asset containers the person can view, so the
 * assistant can ask where an upload should go.
 */
class ListAssetFolders implements Tool
{
    use ActsAsStatamicUser;
    use ProOnly;

    public const MAX_FOLDERS = 200;

    public function name(): string
    {
        return 'list_asset_folders';
    }

    public function description(): Stringable|string
    {
        return 'List the folders in the asset containers (or one container). Use it to ask the person which folder an upload should go in; "/" is the top level.';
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

        $wanted = trim((string) ($request['container'] ?? ''));

        $containers = AssetContainer::all()
            ->filter(fn (ContainerContract $container): bool => Gate::forUser($user)->allows('view', $container))
            ->filter(fn (ContainerContract $container): bool => $wanted === '' || $container->handle() === $wanted || strcasecmp($container->title(), $wanted) === 0);

        if ($containers->isEmpty()) {
            return $this->error($wanted === '' ? "{$this->userName($user)} can't view any asset containers." : "There's no asset container [{$wanted}] that {$this->userName($user)} can view.");
        }

        return json_encode([
            'containers' => $containers->map(fn (ContainerContract $container): array => [
                'handle' => $container->handle(),
                'title' => $container->title(),
                'folders' => ['/', ...$container->folders()->sort()->take(self::MAX_FOLDERS)->values()->all()],
            ])->values()->all(),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'container' => $schema->string()->description('The container\'s handle or title. Leave empty for all of them.'),
        ];
    }
}
