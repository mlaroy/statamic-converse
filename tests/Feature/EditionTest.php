<?php

namespace Cascadia\StatamicConverse\Tests\Feature;

use Cascadia\StatamicConverse\Permissions;
use Cascadia\StatamicConverse\Support\Edition;
use Cascadia\StatamicConverse\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Statamic\Auth\Permissions as StatamicPermissions;
use Statamic\Facades\Addon;
use Statamic\Facades\Permission;

/**
 * Free is the default; Pro only when the site picks it. Statamic does the
 * licensing, so nothing here checks a license.
 */
class EditionTest extends TestCase
{
    public function test_the_editions_come_from_composer_json_with_free_first(): void
    {
        $this->assertSame(['free', 'pro'], Addon::get(Edition::PACKAGE)->editions()->all());
    }

    public function test_a_site_that_never_chose_an_edition_is_on_free(): void
    {
        $this->assertNull(config('statamic.editions.addons.'.Edition::PACKAGE));
        $this->assertSame('free', Edition::current());
        $this->assertFalse(Edition::isPro());
    }

    public function test_pro_when_the_site_picks_it(): void
    {
        config(['statamic.editions.addons.'.Edition::PACKAGE => 'pro']);

        $this->assertSame('pro', Edition::current());
        $this->assertTrue(Edition::isPro());
    }

    public function test_an_unknown_edition_falls_back_to_free(): void
    {
        config(['statamic.editions.addons.'.Edition::PACKAGE => 'enterprise']);

        $this->assertSame('free', Edition::current());
        $this->assertFalse(Edition::isPro());
    }

    /**
     * @return array<string, array{?string, bool}>
     */
    public static function editionsAndPermissions(): array
    {
        return ['never chosen' => [null, false], 'free' => ['free', false], 'pro' => ['pro', true]];
    }

    #[DataProvider('editionsAndPermissions')]
    public function test_each_edition_registers_its_permissions(?string $edition, bool $pro): void
    {
        config(['statamic.editions.addons.'.Edition::PACKAGE => $edition]);
        app(StatamicPermissions::class)->boot();

        $this->assertNotNull(Permission::get(Permissions::USE_ASSISTANT));
        $this->assertSame($pro, Permission::get(Permissions::VIEW_CHANGES) !== null);
        $this->assertSame($pro, Permission::get(Permissions::VIEW_USAGE) !== null);
    }
}
