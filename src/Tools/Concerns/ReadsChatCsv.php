<?php

namespace Cascadia\StatamicConverse\Tools\Concerns;

use Cascadia\StatamicConverse\Support\ChatFiles;
use Cascadia\StatamicConverse\Support\CsvException;
use Cascadia\StatamicConverse\Support\CsvFile;
use Illuminate\Container\Container;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\ThreadContext;
use Throwable;

/**
 * Pro: a CSV someone attached in this chat, parsed on the server.
 */
trait ReadsChatCsv
{
    /**
     * @return array{0: CsvFile, 1: string}|string The file and its name, or why not.
     */
    protected function chatCsv(Request $request): array|string
    {
        $id = trim((string) ($request['attachment_id'] ?? ''));
        $file = ChatFiles::find(Container::getInstance()->make(ThreadContext::class)->thread(), $id);

        if (! $file) {
            return "There's no file [{$id}] attached in this chat. list_chat_files shows the ones there are.";
        }

        $name = (string) ($file->name() ?: basename((string) $file->path()));
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        if (! in_array($extension, ['csv', 'txt', 'tsv'], true) && ! in_array($file->mediaType(), ['text/csv', 'text/plain', 'text/tab-separated-values', 'application/csv', 'application/vnd.ms-excel'], true)) {
            return "{$name} isn't a CSV file. Ask for a .csv (spreadsheets can be saved as CSV).";
        }

        try {
            return [CsvFile::parse($file->contents()), $name];
        } catch (CsvException $e) {
            return "{$name} can't be read: {$e->getMessage()}";
        } catch (Throwable) {
            return 'That file is no longer available. Ask the person to attach it again.';
        }
    }
}
