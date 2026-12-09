<?php

namespace Cascadia\StatamicConverse\Usage;

/**
 * Pro: rough cost estimates from token counts, in US dollars per million
 * tokens (config statamic-converse.prices, matched by model name prefix,
 * longest first). Providers bill differently in detail, so this is always
 * an estimate.
 */
class Prices
{
    public static function cost(?string $model, int $input, ?int $cachedInput, ?int $cacheWrite, int $output): ?float
    {
        $price = static::for($model);

        if ($price === null) {
            return null;
        }

        $cached = $cachedInput ?? 0;
        $written = $cacheWrite ?? 0;
        $plain = max(0, $input - $cached - $written);

        return round((
            $plain * $price['input']
            + $cached * ($price['cached_input'] ?? $price['input'])
            + $written * ($price['cache_write'] ?? $price['input'])
            + $output * $price['output']
        ) / 1_000_000, 6);
    }

    /**
     * @return array{input: float, output: float, cached_input?: float, cache_write?: float}|null
     */
    public static function for(?string $model): ?array
    {
        if (! $model) {
            return null;
        }

        $prices = (array) config('statamic-converse.prices', []);
        uksort($prices, fn ($a, $b) => strlen((string) $b) <=> strlen((string) $a));

        foreach ($prices as $prefix => $price) {
            if (str_starts_with(strtolower($model), strtolower((string) $prefix)) && isset($price['input'], $price['output'])) {
                return $price;
            }
        }

        return null;
    }
}
