<?php

namespace Cascadia\StatamicConverse\Tools\Concerns;

use Cascadia\StatamicConverse\ChangeLog\ChangeRecorder;
use Cascadia\StatamicConverse\Support\BardContent;
use Cascadia\StatamicConverse\Support\ValueSafety;
use Illuminate\Container\Container;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Statamic\Contracts\Assets\Asset as AssetContract;
use Statamic\Contracts\Auth\User as StatamicUser;
use Statamic\Contracts\Entries\Collection as CollectionContract;
use Statamic\Facades\Asset;
use Statamic\Facades\AssetContainer;
use Statamic\Facades\Term;
use Statamic\Fields\Blueprint;
use Statamic\Fields\Field;
use Throwable;

/**
 * Pro: field values from the model, checked and saved the way the control
 * panel does it. Values go through each fieldtype's preProcess(), the
 * blueprint's own validation (required, types, the field's rules), then
 * process(), so what's saved is what the publish form would have saved.
 *
 * Simple fieldtypes, Bard (written as Markdown, no sets) and Assets
 * (existing assets by path or id). Replicator, grid, entries and the rest
 * are refused with a plain message.
 */
trait EditsFields
{
    /** Fieldtypes the assistant may set. */
    public static array $editableTypes = [
        'text', 'textarea', 'markdown', 'integer', 'float', 'toggle', 'date',
        'select', 'radio', 'button_group', 'checkboxes', 'slug', 'bard', 'assets',
    ];

    /** Fields the content tools never set directly (other tools do). */
    protected static array $reservedFields = ['published', 'blueprint', 'updated_by', 'updated_at', 'author', 'parent', 'id'];

    /**
     * Fields from the tool's "fields" argument: [{handle, value}, ...],
     * or {handle: value} when a model sends an object.
     *
     * @return array<string, mixed>
     */
    protected function requestedFields(mixed $fields): array
    {
        $fields = is_array($fields) ? $fields : [];

        if (! array_is_list($fields)) {
            return collect($fields)->mapWithKeys(fn ($value, $handle) => [trim((string) $handle) => $value])->filter(fn ($v, $k) => $k !== '')->all();
        }

        return collect($fields)
            ->filter(fn ($pair): bool => is_array($pair) && filled($pair['handle'] ?? null))
            ->mapWithKeys(fn (array $pair): array => [trim((string) $pair['handle']) => $pair['value'] ?? null])
            ->all();
    }

    /**
     * Each field's optional "mode" (replace, append, prepend, remove) and
     * "alt" (alt text for assets being attached).
     *
     * @return array<string, array{mode: string, alt: ?string}>
     */
    protected function requestedOptions(mixed $fields): array
    {
        return collect(is_array($fields) && array_is_list($fields) ? $fields : [])
            ->filter(fn ($pair): bool => is_array($pair) && filled($pair['handle'] ?? null))
            ->mapWithKeys(fn (array $pair): array => [trim((string) $pair['handle']) => [
                'mode' => strtolower(trim((string) ($pair['mode'] ?? 'replace'))) ?: 'replace',
                'alt' => filled($pair['alt'] ?? null) ? trim((string) $pair['alt']) : null,
            ]])
            ->all();
    }

    /**
     * A value from the model as the field stores it, for any editable
     * fieldtype. Bard and Assets need the current value (to append, or to
     * keep sets) and the user (asset permissions).
     *
     * @return array{0: mixed, 1: ?string, 2: list<AssetContract>} Stored value, error, assets newly attached.
     */
    protected function parseFieldValue(Field $field, mixed $value, ?StatamicUser $user = null, string $mode = 'replace', mixed $current = null): array
    {
        return match ($field->type()) {
            'bard' => [...$this->parseBard($field, $value, $mode, $current), []],
            'assets' => $this->parseAssets($field, $value, $mode, $current, $user),
            default => $mode !== 'replace'
                ? [null, "\"{$field->display()}\" can only be replaced, so leave out the mode.", []]
                : [...$this->parseValue($field, $value), []],
        };
    }

