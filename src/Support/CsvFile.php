<?php

namespace Cascadia\StatamicConverse\Support;

use Carbon\Carbon;
use Throwable;

/**
 * Pro: a CSV read on the server, never handed to the model whole.
 *
 * Handles a UTF-8 byte order mark, files saved as Windows-1252 or Latin-1
 * (Excel's usual), comma, semicolon, tab or pipe delimiters, quoted fields
 * (with delimiters and line breaks inside), a header row, and empty rows.
 */
class CsvFile
{
    public const DELIMITERS = [',', ';', "\t", '|'];

    /** More columns than any real import needs; keeps parsing cheap. */
    public const MAX_COLUMNS = 200;

    /**
     * @param  list<string>  $headers
     * @param  list<array<string, string>>  $rows  Keyed by header; each with its line number in "_row".
     */
    public function __construct(
        public readonly array $headers,
        public readonly array $rows,
        public readonly string $delimiter,
        public readonly string $encoding,
    ) {}

    /**
     * @throws CsvException
     */
    public static function parse(string $contents, ?int $maxRows = null): self
    {
        $maxRows ??= (int) config('statamic-converse.csv_max_rows', 500);

        [$contents, $encoding] = static::toUtf8($contents);
        $contents = str_replace(["\r\n", "\r"], "\n", $contents);

        if (trim($contents) === '') {
            throw new CsvException('The file is empty.');
        }

        $delimiter = static::delimiter($contents);

        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $contents);
        rewind($stream);

        $headers = null;
        $rows = [];
        $line = 0;

        while (($cells = fgetcsv($stream, null, $delimiter, '"', '')) !== false) {
            $line++;

            if ($cells === [null] || collect($cells)->every(fn ($cell) => trim((string) $cell) === '')) {
                continue;
            }

            if ($headers === null) {
                $headers = static::headers($cells);

                continue;
            }

            if (count($rows) >= $maxRows) {
                fclose($stream);

                throw new CsvException("The file has more than {$maxRows} rows. Split it into smaller files, or raise statamic-converse.csv_max_rows.");
            }

            $row = ['_row' => (string) $line];

            foreach ($headers as $index => $header) {
                $row[$header] = trim((string) ($cells[$index] ?? ''));
            }

            $rows[] = $row;
        }

        fclose($stream);

        if ($headers === null) {
            throw new CsvException('The file has no header row.');
        }

        return new self($headers, $rows, $delimiter, $encoding);
    }

    /**
     * What each column looks like: integer, number, boolean, date, text,
     * or empty when every cell is blank.
     *
     * @return array<string, string>
     */
    public function types(): array
    {
        $types = [];

        foreach ($this->headers as $header) {
            $values = collect($this->rows)->pluck($header)->filter(fn ($value) => $value !== '' && $value !== null);

            $types[$header] = match (true) {
                $values->isEmpty() => 'empty',
                $values->every(fn ($value) => preg_match('/^-?\d+$/', $value)) => 'integer',
                $values->every(fn ($value) => is_numeric($value)) => 'number',
                $values->every(fn ($value) => in_array(strtolower($value), ['true', 'false', 'yes', 'no', 'y', 'n'], true)) => 'boolean',
                $values->every(fn ($value) => static::looksLikeDate($value)) => 'date',
                default => 'text',
            };
        }

        return $types;
    }

    /**
     * @return list<array<string, string>>
     */
    public function sample(int $count = 5): array
    {
        return array_slice($this->rows, 0, $count);
    }

    /**
     * @return array{0: string, 1: string}
     */
    protected static function toUtf8(string $contents): array
    {
        if (str_starts_with($contents, "\xEF\xBB\xBF")) {
            $contents = substr($contents, 3);

            return mb_check_encoding($contents, 'UTF-8')
                ? [$contents, 'UTF-8 (with BOM)']
                : [mb_convert_encoding($contents, 'UTF-8', 'Windows-1252'), 'Windows-1252'];
        }

        if (str_starts_with($contents, "\xFF\xFE") || str_starts_with($contents, "\xFE\xFF")) {
            $from = str_starts_with($contents, "\xFF\xFE") ? 'UTF-16LE' : 'UTF-16BE';

            return [mb_convert_encoding(substr($contents, 2), 'UTF-8', $from), $from];
        }

        if (mb_check_encoding($contents, 'UTF-8')) {
            return [$contents, 'UTF-8'];
        }

        return [mb_convert_encoding($contents, 'UTF-8', 'Windows-1252'), 'Windows-1252'];
    }

    /**
     * The delimiter that splits the first few lines most consistently.
     */
    protected static function delimiter(string $contents): string
    {
        $lines = array_slice(array_values(array_filter(explode("\n", $contents), fn ($line) => trim($line) !== '')), 0, 10);
        $best = ',';
        $bestScore = -1;

        foreach (self::DELIMITERS as $delimiter) {
            $counts = array_map(fn ($line) => count(str_getcsv($line, $delimiter, '"', '')), $lines);
            $columns = $counts[0] ?? 1;

            if ($columns < 2) {
                continue;
            }

            $consistent = count(array_filter($counts, fn ($count) => $count === $columns));
            $score = $consistent * 100 + $columns;

            if ($score > $bestScore) {
                [$best, $bestScore] = [$delimiter, $score];
            }
        }

        return $best;
    }

    /**
     * @param  array<int, mixed>  $cells
     * @return list<string>
     */
    protected static function headers(array $cells): array
    {
        if (count($cells) > self::MAX_COLUMNS) {
            throw new CsvException('The file has '.count($cells).' columns. Up to '.self::MAX_COLUMNS.' are supported, so remove the ones you don\'t need and attach it again.');
        }

        $headers = [];
        // "_row" holds each row's line number, so a column can't have that name.
        $taken = ['_row' => true];

        foreach ($cells as $index => $cell) {
            $header = trim((string) $cell) ?: 'column '.($index + 1);
            $base = $header;

            for ($i = 2; isset($taken[$header]); $i++) {
                $header = "{$base} {$i}";
            }

            $taken[$header] = true;
            $headers[] = $header;
        }

        return $headers;
    }

    protected static function looksLikeDate(string $value): bool
    {
        if (! preg_match('/\d/', $value) || is_numeric($value)) {
            return false;
        }

        try {
            Carbon::parse($value);

            return true;
        } catch (Throwable) {
            return false;
        }
    }
}
