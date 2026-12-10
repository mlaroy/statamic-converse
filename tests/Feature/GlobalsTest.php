<?php

namespace Cascadia\StatamicConverse\Tests\Feature;

use Cascadia\StatamicConverse\ChangeLog\ChangeRecord;
use Cascadia\StatamicConverse\Support\BardContent;
use Cascadia\StatamicConverse\Tests\Concerns\CallsTools;
use Cascadia\StatamicConverse\Tests\Concerns\HasListings;
use Cascadia\StatamicConverse\Tests\Concerns\RunsChats;
use Cascadia\StatamicConverse\Tests\TestCase;
use Cascadia\StatamicConverse\Tools\GetGlobals;
use Cascadia\StatamicConverse\Tools\ListGlobals;
use Cascadia\StatamicConverse\Tools\UpdateGlobals;
use Illuminate\Support\Facades\File;
use Inertia\Testing\AssertableInertia;
use Laravel\Ai\Tools\Request;
use Statamic\Facades\GlobalSet;
use Statamic\Facades\Site;

/**
 * Pro: global sets. Statamic's one permission per set ("edit {handle}
 * globals") covers seeing and changing it; multisite sets are edited one
 * site at a time, and a site can inherit values from another.
 */
class GlobalsTest extends TestCase
{
    use CallsTools;
    use HasListings;
    use RunsChats;

    protected ?string $edition = 'pro';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpListings();