    /**
     * Markdown for a Bard field. Replacing is refused when the field has
     * sets, so they're never lost; append and prepend add text around them.
     *
     * @return array{0: mixed, 1: ?string}
     */
    protected function parseBard(Field $field, mixed $value, string $mode, mixed $current): array
    {
        if (! in_array($mode, ['replace', 'append', 'prepend'], true)) {
            return [null, "\"{$field->display()}\" can be replaced, or added to with mode append or prepend."];
        }

        if ($field->get('inline') && $mode !== 'replace') {
            return [null, "\"{$field->display()}\" is a single line, so it can only be replaced."];
        }

        $sets = BardContent::hasSets($current) ? collect($current)->where('type', 'set')->count() : 0;

        if ($mode === 'replace' && $sets > 0) {
            return [null, "\"{$field->display()}\" has {$sets} ".Str::plural('set', $sets).' (blocks like images or embeds), so it won\'t replace the whole field. Add text at the start or end instead (mode prepend or append), or change the sets themselves with the "sets" option.'];
        }

        $markdown = is_string($value) ? trim($value) : (is_scalar($value) ? (string) $value : '');

        if ($markdown === '') {
            return $mode === 'replace' ? [null, null] : [null, 'Say what to add.'];
        }

        [$nodes, $error] = BardContent::fromMarkdown($field, $markdown);

        if ($error) {
            return [null, $error];
        }

        if ($mode === 'replace') {
            return [$nodes, null];
        }

        // HTML saved by "save_html" comes back as nodes; arrays stay as they are, sets included.
        $existing = is_array($current) ? array_values($current) : ($current ? $field->fieldtype()->preProcess($current) : []);

        return [$mode === 'append' ? [...$existing, ...$nodes] : [...$nodes, ...$existing], null];
    }

    /**
     * Existing assets for an Assets field, by path (in the field's
     * container) or id ("container::path"). Mode replace sets the list,
     * append adds, remove takes away. The field's container, folder
     * restriction and max_files apply, and the person must be able to see
     * the assets in the control panel.
     *
     * @return array{0: mixed, 1: ?string, 2: list<AssetContract>}
     */
    protected function parseAssets(Field $field, mixed $value, string $mode, mixed $current, ?StatamicUser $user): array
    {
        $mode = match ($mode) {
            'add' => 'append',
            'set' => 'replace',
            default => $mode,
        };

        if (! in_array($mode, ['replace', 'append', 'remove'], true)) {
            return [null, "\"{$field->display()}\" can be replaced, added to (mode append) or taken from (mode remove).", []];
        }

        $container = $this->assetContainerFor($field);

        if (! $container) {
            return [null, "\"{$field->display()}\" has no asset container set up.", []];
        }

        $references = is_array($value) ? $value : (is_string($value) && str_starts_with(trim($value), '[') ? (array) json_decode($value, true) : explode(',', (string) $value));
        $references = array_values(array_filter(array_map(fn ($reference) => trim((string) $reference), $references)));

        $folder = trim((string) $field->get('folder'), '/');
        $assets = [];

        foreach ($references as $reference) {
            $id = str_contains($reference, '::') ? $reference : "{$container->handle()}::".ltrim($reference, '/');
            $asset = Asset::find($id);

            if (! $asset || ($user && ! Gate::forUser($user)->allows('view', $asset))) {
                return [null, "There's no asset \"{$reference}\" in {$container->title()} that ".($user ? $this->userName($user) : 'this person').' can see. Use search_assets to find it.', []];
            }

            if ($asset->containerHandle() !== $container->handle()) {
                return [null, "\"{$field->display()}\" only takes assets from {$container->title()}.", []];
            }

            if ($field->get('restrict') && $folder !== '' && ! Str::startsWith($asset->path(), $folder.'/')) {
                return [null, "\"{$field->display()}\" only takes assets from the {$folder} folder.", []];
            }

            $assets[$asset->path()] = $asset;
        }

        $old = array_values(array_filter((array) $current));
        $paths = array_keys($assets);

        $new = match ($mode) {
            'replace' => $paths,
            'append' => array_values(array_unique([...$old, ...$paths])),
            'remove' => array_values(array_diff($old, $paths)),
        };

        $max = (int) $field->get('max_files');

        if ($max > 0 && count($new) > $max) {
            return [null, "\"{$field->display()}\" holds at most {$max} ".Str::plural('file', $max).'.', []];
        }

        $added = array_values(array_filter($assets, fn (AssetContract $asset) => ! in_array($asset->path(), $old, true) && $mode !== 'remove'));

        return [$new === [] ? null : $new, null, $added];
    }

    protected function assetContainerFor(Field $field): ?\Statamic\Contracts\Assets\AssetContainer
    {
        $handle = $field->get('container');

        return $handle ? AssetContainer::find($handle) : (AssetContainer::all()->count() === 1 ? AssetContainer::all()->first() : null);
    }

