<?php

namespace Cascadia\StatamicConverse\Tools\Concerns;

use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Statamic\Fields\Blueprint;
use Statamic\Fields\Field;
use Throwable;

/**
 * Pro: field values from the model, checked and saved the way the control
 * panel does it. Values go through each fieldtype's preProcess(), the
 * blueprint's own validation (required, types, the field's rules), then
 * process(), so what's saved is what the publish form would have saved.
 *
 * Only simple fieldtypes for now. Bard, replicator, grid, assets, entries
 * and the rest are refused with a plain message.
 */
trait EditsFields
{
    /** Fieldtypes the assistant may set. */
    public static array $editableTypes = [
        'text', 'textarea', 'markdown', 'integer', 'float', 'toggle', 'date',
        'select', 'radio', 'button_group', 'checkboxes', 'slug',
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

                return [$this->optionRefusal($field, $list) === null ? array_values($list) : null, $this->optionRefusal($field, $list)];
            case 'select':
            case 'radio':
            case 'button_group':
                if ($field->type() === 'select' && $field->get('multiple')) {
                    $list = is_array($value) ? $value : array_filter(array_map('trim', explode(',', (string) $string)));

                    return [array_values($list), $this->optionRefusal($field, $list)];
                }

                return [$string === '' ? null : (string) $string, $string === '' || $string === null ? null : $this->optionRefusal($field, [(string) $string])];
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
            default:
                return [is_scalar($value) || $value === null ? $value : json_encode($value), null];
        }
    }

    /**
     * @param  array<int, mixed>  $values
     */
    protected function optionRefusal(Field $field, array $values): ?string
    {
        if ($field->get('taggable')) {
            return null;
        }

        $allowed = $this->optionKeys($field);
        $wrong = array_values(array_diff(array_map('strval', $values), $allowed));

        return $wrong === [] ? null
            : "\"{$field->display()}\" doesn't have the option ".implode(', ', array_map(fn ($v) => "\"{$v}\"", $wrong)).'. Choose from: '.implode(', ', $allowed).'.';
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
