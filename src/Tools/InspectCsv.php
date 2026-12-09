<?php

namespace Cascadia\StatamicConverse\Tools;

use Cascadia\StatamicConverse\Support\CannotActException;
use Cascadia\StatamicConverse\Tools\Concerns\ActsAsStatamicUser;
use Cascadia\StatamicConverse\Tools\Concerns\ProOnly;
use Cascadia\StatamicConverse\Tools\Concerns\ReadsChatCsv;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;

/**
 * Pro: a CSV attached in the chat, read on the server: its columns, how
 * many rows, what each column looks like, and a few sample rows.
 */
class InspectCsv implements Tool
{
    use ActsAsStatamicUser;
    use ProOnly;
    use ReadsChatCsv;

    public const SAMPLE = 5;

    public function name(): string
    {
        return 'inspect_csv';
    }

    public function description(): Stringable|string
    {
        return 'Read a CSV attached in this chat (by its id from list_chat_files): its columns, row count, what each column looks like, and a few sample rows. Do this before mapping columns for preview_csv_import.';
    }

    public function handle(Request $request): Stringable|string
    {
        if ($pro = $this->proRefusal()) {
            return json_encode(['error' => $pro]);
        }

        try {
            $this->actingUser();
        } catch (CannotActException $e) {
            return $this->error($e->getMessage());
        }

        $csv = $this->chatCsv($request);

        if (is_string($csv)) {
            return $this->error($csv);
        }

        [$file, $name] = $csv;

        return json_encode([
            'file' => $name,
            'columns' => $file->headers,
            'rows' => count($file->rows),
            'column_types' => $file->types(),
            'delimiter' => $file->delimiter === "\t" ? 'tab' : $file->delimiter,
            'encoding' => $file->encoding,
            'sample' => array_map(fn (array $row) => array_diff_key($row, ['_row' => true]), $file->sample(self::SAMPLE)),
            'limit' => (int) config('statamic-converse.csv_max_rows', 500),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'attachment_id' => $schema->string()->required()->description('The CSV\'s id from list_chat_files.'),
        ];
    }
}
