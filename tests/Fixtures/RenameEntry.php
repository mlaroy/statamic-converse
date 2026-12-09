<?php

namespace Cascadia\StatamicConverse\Tests\Fixtures;

use Cascadia\StatamicConverse\Support\CannotActException;
use Cascadia\StatamicConverse\Tools\WriteTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;
use Stringable;

/**
 * A site's own write tool, as make:converse-tool would scaffold it.
 */
class RenameEntry extends WriteTool
{
    public function description(): Stringable|string
    {
        return 'Rename an entry.';
    }

    protected function approvalReason(Request $request): string
    {
        return "Rename \"{$request['entry']}\" to \"{$request['title']}\"";
    }

    public function handle(Request $request): Stringable|string
    {
        if (($request['title'] ?? null) === 'explode') {
            throw new \RuntimeException('Disk full at /var/secret/path');
        }

        try {
            $user = $this->actingUser();
        } catch (CannotActException $e) {
            return $this->error($e->getMessage());
        }

        $entry = $this->findEntry($user, (string) $request['entry']);

        if (! $entry) {
            return $this->error('Not found.');
        }

        if ($refusal = $this->refusal($user, $entry, ['edit'])) {
            return $this->error($refusal);
        }

        $entry->set('title', $request['title']);

        return json_encode(['saved_as' => $this->saveAs($entry, $user)]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'entry' => $schema->string()->required(),
            'title' => $schema->string()->required(),
        ];
    }
}
