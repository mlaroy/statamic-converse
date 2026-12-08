<?php

namespace Cascadia\StatamicConverse\Tests\Feature;

use Cascadia\StatamicConverse\Tests\Fixtures\RenameEntry;
use Cascadia\StatamicConverse\Tests\Fixtures\TestAgent;
use Cascadia\StatamicConverse\Tests\TestCase;
use Cascadia\StatamicConverse\Tools\GetEntry;
use Cascadia\StatamicConverse\Tools\PublishEntries;
use Cascadia\StatamicConverse\Tools\SearchEntries;
use Cascadia\StatamicConverse\Tools\ToolRegistry;
use Cascadia\StatamicConverse\Tools\UnpublishEntries;
use Illuminate\Support\Facades\File;

/**
 * How sites and tool packs add tools.
 */
class ExtendingTest extends TestCase
{
    public function test_the_registry_has_the_basic_tools_and_takes_more_from_other_packages(): void
    {
        $registry = app(ToolRegistry::class);

        $this->assertSame([SearchEntries::class, GetEntry::class, PublishEntries::class, UnpublishEntries::class], $registry->classes());

        $registry->register(RenameEntry::class);

        $this->assertContains(RenameEntry::class, array_map(fn ($tool) => $tool::class, iterator_to_array((new TestAgent)->tools())));
    }

    public function test_config_can_drop_a_basic_tool(): void
    {
        config(['statamic-converse.tools' => [SearchEntries::class, GetEntry::class]]);

        $this->assertSame([SearchEntries::class, GetEntry::class], app(ToolRegistry::class)->classes());
    }

    public function test_the_make_command_scaffolds_a_write_tool(): void
    {
        $path = app_path('Ai/Tools/UpdateEntryTitle.php');
        File::delete($path);

        $this->artisan('make:converse-tool', ['name' => 'UpdateEntryTitle'])->assertSuccessful();

        $this->assertFileExists($path);
        $contents = File::get($path);
        $this->assertStringContainsString('namespace App\Ai\Tools;', $contents);
        $this->assertStringContainsString('class UpdateEntryTitle extends WriteTool', $contents);

        File::delete($path);
    }
}
