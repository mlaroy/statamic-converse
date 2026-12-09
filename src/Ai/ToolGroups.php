<?php

namespace Cascadia\StatamicConverse\Ai;

use Closure;
use Illuminate\Support\Collection;
use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\PendingStep;
use Laravel\Ai\Tools\ToolNameResolver;

/**
 * Agent middleware: sends the model only the tools a conversation needs.
 *
 * Tool definitions are most of what each reply costs. The everyday tools
 * (finding, reading, creating and editing entries, publishing) always go;
 * the rest come in groups (CSV, PDF, files, globals, terms) once the
 * conversation needs them: a CSV or PDF is attached, the person mentions
 * one (photos, site settings, tags...), a tool from the group has been used,
 * or the model asks for a group with load_tools. A group stays on for the
 * rest of the conversation, so a card waiting for an answer always has its
 * tool.
 *
 *     public function middleware(): array
 *     {
 *         return [new KeepFilesOnServer, new ToolGroups];
 *     }
 */
class ToolGroups
{
    /** @var array<string, array{tools: list<string>, words: string, about: string}> */
    public const GROUPS = [
        'csv' => [
            'tools' => ['inspect_csv', 'preview_csv_import', 'import_csv'],
            'words' => '/\b(csv|spreadsheet|import|excel)\b|\[Attached CSV/i',
            'about' => 'reading CSV files and importing entries from them',
        ],
        'pdf' => [
            'tools' => ['inspect_pdf'],
            'words' => '/\b(pdf|brochure|flyer|spec sheet)\b|\[Attached PDF/i',
            'about' => 'reading PDF files attached in the chat',
        ],
        'files' => [
            'tools' => ['search_assets', 'list_asset_folders', 'list_chat_files', 'upload_attachment', 'update_asset_fields'],
            'words' => '/\b(image|images|photo|photos|picture|pictures|asset|assets|upload|file|files|attach\w*|alt text|logo|folder|pdf|csv|brochure|hero)\b|\[Attached/i',
            'about' => 'assets and files: finding, uploading files from the chat, folders, alt text',
        ],
        'globals' => [
            'tools' => ['list_globals', 'get_globals', 'update_global_fields'],
            'words' => '/\b(globals?|site settings|settings|phone|address|announcement|footer|header|social|contact details)\b/i',
            'about' => 'global sets (site-wide settings like phone numbers, addresses, announcements)',
        ],
        'terms' => [
            'tools' => ['list_terms', 'create_term', 'rename_term', 'tag_entries'],
            'words' => '/\b(tags?|tagged|terms?|taxonom\w*|categor\w*|untag\w*)\b/i',
            'about' => 'taxonomies and terms: listing, creating, renaming, tagging entries',
        ],
    ];

    public function handle(PendingStep $step, Closure $next): mixed
    {
        $active = $this->activeGroups($step->messages);
        $hidden = collect(self::GROUPS)->except($active)->flatMap(fn (array $group) => $group['tools'])->all();

        if ($hidden === []) {
            return $next($step);
        }

        return $next($step->withTools(array_values(array_filter(
            $step->tools,
            fn ($tool) => ! in_array(ToolNameResolver::resolve($tool), $hidden, true),
        ))));
    }

    /**
     * @param  array<int, mixed>  $messages
     * @return list<string>
     */
    public function activeGroups(array $messages): array
    {
        $active = [];

        foreach ($messages as $message) {
            if ($message instanceof UserMessage) {
                $text = (string) $message->content;

                foreach (self::GROUPS as $name => $group) {
                    if (preg_match($group['words'], $text)) {
                        $active[$name] = true;
                    }
                }

                if ($message->attachments->isNotEmpty()) {
                    $active['files'] = true;
                }
            }

            if ($message instanceof AssistantMessage) {
                foreach ($message->toolCalls ?? new Collection as $call) {
                    if ($call->name === 'load_tools') {
                        foreach ((array) ($call->arguments['groups'] ?? []) as $name) {
                            if (isset(self::GROUPS[$name])) {
                                $active[$name] = true;
                            }
                        }
                    }

                    foreach (self::GROUPS as $name => $group) {
                        if (in_array($call->name, $group['tools'], true)) {
                            $active[$name] = true;
                        }
                    }
                }
            }
        }

        return array_keys($active);
    }
}
