<?php

namespace Cascadia\StatamicConverse\Tests\Feature;

use Cascadia\StatamicConverse\ChangeLog\ChangeRecord;
use Cascadia\StatamicConverse\Tests\Concerns\CallsTools;
use Cascadia\StatamicConverse\Tests\Concerns\HasListings;
use Cascadia\StatamicConverse\Tests\Concerns\RunsChats;
use Cascadia\StatamicConverse\Tests\TestCase;
use Cascadia\StatamicConverse\Tools\ImportCsv;
use Cascadia\StatamicConverse\Tools\InspectCsv;
use Cascadia\StatamicConverse\Tools\PreviewCsvImport;
use Laravel\Ai\Tools\Request;
use Statamic\Facades\Blink;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Fields\Field;

/**
 * Pro: creating and updating entries from a CSV in the chat.
 */
class CsvImportTest extends TestCase
{
    use CallsTools;
    use HasListings;
    use RunsChats;

    protected ?string $edition = 'pro';

    private const CSV = <<<'CSV'
mls,title,price,status,tags
A100,Harbour View,525000,sold,Waterfront
A200,Garden Suite,410000,for_sale,
A300,City Loft,,for_sale,Downtown
A400,Bad Option,1,gone,
A100,Duplicate,2,sold,
A500,Unchanged,100000,for_sale,
CSV;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpListings();
        $this->listing('harbour-view', ['mls' => 'A100', 'status' => 'for_sale']);
        $this->listing('unchanged', ['mls' => 'A500', 'status' => 'for_sale']);
        $this->listing('city-loft', ['mls' => 'A300', 'price' => 300000, 'status' => 'sold']);
        $this->attachCsv(self::CSV);
    }

    protected function tearDown(): void
    {
        $this->tearDownListings();

        parent::tearDown();
    }

    private function attachCsv(string $contents, string $name = 'listings.csv'): void
    {
        $this->attachFile($name, $contents, id: 'csv-1');
    }

    private function arguments(array $extra = []): array
    {
        return [
            'attachment_id' => 'csv-1',
            'collection' => 'listings',
            'mapping' => [
                ['column' => 'mls', 'field' => 'mls'],
                ['column' => 'title', 'field' => 'title'],
                ['column' => 'price', 'field' => 'price'],
                ['column' => 'status', 'field' => 'status'],
                ['column' => 'tags', 'field' => 'tags'],
            ],
            'match_by' => 'mls',
            ...$extra,
        ];
    }

    private function editor(array $extra = [])
    {
        return $this->lister('importer', $extra);
    }

    private function preview(array $arguments, $user = null): array
    {
        return json_decode($this->as($user ?? $this->editor(), fn () => (new PreviewCsvImport)->handle(new Request($arguments))), true);
    }

    private function import(array $arguments, $user = null): array
    {
        return json_decode($this->as($user ?? $this->editor(), fn () => (new ImportCsv)->handle(new Request($arguments))), true);
    }

    public function test_inspect_csv_shows_columns_types_and_a_sample_only(): void
    {
        $result = json_decode($this->as($this->editor(), fn () => (new InspectCsv)->handle(new Request(['attachment_id' => 'csv-1']))), true);

        $this->assertSame(['mls', 'title', 'price', 'status', 'tags'], $result['columns']);
        $this->assertSame(6, $result['rows']);
        $this->assertSame('integer', $result['column_types']['price']);
        $this->assertCount(5, $result['sample']);
        $this->assertArrayNotHasKey('_row', $result['sample'][0]);
    }

    public function test_the_preview_counts_new_updated_unchanged_and_skipped_rows_with_reasons(): void
    {
        $preview = $this->preview($this->arguments());

        $this->assertSame(['create' => 1, 'update' => 2, 'unchanged' => 1, 'skipped' => 2], $preview['counts']);
        $this->assertSame('drafts', $preview['new_entries']);
        $this->assertSame('Garden Suite', $preview['create'][0]['title']);
        $this->assertSame(['Price' => '100,000 → 525,000', 'Status' => 'For sale → Sold', 'Tags' => '(none) → Waterfront'], $preview['update'][0]['changes']);
        $skipped = collect($preview['skipped'])->pluck('reason', 'row');
        $this->assertStringContainsString("doesn't have the option \"gone\"", $skipped[5]);
        $this->assertSame('it has the same mls as row 2', $skipped[6]);
    }

    public function test_blank_cells_leave_values_alone_unless_asked_to_clear(): void
    {
        // City Loft's price cell is blank: kept by default...
        $kept = collect($this->preview($this->arguments())['update'])->firstWhere('row', 4);
        $this->assertSame(['Status' => 'Sold → For sale', 'Tags' => '(none) → Downtown'], $kept['changes']);

        // ...and cleared only when asked (then price is required, so the row is skipped).
        $cleared = collect($this->preview($this->arguments(['blank_cells' => 'clear']))['skipped'])->firstWhere('row', 4);
        $this->assertStringContainsString('required', $cleared['reason']);
    }

    public function test_the_mapping_is_checked_against_the_csv_and_the_blueprint(): void
    {
        $bad = fn (array $mapping, string $matchBy = 'mls') => $this->preview([...$this->arguments(), 'mapping' => $mapping, 'match_by' => $matchBy])['error'];

        $this->assertStringContainsString('no column "nope"', $bad([['column' => 'nope', 'field' => 'mls']]));
        $this->assertStringContainsString('is a replicator field', $bad([['column' => 'mls', 'field' => 'mls'], ['column' => 'title', 'field' => 'extras']]));
        $this->assertStringContainsString('no field "colour"', $bad([['column' => 'mls', 'field' => 'mls'], ['column' => 'title', 'field' => 'colour']]));
        $this->assertStringContainsString('Two columns are mapped to "title"', $bad([['column' => 'mls', 'field' => 'title'], ['column' => 'title', 'field' => 'title']], 'title'));
        $this->assertStringContainsString('match_by must be one of the mapped fields', $bad([['column' => 'title', 'field' => 'title']]));
    }

    public function test_unknown_terms_skip_the_row(): void
    {
        $this->attachCsv("mls,title,price,tags\nA100,Harbour View,1,Beachy\n");

        $preview = $this->preview([...$this->arguments(), 'mapping' => [
            ['column' => 'mls', 'field' => 'mls'], ['column' => 'title', 'field' => 'title'], ['column' => 'price', 'field' => 'price'], ['column' => 'tags', 'field' => 'tags'],
        ]]);

        $this->assertStringContainsString('no term "Beachy"', $preview['error']);
    }

    public function test_a_tags_column_needs_a_taxonomy_the_person_can_view(): void
    {
        $this->attachCsv("mls,title,price,tags\nA100,Harbour View,1,Waterfront\n");
        $blind = $this->staff('blind', ['access cp', 'use converse assistant', 'view listings entries', 'edit listings entries', 'create listings entries']);

        $preview = $this->preview([...$this->arguments(), 'mapping' => [
            ['column' => 'mls', 'field' => 'mls'], ['column' => 'title', 'field' => 'title'], ['column' => 'price', 'field' => 'price'], ['column' => 'tags', 'field' => 'tags'],
        ]], $blind);

        $this->assertStringContainsString("\"Tags\" uses a taxonomy blind can't view", $preview['error']);
    }

    public function test_import_creates_drafts_updates_mapped_fields_and_reports_skips(): void
    {
        $result = $this->import($this->arguments());

        $this->assertCount(1, $result['created']);
        $this->assertCount(2, $result['updated']);
        $this->assertSame(1, $result['unchanged']);
        $this->assertCount(2, $result['skipped']);

        $created = Entry::query()->where('collection', 'listings')->where('slug', 'garden-suite')->first();
        $this->assertFalse($created->published());
        $this->assertSame(410000, $created->get('price'));
        $this->assertSame('A200', $created->get('mls'));

        $updated = Entry::find('listings-harbour-view');
        $this->assertSame(525000, $updated->get('price'));
        $this->assertSame(['waterfront'], $updated->get('tags'));
        $this->assertSame('Harbour View', $updated->get('title'));
        $this->assertSame(300000, Entry::find('listings-city-loft')->get('price'));
    }

    public function test_the_card_summarises_the_batch(): void
    {
        $reason = $this->as($this->editor(), fn () => (new ImportCsv)->shouldRequestApproval(new Request($this->arguments()))->reason);

        $this->assertStringStartsWith('Update 2 and create 1 entries in Listings from listings.csv; 2 rows skipped; 1 already up to date. New entries are saved as drafts.', $reason);
        $this->assertStringContainsString('• Row 2: Harbour View [listings]: Price: 100,000 → 525,000; Status: For sale → Sold; Tags: (none) → Waterfront', $reason);
        $this->assertStringContainsString('• Row 3: new "Garden Suite"', $reason);
        $this->assertStringContainsString('• Row 5 (A400) skipped:', $reason);
    }

    public function test_cards_show_big_numbers_with_thousands_separators(): void
    {
        $describe = fn (string $type, mixed $value): string => (fn () => $this->describeValue(new Field('n', ['type' => $type]), $value))->call(new ImportCsv);

        $this->assertSame('699,000', $describe('integer', 699000));
        $this->assertSame('699,000', $describe('integer', '699000'));
        $this->assertSame('-1,250,000', $describe('integer', -1250000));
        $this->assertSame('12,345.75', $describe('float', 12345.75));
        $this->assertSame('2026', $describe('integer', 2026));
        $this->assertSame('9999', $describe('integer', '9999'));
        $this->assertSame('(empty)', $describe('integer', null));
        $this->assertSame('12abc', $describe('integer', '12abc'));
        $this->assertSame('699000', $describe('text', '699000'));
    }

    public function test_publishing_new_entries_needs_permission(): void
    {
        $this->assertStringContainsString("doesn't have permission to publish Listings entries", $this->preview($this->arguments(['publish' => true]))['error']);

        $publisher = $this->editor(['publish listings entries']);
        $this->import($this->arguments(['publish' => true]), $publisher);

        $this->assertTrue(Entry::query()->where('collection', 'listings')->where('slug', 'garden-suite')->first()->published());
    }

    public function test_rows_follow_the_persons_permissions(): void
    {
        $viewer = $this->staff('viewer', ['access cp', 'use converse assistant', 'view listings entries', 'view tags terms']);

        $preview = $this->preview($this->arguments(), $viewer);

        $this->assertStringContainsString('Nothing to import', $preview['error']);
        $this->assertStringContainsString("doesn't have permission to edit", $preview['error']);
    }

    public function test_the_change_log_shows_every_entrys_change(): void
    {
        $this->setUpChats();
        $this->editor();
        $this->modelCalls('import_csv', $this->arguments());

        $thread = $this->terminal('Import it', 'importer');
        $this->terminal('yes', 'importer', $thread);

        $record = ChangeRecord::sole();
        $entries = collect($record->entries)->keyBy('title');

        $this->assertSame('approved', $record->outcome);
        $this->assertEqualsCanonicalizing(['Garden Suite', 'Harbour View', 'City Loft'], $entries->keys()->all());
        $this->assertSame(['price' => 100000, 'status' => 'for_sale'], array_intersect_key($entries['Harbour View']['before'], ['price' => 1, 'status' => 1]));
        $this->assertSame(525000, $entries['Harbour View']['after']['price']);
        $this->assertSame(410000, $entries['Garden Suite']['after']['price']);
    }

    public function test_cells_can_use_option_labels_and_term_titles(): void
    {
        $this->attachCsv("mls,status,tags\nA100,Sold,\"Waterfront, downtown\"\n");

        $this->import([...$this->arguments(), 'mapping' => [
            ['column' => 'mls', 'field' => 'mls'], ['column' => 'status', 'field' => 'status'], ['column' => 'tags', 'field' => 'tags'],
        ]]);

        $this->assertSame('sold', Entry::find('listings-harbour-view')->get('status'));
        $this->assertSame(['waterfront', 'downtown'], Entry::find('listings-harbour-view')->get('tags'));
    }

    public function test_a_sandbox_like_tags_column_goes_in_the_same_batch(): void
    {
        // The sandbox's Listings: a terms field named tags, on a collection that uses the tags taxonomy.
        $this->attachCsv("MLS,Title,Price,Status,Bedrooms,Tags\nA100,Harbour View,475000,pending,2,Waterfront\nA300,City Loft,599000,sold,3,Downtown\n");

        $preview = $this->preview([...$this->arguments(), 'mapping' => [
            ['column' => 'MLS', 'field' => 'mls'], ['column' => 'Title', 'field' => 'title'], ['column' => 'Price', 'field' => 'price'], ['column' => 'Tags', 'field' => 'tags'],
        ]]);

        $this->assertSame(2, $preview['counts']['update']);
        $this->assertSame('(none) → Waterfront', $preview['update'][0]['changes']['Tags']);
    }

    // Matching

    /**
     * Import a CSV with just these columns, each mapped to the field of the same name.
     *
     * @return array<string, mixed>
     */
    private function importColumns(string $csv, string $matchBy, array $extra = []): array
    {
        $this->attachCsv($csv);
        $columns = str_getcsv(strtok($csv, "\n"), ',', '"', '');

        return $this->import(['attachment_id' => 'csv-1', 'collection' => 'listings', 'mapping' => array_map(fn ($column) => ['column' => $column, 'field' => $column], $columns), 'match_by' => $matchBy, ...$extra]);
    }

    public function test_a_key_that_matches_more_than_one_entry_skips_the_row(): void
    {
        $this->listing('harbour-view-copy', ['mls' => 'A100']);

        $result = $this->importColumns("mls,price\nA100,1\n", 'mls');

        $this->assertStringContainsString('row 2: more than one entry has that mls', $result['error']);
        $this->assertSame(100000, Entry::find('listings-harbour-view')->get('price'));
        $this->assertSame(100000, Entry::find('listings-harbour-view-copy')->get('price'));
    }

    public function test_titles_match_whatever_their_case_and_slugs_by_their_slug_form(): void
    {
        $byTitle = $this->importColumns("title,price\n  hARBOUR view ,111\n", 'title');
        $bySlug = $this->importColumns("slug,price\nCITY-LOFT,222\n", 'slug');

        $this->assertCount(1, $byTitle['updated']);
        $this->assertSame(111, Entry::find('listings-harbour-view')->get('price'));
        $this->assertCount(1, $bySlug['updated']);
        $this->assertSame(222, Entry::find('listings-city-loft')->get('price'));
        $this->assertSame('city-loft', Entry::find('listings-city-loft')->slug());
        $this->assertSame(3, Entry::query()->where('collection', 'listings')->count());
    }

    public function test_other_fields_match_exactly(): void
    {
        $result = $this->importColumns("mls,title,price\na100,Lowercase Key,5\n", 'mls', ['create_missing' => false]);

        $this->assertStringContainsString('no entry matches it and creating is off', $result['error']);
        $this->assertSame(100000, Entry::find('listings-harbour-view')->get('price'));
    }

    public function test_updating_and_creating_can_each_be_turned_off(): void
    {
        $csv = "mls,title,price\nA100,Harbour View,1\nA900,New Place,2\n";

        $noUpdates = $this->importColumns($csv, 'mls', ['update_existing' => false]);

        $this->assertSame([['row' => 2, 'reason' => 'it matches an existing entry and updating is off']], $noUpdates['skipped']);
        $this->assertSame(100000, Entry::find('listings-harbour-view')->get('price'));
        $this->assertSame(1, Entry::query()->where('collection', 'listings')->where('mls', 'A900')->count());

        $noCreates = $this->importColumns("mls,title,price\nA100,Harbour View,1\nA901,Another Place,2\n", 'mls', ['create_missing' => false]);

        $this->assertSame([['row' => 3, 'reason' => 'no entry matches it and creating is off']], $noCreates['skipped']);
        $this->assertSame(1, Entry::find('listings-harbour-view')->get('price'));
        $this->assertSame(0, Entry::query()->where('collection', 'listings')->where('mls', 'A901')->count());
    }

    public function test_a_row_without_a_key_is_skipped_not_created(): void
    {
        $result = $this->importColumns("mls,title,price\n,No Key,5\nA100,Harbour View,7\n", 'mls');

        $this->assertSame([['row' => 2, 'reason' => 'it has no mls']], $result['skipped']);
        $this->assertSame(7, Entry::find('listings-harbour-view')->get('price'));
        $this->assertNull(Entry::query()->where('collection', 'listings')->where('title', 'No Key')->first());
    }

    public function test_new_rows_never_take_a_slug_thats_already_used(): void
    {
        $result = $this->importColumns("mls,title,price\nA800,Garden Suite,1\nA801,Garden-Suite,2\nA802,City Loft,3\n", 'mls');

        $this->assertCount(1, $result['created']);
        $this->assertSame('garden-suite', Entry::query()->where('collection', 'listings')->where('mls', 'A800')->first()->slug());
        $this->assertSame([
            ['row' => 3, 'reason' => 'another entry already has the slug "garden-suite"'],
            ['row' => 4, 'reason' => 'another entry already has the slug "city-loft"'],
        ], $result['skipped']);
        $this->assertSame(0, Entry::query()->where('collection', 'listings')->whereIn('mls', ['A801', 'A802'])->count());
        $this->assertSame(300000, Entry::find('listings-city-loft')->get('price'));
    }

    public function test_new_rows_in_a_dated_collection_get_a_date(): void
    {
        Collection::find('listings')->dated(true)->save();
        Blink::flush();

        $result = $this->importColumns("mls,title,price\nA800,Today,1\n", 'mls');

        $this->assertCount(1, $result['created'], json_encode($result));
        $this->assertSame(now()->toDateString(), Entry::query()->where('collection', 'listings')->where('mls', 'A800')->first()->date()->toDateString());
    }
}
