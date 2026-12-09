<?php

namespace Cascadia\StatamicConverse\Tools;

use Cascadia\StatamicConverse\ChangeLog\ChangeRecorder;
use Cascadia\StatamicConverse\Support\ActingUser;
use Cascadia\StatamicConverse\Support\CannotActException;
use Cascadia\StatamicConverse\Tools\Concerns\EditsBardSets;
use Cascadia\StatamicConverse\Tools\Concerns\EditsFields;
use Cascadia\StatamicConverse\Tools\Concerns\HandlesGlobals;
use Cascadia\StatamicConverse\Tools\Concerns\ProOnly;
use Illuminate\Container\Container;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;
use Statamic\Contracts\Auth\User as StatamicUser;
use Statamic\Contracts\Globals\Variables;
use Statamic\Support\Str;
use Stringable;

/**
 * Pro: changes fields on one site's localization of a global set, with the
 * same fieldtypes and checks as update_entry_fields. On a site that
 * inherits from another, the changed fields become that site's own values;
 * the rest keep following the other site.
 */
class UpdateGlobals extends WriteTool
{
    use EditsBardSets;
    use EditsFields;
    use HandlesGlobals;
    use ProOnly;

    public function name(): string
    {
        return 'update_global_fields';
    }

    public function description(): Stringable|string
    {
        return 'Change fields on a global set (site-wide settings) for one site: the same field types and modes as update_entry_fields. Call get_globals first for its fields. Sets inside Bard fields can be changed with "sets", as in update_entry_fields. On a site that inherits from another, the changed fields become that site\'s own values.';
    }

    protected function approvalReason(Request $request): string
    {
        $user = Container::getInstance()->make(ActingUser::class)->find();
        $reference = trim((string) ($request['globals'] ?? ''));

        if (! $user) {
            return "Change fields on Globals › {$reference}.\n\nNo one is signed in as a Statamic user for this chat, so this change can't run.";
        }

        $plan = $this->plan($user, $request);

        if (is_string($plan)) {
            return "Change fields on Globals › {$reference}.\n\nThis will be refused: {$plan}";
        }

        $count = max(1, count($plan['changes']));
        $lines = collect($plan['changes'])->flatMap(fn (array $change): array => $change['lines']
            ? array_map(fn (string $line): string => "• {$change['label']}: {$line}", $change['lines'])
            : ["• {$change['label']}: {$change['shown_before']}".($change['inherited'] ? ' (inherited)' : '')." → {$change['shown_after']}"])
            ->concat(collect($plan['alts'])->map(fn (array $alt): string => "• Alt text on {$alt['asset']->basename()}: {$this->preview($alt['asset']->get('alt'))} → {$this->newAlt($alt['alt'])}"));

        $variables = $plan['variables'];
        $note = $variables->hasOrigin()
            ? "\n\nThese become {$variables->locale()}'s own values; its other fields keep following {$variables->origin()->locale()}."
            : '';

        return "Change {$count} ".Str::plural('field', $count)." on {$this->globalsLabel($variables)}:\n".$lines->implode("\n").$note;
    }

    public function plannedChanges(Request $request): array
    {
        $user = Container::getInstance()->make(ActingUser::class)->find();
        $plan = $user ? $this->plan($user, $request) : 'nobody';

        if (is_string($plan)) {
            return [];
        }

        return [[
            'subject' => $this->globalsSubject($plan['variables']),
            'before' => collect($plan['changes'])->map(fn (array $change) => $change['before'])->all(),
            'after' => collect($plan['changes'])->map(fn (array $change) => $change['after'])->all(),
        ]];
    }

