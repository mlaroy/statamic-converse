<?php

namespace Cascadia\StatamicConverse\Tools\Concerns;

use Cascadia\StatamicConverse\Support\BardContent;
use Illuminate\Support\Str;
use Statamic\Contracts\Auth\User as StatamicUser;
use Statamic\Facades\Blueprint as BlueprintFacade;
use Statamic\Fields\Blueprint;
use Statamic\Fields\Field;

/**
 * Pro: changes to the sets inside a Bard field, one operation at a time:
 *
 * - update: a set's own field values, by its id (from get_entry's
 *   "[set: callout id=abc123]" view) or "set 2";
 * - add: a new set of a type the field allows, at the start, the end, or
 *   before/after an anchor ("paragraph 2", "heading 1", "block 3", a set id);
 * - remove: a set;
 * - move: a set to a new position.
 *
 * A set's fields follow the same fieldtypes and validation as top-level
 * fields (a Bard field inside a set takes Markdown text only). Nothing
 * else in the field changes: other sets, and all the text, stay as stored.
 *
 * Use with EditsFields.
 */
trait EditsBardSets
{
    /**
     * Apply the "sets" operations to the stored values.
     *
     * @param  array<string, mixed>  $stored  Every field's stored value.
     * @return array{values: array<string, list<array<string, mixed>>>, lines: array<string, list<string>>}|string
     */
    protected function planSetOperations(Blueprint $blueprint, array $stored, mixed $operations, StatamicUser $user): array|string
    {
        $values = [];
        $lines = [];

        foreach (array_values(is_array($operations) ? $operations : []) as $number => $operation) {
            if (! is_array($operation)) {
                continue;
            }

            $handle = trim((string) ($operation['field'] ?? ''));
            $field = $blueprint->field($handle);
            $which = 'Set change '.($number + 1);

            if (! $field || $field->type() !== 'bard') {
                return "{$which}: \"{$handle}\" isn't a Bard field.";
            }

            if (! $field->get('sets')) {
                return "{$which}: \"{$field->display()}\" has no sets.";
            }

            $nodes = $values[$handle] ?? $this->bardNodes($stored[$handle] ?? null);
            $result = $this->applySetOperation($field, $nodes, $operation, $user);

            if (is_string($result)) {
                return "{$which} on \"{$field->display()}\": {$result}";
            }

            [$values[$handle], $line] = $result;
            $lines[$handle][] = $line;
        }

        return ['values' => $values, 'lines' => $lines];
    }

    /**
     * @param  list<array<string, mixed>>  $nodes
     * @param  array<string, mixed>  $operation
     * @return array{0: list<array<string, mixed>>, 1: string}|string
     */
    protected function applySetOperation(Field $field, array $nodes, array $operation, StatamicUser $user): array|string
    {
        $action = strtolower(trim((string) ($operation['action'] ?? '')));
        $names = BardContent::setNames($field);

        if ($action === 'add') {
            $type = trim((string) ($operation['type'] ?? ''));
            $config = $field->fieldtype()->flattenedSetsConfig()[$type] ?? null;

            if (! $config) {
                return "there's no set type \"{$type}\". It allows: ".implode(', ', array_keys($names)).'.';
            }

            $values = $this->setValues($field, $type, [], $operation['values'] ?? [], $user, true);

            if (is_string($values)) {
                return $values;
            }

            [$index, $where] = $this->position($nodes, (string) ($operation['position'] ?? 'end'));

            if ($index === null) {
                return $where;
            }

            // The same id every time this plan is worked out, so the card's
            // plan and the one that runs match (and new for this content).
            $id = 'set-'.substr(sha1((string) json_encode([$field->handle(), $operation, $nodes])), 0, 8);
            $set = ['type' => 'set', 'attrs' => ['id' => $id, 'values' => ['type' => $type, ...$values['values']]]];
            array_splice($nodes, $index, 0, [$set]);

            return [$nodes, "Add {$names[$type]} set {$where}".($values['shown'] ? ': '.$values['shown'] : '')];
        }

        $target = $this->findSet($nodes, (string) ($operation['set_id'] ?? ''));

        if ($target === null) {
            return 'there\'s no set "'.($operation['set_id'] ?? '').'". Use the id from get_entry ([set: … id=…]) or "set 2".';
        }

        $set = $nodes[$target];
        $type = (string) ($set['attrs']['values']['type'] ?? '');
        $label = ($names[$type] ?? Str::headline($type)).' set'.(isset($set['attrs']['id']) ? " (id {$set['attrs']['id']})" : '');

        switch ($action) {
            case 'update':
                $current = $set['attrs']['values'] ?? [];
                $values = $this->setValues($field, $type, $current, $operation['values'] ?? [], $user, false);

                if (is_string($values)) {
                    return $values;
                }

                if ($values['changes'] === []) {
                    return 'those values are already set.';
                }

                $nodes[$target]['attrs']['values'] = ['type' => $type, ...$values['values']];

                return [$nodes, "{$label}: ".implode('; ', $values['changes'])];

            case 'remove':
                array_splice($nodes, $target, 1);

                return [$nodes, "Remove {$label}"];

            case 'move':
                array_splice($nodes, $target, 1);
                [$index, $where] = $this->position($nodes, (string) ($operation['position'] ?? ''));

                if ($index === null) {
                    return $where;
                }

                array_splice($nodes, $index, 0, [$set]);

                return [$nodes, "Move {$label} {$where}"];

            default:
                return 'the action must be add, update, remove or move.';
        }
    }