    /**
     * Alt text for assets being attached: each asset's container must have
     * an alt field and the person must be able to edit the asset.
     *
     * @param  list<AssetContract>  $assets
     * @return array{0: array<string, array{asset: AssetContract, alt: string}>, 1: ?string}
     */
    protected function plannedAlts(Field $field, array $assets, ?string $alt, StatamicUser $user): array
    {
        if ($alt === null) {
            return [[], null];
        }

        if ($field->type() !== 'assets') {
            return [[], "Alt text only goes with an Assets field, not \"{$field->display()}\"."];
        }

        $alts = [];

        foreach ($assets as $asset) {
            if (! $asset->container()->blueprint()?->hasField('alt')) {
                return [[], "{$asset->container()->title()} assets have no alt text field."];
            }

            if (! Gate::forUser($user)->allows('edit', $asset)) {
                return [[], "{$this->userName($user)} doesn't have permission to edit {$asset->container()->title()} assets, so the alt text can't be set."];
            }

            $alts[$asset->id()] = ['asset' => $asset, 'alt' => $alt];
        }

        return [$alts, null];
    }

    /**
     * Write planned alt text and note it in the change log.
     *
     * @param  array<string, array{asset: AssetContract, alt: string}>  $alts
     */
    protected function saveAlts(array $alts): void
    {
        foreach ($alts as $planned) {
            $asset = $planned['asset'];
            $before = $asset->get('alt');

            if ($before === $planned['alt']) {
                continue;
            }

            $asset->set('alt', $planned['alt'])->save();

            Container::getInstance()->make(ChangeRecorder::class)->note(
                ['id' => $asset->id(), 'title' => $asset->basename(), 'collection' => $asset->containerHandle()],
                ['alt' => $before],
                ['alt' => $planned['alt']],
            );
        }
    }

    /**
     * The new value for an approval card. Asset fields say the files are
     * ones already in the library, so nobody mistakes them for an upload.
     */
    protected function describeNewValue(Field $field, mixed $value): string
    {
        if (is_string($value) && $value !== '' && ! in_array($field->type(), ['assets', 'bard', 'select', 'radio', 'button_group', 'checkboxes', 'terms', 'integer', 'float'], true)) {
            return ValueSafety::shown($value, static::NEW_VALUE_LIMIT);
        }

        $shown = $this->describeValue($field, $value);

        if ($field->type() !== 'assets' || $value === null || $value === []) {
            return $shown;
        }

        return $shown.' ('.(count((array) $value) === 1 ? 'existing file' : 'existing files').')';
    }

    /**
     * A value for an approval card, by fieldtype.
     */
    protected function describeValue(Field $field, mixed $value): string
    {
        return match ($field->type()) {
            'select', 'radio', 'button_group', 'checkboxes' => $value === null || $value === [] || $value === ''
                ? '(empty)'
                : collect((array) $value)->map(fn ($key) => $this->optionLabels($field)[(string) $key] ?? (string) $key)->implode(', '),
            'terms' => $value === null || $value === [] || $value === ''
                ? '(none)'
                : collect((array) $value)->map(fn ($slug) => $this->termTitle($field, (string) $slug))->implode(', '),
            'bard' => BardContent::summary($value),
            'assets' => $value === null || $value === [] ? '(none)' : collect((array) $value)->map(fn ($path) => basename((string) $path))->implode(', '),
            'integer', 'float' => $this->describeNumber($value),
            default => $this->preview($value),
        };
    }

    /**
     * A number with thousands separators from 10,000 up (699,000), so big
     * prices and counts read at a glance. Smaller numbers stay as they are,
     * so years and short numbers don't get a comma. Decimals are kept as
     * stored; anything that isn't a plain number is shown as it is.
     */
    protected function describeNumber(mixed $value): string
    {
        $text = is_int($value) || is_float($value) || is_string($value) ? trim((string) $value) : '';

        if (! preg_match('/^(-?)(\d+)(\.\d+)?$/', $text, $parts) || strlen($parts[2]) < 5) {
            return $this->preview($value);
        }

        return $parts[1].preg_replace('/\B(?=(\d{3})+$)/', ',', $parts[2]).($parts[3] ?? '');
    }

