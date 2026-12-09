<?php

namespace Cascadia\StatamicConverse\Support;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Statamic\Contracts\Assets\Asset as AssetContract;
use Statamic\Contracts\Assets\AssetContainer as ContainerContract;
use Throwable;

/**
 * Pro: finds assets with the same content as a file, without hashing a
 * whole library: only assets of exactly the same size are read, and each
 * one's hash is cached against its path, size and last change.
 */
class AssetFingerprint
{
    public static function of(string $contents): string
    {
        return hash('sha256', $contents);
    }

    /**
     * Assets in these containers with this exact content.
     *
     * @param  iterable<ContainerContract>  $containers
     * @return Collection<int, AssetContract>
     */
    public static function matches(iterable $containers, string $hash, int $size): Collection
    {
        return collect($containers)
            ->flatMap(fn (ContainerContract $container) => $container->assets())
            ->filter(fn (AssetContract $asset): bool => (int) rescue(fn () => $asset->size(), -1, report: false) === $size)
            ->filter(fn (AssetContract $asset): bool => static::hashOf($asset) === $hash)
            ->sortBy(fn (AssetContract $asset): string => $asset->path())
            ->values();
    }

    public static function hashOf(AssetContract $asset): ?string
    {
        try {
            $modified = $asset->lastModified()?->timestamp ?? 0;
            $key = 'statamic-converse:asset-hash:'.sha1($asset->id().'|'.$asset->size().'|'.$modified);

            return Cache::remember($key, now()->addDays(30), fn () => static::of((string) $asset->contents()));
        } catch (Throwable) {
            return null;
        }
    }
}
