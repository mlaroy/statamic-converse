<?php

namespace Cascadia\StatamicConverse\Tests\Feature;

use Cascadia\StatamicConverse\Support\CsvException;
use Cascadia\StatamicConverse\Support\CsvFile;
use Cascadia\StatamicConverse\Tests\TestCase;

/**
 * Pro: CSVs are read on the server, whatever spreadsheet saved them.
 */
class CsvFileTest extends TestCase
{
    public function test_a_plain_csv_with_a_header_row(): void
    {
        $file = CsvFile::parse("title,price\nHarbour View,525000\nGarden Suite,410000\n");

        $this->assertSame(['title', 'price'], $file->headers);
        $this->assertCount(2, $file->rows);
        $this->assertSame(['_row' => '2', 'title' => 'Harbour View', 'price' => '525000'], $file->rows[0]);
        $this->assertSame(',', $file->delimiter);
    }

    public function test_a_column_named_row_cant_overwrite_the_row_number(): void
    {
        $file = CsvFile::parse("_row,title\n99,Harbour View\n");

        $this->assertSame(['_row 2', 'title'], $file->headers);
        $this->assertSame(['_row' => '2', '_row 2' => '99', 'title' => 'Harbour View'], $file->rows[0]);
    }

    public function test_a_byte_order_mark_and_windows_line_endings(): void
    {
        $file = CsvFile::parse("\xEF\xBB\xBFtitle,price\r\nHarbour View,1\r\n");

        $this->assertSame(['title', 'price'], $file->headers);
        $this->assertSame('UTF-8 (with BOM)', $file->encoding);
    }

    public function test_excel_style_semicolons_and_windows_1252(): void
    {
        $file = CsvFile::parse(mb_convert_encoding("title;city\nCaf\u{e9} Row;Montr\u{e9}al\n", 'Windows-1252', 'UTF-8'));

        $this->assertSame(';', $file->delimiter);
        $this->assertSame('Windows-1252', $file->encoding);
        $this->assertSame("Caf\u{e9} Row", $file->rows[0]['title']);
    }

    public function test_a_bom_in_front_of_windows_1252_still_reads(): void
    {
        $file = CsvFile::parse("\xEF\xBB\xBFtitle,city\nCaf\xe9,x\n");

        $this->assertSame("Caf\u{e9}", $file->rows[0]['title']);
    }

    public function test_tabs_and_pipes(): void
    {
        $this->assertSame("\t", CsvFile::parse("a\tb\n1\t2\n")->delimiter);
        $this->assertSame('|', CsvFile::parse("a|b\n1|2\n")->delimiter);
    }

    public function test_quoted_fields_with_delimiters_quotes_and_line_breaks(): void
    {
        $file = CsvFile::parse("title,summary\n\"Smith, Jones & Co\",\"Two lines\nhere, with \"\"quotes\"\"\"\nNext,ok\n");

        $this->assertCount(2, $file->rows);
        $this->assertSame('Smith, Jones & Co', $file->rows[0]['title']);
        $this->assertSame("Two lines\nhere, with \"quotes\"", $file->rows[0]['summary']);
        // Row numbers are spreadsheet rows: a cell with a line break is still one row.
        $this->assertSame('3', $file->rows[1]['_row']);
    }

    public function test_empty_rows_are_skipped_and_short_rows_are_padded(): void
    {
        $file = CsvFile::parse("\n\ntitle,price,notes\n\nA,1\n,,\nB,2,x\n");

        $this->assertSame(['A', 'B'], array_column($file->rows, 'title'));
        $this->assertSame('', $file->rows[0]['notes']);
    }

    public function test_blank_and_repeated_headers_get_names(): void
    {
        $this->assertSame(['title', 'column 2', 'title 2'], CsvFile::parse("title,,title\n1,2,3\n")->headers);
    }

    public function test_column_types_are_detected(): void
    {
        $types = CsvFile::parse("n,f,b,d,t,e\n1,1.5,yes,2026-12-31,hello,\n2,3,no,Jan 5 2027,world,\n")->types();

        $this->assertSame(['n' => 'integer', 'f' => 'number', 'b' => 'boolean', 'd' => 'date', 't' => 'text', 'e' => 'empty'], $types);
    }

    public function test_too_many_rows_empty_files_and_no_header(): void
    {
        $this->assertSame(3, count(CsvFile::parse("a\n1\n2\n3\n", 3)->rows));

        foreach (["a\n1\n2\n3\n4\n" => 'more than 3 rows', '' => 'empty', "\n\n" => 'empty'] as $contents => $message) {
            try {
                CsvFile::parse($contents, 3);
                $this->fail('No exception for '.json_encode($contents));
            } catch (CsvException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    public function test_too_many_columns_are_refused_and_duplicate_headers_get_numbers(): void
    {
        $file = CsvFile::parse("a,a,a,,b\n1,2,3,4,5\n");
        $this->assertSame(['a', 'a 2', 'a 3', 'column 4', 'b'], $file->headers);

        $this->expectException(CsvException::class);
        $this->expectExceptionMessage('Up to 200 are supported');

        CsvFile::parse(implode(',', range(1, 201))."\n".implode(',', range(1, 201))."\n");
    }
}
