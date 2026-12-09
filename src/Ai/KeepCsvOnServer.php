<?php

namespace Cascadia\StatamicConverse\Ai;

use Cascadia\StatamicConverse\Tools\ContentTools;
use Closure;
use Laravel\Ai\Files\File;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\PendingStep;
use Throwable;

/**
 * Agent middleware: CSV files attached in the chat stay on the server.
 *
 * Converse hands attachments to the model. For a CSV that means the whole
 * file goes to the AI provider as text on every turn, and a file saved by
 * Excel as Windows-1252 makes some providers reject the message outright.
 * This swaps each CSV for a one-line note so the model uses inspect_csv
 * (which reads it on the server) instead. The conversation still keeps the
 * file, so the import tools can find it.
 *
 *     public function middleware(): array
 *     {
 *         return [new KeepCsvOnServer];
 *     }
 */
class KeepCsvOnServer
{
    protected const MIME_TYPES = ['text/csv', 'application/csv', 'text/tab-separated-values', 'application/vnd.ms-excel'];

    public function handle(PendingStep $step, Closure $next): mixed
    {
        return $next($step->withMessages(array_map(fn ($message) => $this->withoutCsv($message), $step->messages)));
    }

    protected function withoutCsv(mixed $message): mixed
    {
        if (! $message instanceof UserMessage || $message->attachments->isEmpty()) {
            return $message;
        }

        $csv = $message->attachments->filter(fn ($file) => $this->isCsv($file));

        if ($csv->isEmpty()) {
            return $message;
        }

        $how = ContentTools::enabled()
            ? 'Use list_chat_files for its id, then inspect_csv to read it.'
            : 'This assistant can\'t read CSV files.';

        $notes = $csv->map(fn (File $file) => '[Attached CSV "'.($file->name() ?? 'file.csv').'" is kept on the server. '.$how.']')->implode("\n");

        return new UserMessage(trim($message->content."\n\n".$notes), $message->attachments->reject(fn ($file) => $this->isCsv($file))->values());
    }

    protected function isCsv(mixed $file): bool
    {
        if (! $file instanceof File) {
            return false;
        }

        $name = strtolower((string) $file->name());
        $mime = strtolower((string) rescue(fn () => $file->mimeType(), null, report: false));

        try {
            return str_ends_with($name, '.csv') || str_ends_with($name, '.tsv') || in_array(strtok($mime, ';'), self::MIME_TYPES, true);
        } catch (Throwable) {
            return false;
        }
    }
}
