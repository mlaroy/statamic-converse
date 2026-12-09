<?php

namespace Cascadia\StatamicConverse\Tools;

use Cascadia\StatamicConverse\Support\CannotActException;
use Cascadia\StatamicConverse\Tools\Concerns\ActsAsStatamicUser;
use Cascadia\StatamicConverse\Tools\Concerns\ProOnly;
use Illuminate\Container\Container;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;

/**
 * Pro: what import_csv would do with a mapping, without changing anything:
 * how many entries it would create, update or leave alone, which fields
 * change, and which rows it would skip and why.
 */
class PreviewCsvImport implements Tool
{
    use ActsAsStatamicUser;
    use ProOnly;

    public function name(): string
    {
        return 'preview_csv_import';
    }

    public function description(): Stringable|string
    {
        return 'Preview a CSV import without changing anything: give the column-to-field mapping and the field that matches rows to existing entries, and get counts of new, updated, unchanged and skipped rows, with what changes and why rows are skipped. Any column can be mapped, including taxonomy terms (term names or slugs separated by commas, into the entry\'s terms field) and options (label or value). Show the person the preview before import_csv.';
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

        return json_encode(Container::getInstance()->make(ImportCsv::class)->previewImport($user, $request), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public function schema(JsonSchema $schema): array
    {
        return ImportCsv::importSchema($schema);
    }
}