    public function handle(Request $request): Stringable|string
    {
        if ($pro = $this->proRefusal()) {
            return json_encode(['error' => $pro]);
        }

        try {
            $user = $this->actingUser();
        } catch (CannotActException $e) {
            return $this->error($e->getMessage().' Nothing was changed.');
        }

        $plan = $this->plan($user, $request);

        if ($problem = $this->approvedPlanProblem($request, $plan)) {
            $this->forgetPlan($plan);

            return $this->error($problem);
        }

        if (is_string($plan)) {
            return $this->error($plan.' Nothing was changed.');
        }

        /** @var Variables $variables */
        $variables = $plan['variables'];

        foreach ($plan['changes'] as $handle => $change) {
            $change['after'] === null ? $variables->remove($handle) : $variables->set($handle, $change['after']);
        }

        if ($plan['changes'] !== []) {
            $variables->save();
        }

        $this->saveAlts($plan['alts']);

        Container::getInstance()->make(ChangeRecorder::class)->note(
            $this->globalsSubject($variables),
            collect($plan['changes'])->map(fn (array $change) => $change['before'])->all(),
            collect($plan['changes'])->map(fn (array $change) => $change['after'])->all(),
        );

        return json_encode([
            'changed' => array_keys($plan['changes']),
            'globals' => $variables->globalSet()->title(),
            'site' => $variables->locale(),
            'edit_url' => $variables->editUrl(),
            'by' => $this->userName($user),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @return array{variables: Variables, changes: array<string, array<string, mixed>>, alts: array<string, mixed>}|string
     */
    protected function plan(StatamicUser $user, Request $request): array|string
    {
        $variables = $this->findGlobals($user, (string) ($request['globals'] ?? ''), $request['site'] ?? null);

        if (is_string($variables)) {
            return $variables;
        }

        $requested = $this->requestedFields($request['fields'] ?? []);

        if ($requested === [] && empty($request['sets'])) {
            return 'Say which fields to change and their new values.';
        }

        $blueprint = $variables->blueprint();
        $stored = $variables->values()->except(['updated_by', 'updated_at'])->all();
        $own = $variables->data()->all();
        $options = $this->requestedOptions($request['fields'] ?? []);
        $values = $stored;
        $alts = [];

        foreach ($requested as $handle => $value) {
            if ($refusal = $this->fieldRefusal($blueprint, $handle)) {
                return $refusal;
            }

            $field = $blueprint->field($handle);
            [$parsed, $error, $added] = $this->parseFieldValue($field, $value, $user, $options[$handle]['mode'] ?? 'replace', $stored[$handle] ?? null);

            if ($error) {
                return $error;
            }

            [$fieldAlts, $error] = $this->plannedAlts($field, $added, $options[$handle]['alt'] ?? null, $user);

            if ($error) {
                return $error;
            }

            $alts += $fieldAlts;
            $values[$handle] = $parsed;
        }

        // Changes to sets inside Bard fields.
        $setPlan = $this->planSetOperations($blueprint, $values, $request['sets'] ?? [], $user);

        if (is_string($setPlan)) {
            return $setPlan;
        }

        foreach ($setPlan['values'] as $handle => $nodes) {
            if (array_key_exists($handle, $requested)) {
                return "Change the text of \"{$blueprint->field($handle)->display()}\" or its sets, not both in one request.";
            }

            $values[$handle] = $nodes;
        }

        $changing = [...array_keys($requested), ...array_keys($setPlan['values'])];

        [$processed, $errors] = $this->validateFields($blueprint, $values, $changing);

        if ($errors !== []) {
            return 'Those values don\'t fit the blueprint: '.implode(' ', $errors);
        }

        $changes = [];

        foreach ($changing as $handle) {
            $before = $stored[$handle] ?? null;
            $after = $processed[$handle] ?? null;
            $inherited = $variables->hasOrigin() && ! array_key_exists($handle, $own);

            if (json_encode($before) === json_encode($after) && ! $inherited) {
                continue;
            }

            $field = $blueprint->field($handle);

            $changes[$handle] = [
                'label' => (string) $field->display(),
                'before' => $before,
                'after' => $after,
                'inherited' => $inherited,
                'lines' => $setPlan['lines'][$handle] ?? null,
                'shown_before' => $this->describeValue($field, $before),
                'shown_after' => $this->describeNewValue($field, $after),
            ];
        }

        if ($changes === [] && $alts === []) {
            return 'Those fields already have those values, so there\'s nothing to change.';
        }

        return ['variables' => $variables, 'changes' => $changes, 'alts' => $alts];
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'globals' => $schema->string()->required()->description('The global set\'s handle or title.'),
            'site' => $schema->string()->description('On a multisite, the site handle. Defaults to the main site.'),
            'fields' => $schema->array()->items($schema->object([
                'handle' => $schema->string()->required()->description('The field\'s handle, from get_globals.'),
                'value' => $schema->string()->required()->description('The new value, written as for update_entry_fields; empty to clear.'),
                'mode' => $schema->string()->enum(['replace', 'append', 'prepend', 'remove'])->description('Leave out to replace. Bard: append or prepend. Assets: append or remove.'),
                'alt' => $schema->string()->description('Assets only: alt text for the files being added.'),
            ]))->description('The fields to change.'),
            'sets' => $schema->array()->items($schema->object([
                'field' => $schema->string()->required()->description('The Bard field\'s handle.'),
                'action' => $schema->string()->enum(['update', 'add', 'remove', 'move'])->required(),
                'set_id' => $schema->string()->description('update, remove, move: the set\'s id from get_entry ([set: … id=…]), or "set 2".'),
                'type' => $schema->string()->description('add: the set type\'s handle.'),
                'position' => $schema->string()->description('add, move: "start", "end", or "before"/"after" an anchor: "paragraph 2", "heading 1", "block 3", or a set id.'),
                'values' => $schema->array()->items($schema->object([
                    'handle' => $schema->string()->required(),
                    'value' => $schema->string()->required(),
                ]))->description('update, add: the set\'s field values, written as for fields.'),
            ]))->description('Changes to sets inside a Bard field, one operation each. Only what you name changes; all other sets and text stay as they are.'),
        ];
    }
}
