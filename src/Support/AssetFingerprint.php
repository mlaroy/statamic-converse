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
 *
 * Images get a second look, because chat apps rewrite them (Slack strips
 * metadata, so the bytes differ though the picture doesn't): among images
 * of the same width and height, identical decoded pixels mean the same
 * image, and a close perceptual hash (dHash) means it looks the same
 * (resized or recompressed). Uses GD; without it, only bytes are compared.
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

    /** Images bigger than this (in pixels) aren't decoded. */
    public const MAX_PIXELS = 25_000_000;

    /** dHash bits that may differ for "looks the same". */
    public const SIMILAR_DISTANCE = 4;

    /**
     * Images in these containers that show the same picture as these bytes:
     * "same" (identical pixels) or "similar" (looks the same), never the
     * byte-identical ones (matches() finds those).
     *
     * @param  iterable<ContainerContract>  $containers
     * @return array{same: Collection<int, AssetContract>, similar: Collection<int, AssetContract>}
     */
    public static function sameImage(iterable $containers, string $contents): array
    {
        $none = ['same' => collect(), 'similar' => collect()];
        $size = static::dimensions($contents);

        if ($size === null || ! function_exists('imagecreatefromstring')) {
            return $none;
        }

        $pixels = static::pixelsOf($contents);
        $dhash = static::dhashOf($contents);

        if ($pixels === null) {
            return $none;
        }

        $candidates = collect($containers)
            ->flatMap(fn (ContainerContract $container) => $container->assets())
            ->filter(fn (AssetContract $asset): bool => rescue(fn () => $asset->isImage() && (int) $asset->width() === $size[0] && (int) $asset->height() === $size[1], false, report: false))
            ->sortBy(fn (AssetContract $asset): string => $asset->path())
            ->values();

        $same = $candidates->filter(fn (AssetContract $asset) => static::cached($asset, 'pixels', fn ($bytes) => static::pixelsOf($bytes)) === $pixels)->values();
        $similar = $dhash === null ? collect() : $candidates
            ->reject(fn (AssetContract $asset) => $same->contains($asset))
            ->filter(function (AssetContract $asset) use ($dhash) {
                $theirs = static::cached($asset, 'dhash', fn ($bytes) => static::dhashOf($bytes));

                return $theirs !== null && static::distance($dhash, $theirs) <= self::SIMILAR_DISTANCE;
            })
            ->values();

        return ['same' => $same, 'similar' => $similar];
    }

    /**
     * @return array{0: int, 1: int}|null
     */
    public static function dimensions(string $contents): ?array
    {
        $info = @getimagesizefromstring($contents);

        if (! is_array($info) || ($info[0] ?? 0) < 1 || ($info[1] ?? 0) < 1 || $info[0] * $info[1] > self::MAX_PIXELS) {
            return null;
        }

        return [(int) $info[0], (int) $info[1]];
    }

    /**
     * A hash of the decoded pixels (with alpha), the same whatever the file
     * format's metadata or compression.
     */
    public static function pixelsOf(string $contents): ?string
    {
        if (static::dimensions($contents) === null) {
            return null;
        }

        $image = @imagecreatefromstring($contents);

        if (! $image) {
            return null;
        }

        imagepalettetotruecolor($image);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        ob_start();
        imagepng($image, null, 1);
        $png = (string) ob_get_clean();
        imagedestroy($image);

        return hash('sha256', $png);
    }

    /**
     * A 64-bit difference hash: the picture shrunk to 9x8 in grey, each bit
     * saying whether a pixel is brighter than the one to its right.
     */
    public static function dhashOf(string $contents): ?string
    {
        if (static::dimensions($contents) === null || ! ($image = @imagecreatefromstring($contents))) {
            return null;
        }

        $small = imagecreatetruecolor(9, 8);
        imagecopyresampled($small, $image, 0, 0, 0, 0, 9, 8, imagesx($image), imagesy($image));
        $bits = '';
        $sum = [0, 0, 0];

        for ($y = 0; $y < 8; $y++) {
            for ($x = 0; $x < 8; $x++) {
                $bits .= static::grey($small, $x, $y) > static::grey($small, $x + 1, $y) ? '1' : '0';
                $rgb = imagecolorat($small, $x, $y);
                $sum = [$sum[0] + (($rgb >> 16) & 0xFF), $sum[1] + (($rgb >> 8) & 0xFF), $sum[2] + ($rgb & 0xFF)];
            }
        }

        imagedestroy($image);
        imagedestroy($small);

        // The average colour too: dHash only sees light and dark edges.
        return $bits.'|'.implode(',', array_map(fn ($total) => (int) round($total / 64), $sum));
    }

    /**
     * How many dHash bits differ; PHP_INT_MAX when the images can't be
     * called alike: a plain image (too few edges for the hash to mean
     * anything) or clearly different colours.
     */
    public static function distance(string $a, string $b): int
    {
        [$bitsA, $colourA] = array_pad(explode('|', $a, 2), 2, '');
        [$bitsB, $colourB] = array_pad(explode('|', $b, 2), 2, '');

        if (strlen($bitsA) !== 64 || strlen($bitsB) !== 64 || static::plain($bitsA) || static::plain($bitsB)) {
            return PHP_INT_MAX;
        }

        $channels = array_map(null, array_map('intval', explode(',', $colourA)), array_map('intval', explode(',', $colourB)));

        if (count($channels) !== 3 || collect($channels)->contains(fn ($pair) => abs($pair[0] - $pair[1]) > 24)) {
            return PHP_INT_MAX;
        }

        return count(array_diff_assoc(str_split($bitsA), str_split($bitsB)));
    }

    protected static function plain(string $bits): bool
    {
        $ones = substr_count($bits, '1');

        return $ones < 6 || $ones > 58;
    }

    protected static function grey(\GdImage $image, int $x, int $y): float
    {
        $rgb = imagecolorat($image, $x, $y);

        return 0.299 * (($rgb >> 16) & 0xFF) + 0.587 * (($rgb >> 8) & 0xFF) + 0.114 * ($rgb & 0xFF);
    }

    protected static function cached(AssetContract $asset, string $kind, \Closure $compute): ?string
    {
        try {
            $modified = $asset->lastModified()?->timestamp ?? 0;
            $key = "statamic-converse:asset-{$kind}:".sha1($asset->id().'|'.$asset->size().'|'.$modified);

            return Cache::remember($key, now()->addDays(30), fn () => $compute((string) $asset->contents()) ?? '') ?: null;
        } catch (Throwable) {
            return null;
        }
    }
}