    /**
     * Why the assistant can't set this field, or null when it can.
     */
    protected function fieldRefusal(Blueprint $blueprint, string $handle): ?string
    {
        if (in_array($handle, static::$reservedFields, true)) {
            return $handle === 'published'
                ? '"published" is changed with publish_entries or unpublish_entries.'
                : "\"{$handle}\" can't be changed by the assistant.";
        }

        $field = $blueprint->field($handle);

        if (! $field) {
            return "There's no field \"{$handle}\" in the {$blueprint->title()} blueprint.";
        }

        if (in_array($field->visibility(), ['hidden', 'computed', 'read_only'], true)) {
            return "\"{$field->display()}\" can't be edited in the control panel, so the assistant can't change it either.";
        }

        if (! in_array($field->type(), static::$editableTypes, true)) {
            return "\"{$field->display()}\" is a {$field->type()} field. The assistant can't change those yet, so please edit it in the control panel.";
        }

        return null;
    }

    /**
     * A value from the model as the field stores it, or an error message.
     *
     * @return array{0: mixed, 1: ?string}
     */
    protected function parseValue(Field $field, mixed $value): array
    {
        $name = $field->display();
        $string = is_string($value) ? trim($value) : $value;

        // Empty clears the field; the blueprint decides if that's allowed.
        if ($string === null || $string === '' || $string === []) {
            return [null, null];
        }

        switch ($field->type()) {
            case 'integer':
                if (is_int($value) || (is_string($string) && preg_match('/^-?\d+$/', $string))) {
                    return [(int) $string, null];
                }

                return [null, "\"{$name}\" needs a whole number."];
            case 'float':
                if (is_numeric($string)) {
                    return [(float) $string, null];
                }

                return [null, "\"{$name}\" needs a number."];
            case 'toggle':
                if (is_bool($value)) {
                    return [$value, null];
                }

                $flag = filter_var($string, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

                return $flag === null ? [null, "\"{$name}\" needs true or false."] : [$flag, null];
            case 'checkboxes':
                $list = is_array($value) ? $value : (is_string($string) && str_starts_with($string, '[') ? json_decode($string, true) : null);
                $list ??= is_string($string) && $string !== '' ? array_map('trim', explode(',', $string)) : [];

                return $this->resolveOptions($field, (array) $list);
            case 'select':
            case 'radio':
            case 'button_group':
                if ($field->type() === 'select' && $field->get('multiple')) {
                    return $this->resolveOptions($field, is_array($value) ? $value : array_filter(array_map('trim', explode(',', (string) $string))));
                }

                [$keys, $error] = $this->resolveOptions($field, [(string) $string]);

                return [$keys[0] ?? null, $error];
            case 'date':
                if ($string === null || $string === '') {
                    return [null, null];
                }

                try {
                    $date = Carbon::parse((string) $string);
                } catch (Throwable) {
                    return [null, "\"{$name}\" needs a date like 2026-12-31 (or 2026-12-31 14:30)."];
                }

                return [$date->format($field->get('time_enabled') ? 'Y-m-d H:i' : 'Y-m-d'), null];
            case 'markdown':
                return [ValueSafety::markdown(is_scalar($value) ? (string) $value : (string) json_encode($value)), null];
            default:
                return [is_scalar($value) || $value === null ? $value : json_encode($value), null];
        }
    }

    /**
     * @param  array<int, mixed>  $values
     */
    protected function optionRefusal(Field $field, array $values): ?string
    {
        return $this->resolveOptions($field, $values)[1];
    }

    /**
     * Option values from people or a CSV, as the keys the field stores.
     * Each can be the key or the label, in any case ("For sale", "for
     * sale" and "for_sale" all mean for_sale).
     *
     * @param  array<int, mixed>  $values
     * @return array{0: ?list<string>, 1: ?string}
     */
    protected function resolveOptions(Field $field, array $values): array
    {
        $labels = $this->optionLabels($field);
        $normalise = fn (string $value): string => preg_replace('/[\s_-]+/', ' ', mb_strtolower(trim($value)));
        $lookup = [];

        foreach ($labels as $key => $label) {
            $lookup[$normalise((string) $key)] ??= (string) $key;
            $lookup[$normalise((string) $label)] ??= (string) $key;
        }

        $keys = [];
        $wrong = [];

        foreach ($values as $value) {
            $value = trim((string) $value);

            if ($value === '') {
                continue;
            }

            if (isset($lookup[$normalise($value)])) {
                $keys[] = $lookup[$normalise($value)];
            } elseif ($field->get('taggable')) {
                $keys[] = $value;
            } else {
                $wrong[] = $value;
            }
        }

        if ($wrong !== []) {
            return [null, "\"{$field->display()}\" doesn't have the option ".implode(', ', array_map(fn ($v) => "\"{$v}\"", $wrong)).'. Choose from: '.implode(', ', array_values($labels)).'.'];
        }

        return [array_values(array_unique($keys)), null];
    }

    /**
     * A term's title from a terms field's stored value ("waterfront" or
     * "tags::waterfront"), or the value itself.
     */
    protected function termTitle(Field $field, string $value): string
    {
        $taxonomies = array_values(array_filter((array) ($field->get('taxonomies') ?? $field->get('taxonomy') ?? [$field->handle()])));
        $id = str_contains($value, '::') ? $value : ($taxonomies[0] ?? $field->handle()).'::'.$value;

        return (string) (rescue(fn () => Term::find($id)?->title(), null, report: false) ?? $value);
    }

    /**
     * A select-like field's options as key => label, whatever format the
     * blueprint uses.
     *
     * @return array<string, string>
     */
    protected function optionLabels(Field $field): array
    {
        $options = (array) $field->get('options', []);

        if (! array_is_list($options)) {
            return collect($options)->mapWithKeys(fn ($label, $key) => [(string) $key => (string) ($label ?? $key)])->all();
        }

        return collect($options)->mapWithKeys(function ($option) {
            $key = (string) (is_array($option) ? ($option['key'] ?? $option['value'] ?? '') : $option);

            return [$key => (string) (is_array($option) ? ($option['value'] ?? $key) : $option)];
        })->all();
    }

    /**
     * The option values a select-like field allows, whatever format the
     * blueprint uses (a key/value map, a list, or a list of {key, value}).
     *
     * @return list<string>
     */
    protected function optionKeys(Field $field): array
    {
        $options = (array) $field->get('options', []);

        if (! array_is_list($options)) {
            return array_map('strval', array_keys($options));
        }

        return array_values(array_map(fn ($option) => (string) (is_array($option) ? ($option['key'] ?? $option['value'] ?? '') : $option), $options));
    }

    /**
     * Run all values through the blueprint like the publish form does.
     * Errors are only reported for the fields being set, so an unrelated
     * field that was already invalid doesn't block a change.
     *
     * @param  array<string, mixed>  $values  Every value of the entry, as stored, with the changes applied.
     * @param  array<int, string>  $changing
     * @param  array<string, mixed>  $rules
     * @param  array<string, string>  $replacements
     * @return array{0: array<string, mixed>, 1: list<string>} Processed values, and errors.
     */
    protected function validateFields(Blueprint $blueprint, array $values, array $changing, array $rules = [], array $replacements = []): array
    {
        try {
            $form = $blueprint->fields()->addValues($values)->preProcess()->values()->all();
            $fields = $blueprint->fields()->addValues($form);

            $validator = $fields->validator()->withRules($rules)->withReplacements($replacements)->validator();
            $failed = $validator->fails() ? $validator->errors()->toArray() : [];
        } catch (ValidationException $e) {
            $failed = $e->errors();
            $fields = null;
        }

        $errors = collect($failed)
            ->filter(fn ($messages, $key) => in_array(Str::before((string) $key, '.'), $changing, true))
            ->flatten()
            ->unique()
            ->values()
            ->all();

        if ($errors !== [] || ! $fields) {
            return [[], $errors ?: ['Those values don\'t fit the blueprint.']];
        }

        return [$fields->process()->values()->all(), []];
    }

    /**
     * A new entry's values with today's date when its collection is dated
     * and none was given, as the control panel fills it in. Without it the
     * date field fails validation.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    protected function withDefaultDate(Blueprint $blueprint, CollectionContract $collection, array $values): array
    {
        if (! $collection->dated() || filled($values['date'] ?? null) || ! ($field = $blueprint->field('date'))) {
            return $values;
        }

        return [...$values, 'date' => now()->format($field->get('time_enabled') ? 'Y-m-d H:i' : 'Y-m-d')];
    }

    /**
     * New alt text for a card, with any warnings.
     */
    protected function newAlt(mixed $alt): string
    {
        return is_string($alt) && $alt !== '' ? ValueSafety::shown($alt, 300) : $this->preview($alt);
    }

    /**
     * A new text value for a card: whole up to this, then "+N more
     * characters". Before values stay short.
     */
    protected const NEW_VALUE_LIMIT = 800;

    /**
     * A value for an approval card: short, one line.
     */
    protected function preview(mixed $value): string
    {
        $text = match (true) {
            $value === null || $value === '' || $value === [] => '(empty)',
            is_bool($value) => $value ? 'on' : 'off',
            is_array($value) => implode(', ', array_map(fn ($v) => is_scalar($v) ? (string) $v : json_encode($v), $value)),
            default => (string) $value,
        };

        return Str::limit(preg_replace('/\s+/', ' ', $text), 60, '…');
    }
}