        File::ensureDirectoryExists($this->blueprints.'/globals');
        File::put($this->blueprints.'/globals/site_settings.yaml', <<<'YAML'
title: 'Site settings'
fields:
  - { handle: phone, field: { type: text, display: Phone } }
  - { handle: address, field: { type: textarea, display: Address } }
  - { handle: announcement, field: { type: bard, display: Announcement, buttons: [bold, italic, anchor] } }
  - { handle: logo, field: { type: assets, display: Logo, container: assets, max_files: 1 } }
  - { handle: api_secret, field: { type: text, display: Secret, visibility: hidden } }
YAML);
    }

    protected function tearDown(): void
    {
        $this->tearDownListings();

        parent::tearDown();
    }

    private function singleSite(): void
    {
        $set = GlobalSet::make('site_settings')->title('Site settings');
        $set->save();
        $set->makeLocalization('default')->data(['phone' => '555-0100'])->save();
    }

    private function multisite(): void
    {
        config(['statamic.system.multisite' => true]);
        Site::setSites([
            'en' => ['name' => 'English', 'url' => '/', 'locale' => 'en_US'],
            'fr' => ['name' => 'French', 'url' => '/fr/', 'locale' => 'fr_FR'],
        ]);

        $set = GlobalSet::make('site_settings')->title('Site settings')->sites(['en' => null, 'fr' => 'en']);
        $set->save();
        $set->makeLocalization('en')->data(['phone' => '555-0100', 'address' => '1 Main St'])->save();
        $set->makeLocalization('fr')->data(['address' => '1 rue Principale'])->save();
    }

    private function editor(array $extra = [])
    {
        return $this->staff('editor', ['access cp', 'use converse assistant', 'edit site_settings globals', ...$extra]);
    }

    public function test_people_without_the_permission_dont_see_or_change_a_set(): void
    {
        $this->singleSite();
        $other = $this->staff('other', ['access cp', 'use converse assistant']);

        $this->assertSame([], $this->tool(ListGlobals::class, [], $other)['globals']);
        $this->assertStringContainsString("There's no global set [site_settings]", $this->tool(GetGlobals::class, ['globals' => 'site_settings'], $other)['error']);
        $this->assertStringContainsString("There's no global set [Site settings]", $this->tool(UpdateGlobals::class, ['globals' => 'Site settings', 'fields' => $this->field('phone', '1')], $other)['error']);
        $this->assertSame('555-0100', GlobalSet::findByHandle('site_settings')->inDefaultSite()->get('phone'));
    }

    public function test_get_globals_shows_every_field_including_empty_ones(): void
    {
        $this->singleSite();

        $result = $this->tool(GetGlobals::class, ['globals' => 'Site settings'], $this->editor());
        $fields = collect($result['fields'])->keyBy('handle');

        $this->assertSame(['handle' => 'site_settings', 'title' => 'Site settings'], ['handle' => $result['handle'], 'title' => $result['title']]);
        $this->assertSame('555-0100', $result['values']['phone']);
        $this->assertTrue($fields['address']['empty']);
        $this->assertTrue($fields['announcement']['assistant_can_set']);
        $this->assertSame('assets', $fields['logo']['type']);
        $this->assertStringContainsString('/globals/site_settings', $result['edit_url']);
    }

    public function test_get_globals_leaves_out_hidden_fields(): void
    {
        $set = GlobalSet::make('site_settings')->title('Site settings');
        $set->save();
        $set->makeLocalization('default')->data(['phone' => '555-0100', 'api_secret' => 'shh'])->save();

        $result = $this->tool(GetGlobals::class, ['globals' => 'site_settings'], $this->editor());

        $this->assertArrayNotHasKey('api_secret', $result['values']);
        $this->assertStringNotContainsString('shh', json_encode($result));
    }

    public function test_update_global_fields_refuses_hidden_fields(): void
    {
        $set = GlobalSet::make('site_settings')->title('Site settings');
        $set->save();
        $set->makeLocalization('default')->data(['phone' => '555-0100', 'api_secret' => 'shh'])->save();
        $arguments = ['globals' => 'site_settings', 'fields' => $this->field('api_secret', 'leaked')];

        $approval = $this->as($this->editor(), fn () => (new UpdateGlobals)->shouldRequestApproval(new Request($arguments, 'call-secret')));
        $result = $this->tool(UpdateGlobals::class, $arguments, $this->editor());

        $this->assertNull($approval);
        $this->assertStringContainsString("can't be edited in the control panel", $result['error']);
        $this->assertSame('shh', GlobalSet::find('site_settings')->in('default')->get('api_secret'));
    }

    public function test_update_global_fields_changes_simple_bard_and_asset_fields(): void
    {
        $this->singleSite();
        $editor = $this->editor(['view assets assets']);
        $arguments = ['globals' => 'site_settings', 'fields' => [
            ['handle' => 'phone', 'value' => '555-0199'],
            ['handle' => 'announcement', 'value' => 'Closed **Monday**.'],
            ['handle' => 'logo', 'value' => 'elsewhere/logo.png'],
        ]];

        $reason = $this->reason(UpdateGlobals::class, $arguments, $editor);
        $this->tool(UpdateGlobals::class, $arguments, $editor);

        $this->assertStringStartsWith("Change 3 fields on Globals › Site settings:\n• Phone: 555-0100 → 555-0199\n• Announcement: (empty) → 1 block: \"Closed Monday.\"\n• Logo: (none) → logo.png", $reason);
        $variables = GlobalSet::findByHandle('site_settings')->inDefaultSite();
        $this->assertSame('555-0199', $variables->get('phone'));
        $this->assertSame('Closed Monday.', BardContent::toText($variables->get('announcement')));
        $this->assertSame('elsewhere/logo.png', $variables->get('logo'));
    }

    public function test_the_blueprint_and_field_rules_apply(): void
    {
        $this->singleSite();
        $editor = $this->editor(['view assets assets']);

        $this->assertStringContainsString('doesn\'t offer level 2 headings', $this->tool(UpdateGlobals::class, ['globals' => 'site_settings', 'fields' => $this->field('announcement', '## Big')], $editor)['error']);
        $this->assertStringContainsString('no field "fax"', $this->tool(UpdateGlobals::class, ['globals' => 'site_settings', 'fields' => $this->field('fax', '1')], $editor)['error']);
        $this->assertStringContainsString('holds at most 1 file', $this->tool(UpdateGlobals::class, ['globals' => 'site_settings', 'fields' => $this->field('logo', 'listings/one.jpg, listings/two.jpg')], $editor)['error']);
    }

    public function test_multisite_targets_one_site_and_marks_inherited_values(): void
    {
        $this->multisite();
        $editor = $this->editor(['access en site', 'access fr site']);

        $fr = $this->tool(GetGlobals::class, ['globals' => 'site_settings', 'site' => 'fr'], $editor);
        $this->assertSame('en', $fr['inherits_from']);
        $this->assertSame('555-0100', $fr['values']['phone']);
        $this->assertSame('1 rue Principale', $fr['values']['address']);
        $this->assertContains('phone', $fr['inherited']);
        $this->assertTrue(collect($fr['fields'])->firstWhere('handle', 'phone')['inherited']);

        $arguments = ['globals' => 'site_settings', 'site' => 'fr', 'fields' => $this->field('phone', '01 23 45 67 89')];
        $reason = $this->reason(UpdateGlobals::class, $arguments, $editor);
        $this->tool(UpdateGlobals::class, $arguments, $editor);

        $this->assertStringStartsWith("Change 1 field on Globals › Site settings (fr):\n• Phone: 555-0100 (inherited) → 01 23 45 67 89", $reason);
        $this->assertStringContainsString("These become fr's own values; its other fields keep following en.", $reason);
        $this->assertSame('01 23 45 67 89', GlobalSet::findByHandle('site_settings')->in('fr')->get('phone'));
        $this->assertSame('555-0100', GlobalSet::findByHandle('site_settings')->in('en')->get('phone'));
    }

    public function test_multisite_respects_site_access(): void
    {
        $this->multisite();
        $editor = $this->editor(['access en site']);

        $this->assertStringContainsString("can't edit Site settings on the fr site", $this->tool(UpdateGlobals::class, ['globals' => 'site_settings', 'site' => 'fr', 'fields' => $this->field('phone', '1')], $editor)['error']);
        $this->assertStringContainsString("isn't used on the site [de]", $this->tool(GetGlobals::class, ['globals' => 'site_settings', 'site' => 'de'], $editor)['error']);
        $this->assertNull(GlobalSet::findByHandle('site_settings')->in('fr')->get('phone'));
    }

    public function test_the_change_log_records_the_global_set_with_a_link(): void
    {
        $this->setUpChats();
        $this->singleSite();
        $this->editor();
        $this->modelCalls('update_global_fields', ['globals' => 'site_settings', 'fields' => $this->field('phone', '555-0199')]);

        $thread = $this->terminal('Go', 'editor');
        $this->terminal('yes', 'editor', $thread);

        $record = ChangeRecord::sole();
        $this->assertSame('approved', $record->outcome);
        $this->assertSame('globals:site_settings:default', $record->entries[0]['id']);
        $this->assertSame('Globals › Site settings', $record->entries[0]['title']);
        $this->assertSame(['phone' => '555-0100'], $record->entries[0]['before']);
        $this->assertSame(['phone' => '555-0199'], $record->entries[0]['after']);

        $this->actingAs($this->staff('admin', super: true))->get(cp_route('converse.changes'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('records.0.entries.0.editUrl', fn ($url) => str_contains($url, '/globals/site_settings')));
    }
}
