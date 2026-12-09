<?php

namespace Cascadia\StatamicConverse\Tools;

use Cascadia\StatamicConverse\Support\CannotActException;
use Cascadia\StatamicConverse\Tools\Concerns\ActsAsStatamicUser;
use Cascadia\StatamicConverse\Tools\Concerns\ProOnly;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Statamic\Contracts\Assets\Asset as AssetContract;
use Statamic\Contracts\Assets\AssetContainer as ContainerContract;
use Statamic\Facades\AssetContainer;
use Statamic\Support\Str;
use Stringable;

/**
 * Pro: finds existing assets by filename, folder or alt text, in the
 * containers the person can view.
 */
class SearchAssets implements Tool
{
    use ActsAsStatamicUser;
    use ProOnly;

    public const MAX_RESULTS = 50;

    public function name(): string
    {
        return 'search_assets';
    }

    public function description(): Stringable|string
    {
        return 'Find existing assets (images, PDFs...) by filename, folder or alt text. Use the path or id it returns to put an asset on an entry with update_entry_fields or create_entry. For a file the person sent in this chat, use upload_attachment instead: a matching filename doesn\'t mean it\'s the same file.';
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

        $containers = AssetContainer::all()->filter(fn (ContainerContract $container): bool => Gate::forUser($user)->allows('view', $container));
        $wanted = trim((string) ($request['container'] ?? ''));

        if ($wanted !== '') {
            $containers = $containers->filter(fn (ContainerContract $container): bool => $container->handle() === $wanted || strcasecmp($container->title(), $wanted) === 0);

            if ($containers->isEmpty()) {
                return $this->error("There's no asset container [{$wanted}] that {$this->userName($user)} can view.");
            }
        }

        $query = mb_strtolower(trim((string) ($request['query'] ?? '')));
        $folder = trim((string) ($request['folder'] ?? ''), '/');

        $assets = $containers->flatMap(fn (ContainerContract $container) => $container->assets())
            ->filter(fn (AssetContract $asset): bool => ($folder === '' || Str::startsWith($asset->path(), $folder.'/'))
                && ($query === '' || str_contains(mb_strtolower($asset->path()), $query) || str_contains(mb_strtolower((string) $asset->get('alt')), $query)))
            ->sortBy(fn (AssetContract $asset) => $asset->path())
            ->values();

        return json_encode([
            'total' => $assets->count(),
            'assets' => $assets->take(self::MAX_RESULTS)->map(fn (AssetContract $asset): array => array_filter([
                'id' => $asset->id(),
                'container' => $asset->containerHandle(),
                'path' => $asset->path(),
                'alt' => $asset->get('alt'),
                'size' => Str::fileSizeForHumans($asset->size()),
                'image' => $asset->isImage(),
                'url' => $asset->absoluteUrl(),
            ], fn ($value) => $value !== null && $value !== ''))->all(),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()->description('Part of the filename, path or alt text.'),
            'folder' => $schema->string()->description('Only assets in this folder.'),
            'container' => $schema->string()->description('The asset container\'s handle or title, if you know it.'),
        ];
    }
}