    /**
     * A set's values with the requested changes, parsed and validated
     * against the set's own fields.
     *
     * @param  array<string, mixed>  $current
     * @return array{values: array<string, mixed>, changes: list<string>, shown: string}|string
     */
    protected function setValues(Field $field, string $type, array $current, mixed $requested, StatamicUser $user, bool $isNew): array|string
    {
        $config = $field->fieldtype()->flattenedSetsConfig()[$type] ?? [];
        $setBlueprint = BlueprintFacade::make()->setContents(['tabs' => ['main' => ['sections' => [['fields' => $config['fields'] ?? []]]]]]);
        $values = collect($current)->except('type')->all();
        $changes = [];
        $shown = [];
        $changing = [];

        foreach ($this->requestedFields($requested) as $handle => $value) {
            if ($refusal = $this->fieldRefusal($setBlueprint, $handle)) {
                return $refusal;
            }

            $setField = $setBlueprint->field($handle);
            [$parsed, $error] = $this->parseFieldValue($setField, $value, $user, 'replace', $values[$handle] ?? null);

            if ($error) {
                return $error;
            }

            $values[$handle] = $parsed;
            $changing[] = $handle;
        }

        if ($changing === [] && ! $isNew) {
            return 'say which of the set\'s fields to change.';
        }

        [$processed, $errors] = $this->validateFields($setBlueprint, $values, $isNew ? $setBlueprint->fields()->all()->keys()->all() : $changing);

        if ($errors !== []) {
            return implode(' ', $errors);
        }

        // Same order as before: changed values stay where they were.
        $result = $values;

        foreach ($changing as $handle) {
            $setField = $setBlueprint->field($handle);
            $before = $current[$handle] ?? null;
            $after = $processed[$handle] ?? null;
            $result[$handle] = $after;

            if (json_encode($before) !== json_encode($after)) {
                $changes[] = "{$setField->display()}: {$this->describeValue($setField, $before)} → {$this->describeNewValue($setField, $after)}";
                $shown[] = "{$setField->display()}: {$this->describeNewValue($setField, $after)}";
            }
        }

        return ['values' => array_filter($result, fn ($value) => $value !== null), 'changes' => $changes, 'shown' => implode('; ', $shown)];
    }

    /**
     * The index of a set, by its id or "set N" (1 for the first set).
     *
     * @param  list<array<string, mixed>>  $nodes
     */
    protected function findSet(array $nodes, string $reference): ?int
    {
        $reference = trim($reference);

        if (preg_match('/^set\s+(\d+)$/i', $reference, $match)) {
            $sets = array_keys(array_filter($nodes, fn ($node) => ($node['type'] ?? null) === 'set'));

            return $sets[(int) $match[1] - 1] ?? null;
        }

        foreach ($nodes as $index => $node) {
            if (($node['type'] ?? null) === 'set' && $reference !== '' && ($node['attrs']['id'] ?? null) === $reference) {
                return $index;
            }
        }

        return null;
    }

    /**
     * Where to insert: "start", "end", or "before ..."/"after ..." an
     * anchor ("paragraph 2", "heading 1", "block 3", a set id or "set 2").
     *
     * @param  list<array<string, mixed>>  $nodes
     * @return array{0: ?int, 1: string} The index (null when it can't be found) and how to say it.
     */
    protected function position(array $nodes, string $position): array
    {
        $position = trim($position);

        if (in_array(strtolower($position), ['', 'end'], true)) {
            return [count($nodes), 'at the end'];
        }

        if (strtolower($position) === 'start') {
            return [0, 'at the start'];
        }

        if (! preg_match('/^(before|after)\s+(.+)$/i', $position, $match)) {
            return [null, 'the position must be start, end, or before/after an anchor like "paragraph 2" or a set id.'];
        }

        [$side, $anchor] = [strtolower($match[1]), trim($match[2])];
        $index = null;

        if (preg_match('/^(paragraph|heading|block)\s+(\d+)$/i', $anchor, $kind)) {
            $type = strtolower($kind[1]);
            $matching = array_keys(array_filter($nodes, fn ($node) => $type === 'block' || ($node['type'] ?? null) === $type));
            $index = $matching[(int) $kind[2] - 1] ?? null;
        } else {
            $index = $this->findSet($nodes, $anchor);
        }

        if ($index === null) {
            return [null, "there's no {$anchor} to put it {$side}."];
        }

        // Say exactly what the anchor is, so the card matches what runs.
        $node = $nodes[$index];
        $what = ($node['type'] ?? null) === 'set'
            ? 'set (id '.($node['attrs']['id'] ?? '?').')'
            : "{$anchor} (\"".Str::limit(BardContent::readable([$node]), 40, '…').'")';

        return [$side === 'before' ? $index : $index + 1, "{$side} {$what}"];
    }

    /**
     * A stored Bard value as nodes (sets untouched).
     *
     * @return list<array<string, mixed>>
     */
    protected function bardNodes(mixed $value): array
    {
        return is_array($value) ? array_values($value) : [];
    }
}
