<?php

declare(strict_types=1);

use App\Models\Mod;
use App\Models\ModUserDownload;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\SptVersion;
use App\Models\User;
use Illuminate\Support\Facades\Date;

/**
 * @param  array<string, mixed>  $versionAttributes
 * @return array{Mod, ModVersion}
 */
function cardFixtureAtVersion(string $versionString, array $versionAttributes = []): array
{
    SptVersion::factory()->create(['version' => '3.11.4']);
    $mod = Mod::factory()->create(['name' => 'Card Fixture']);
    $version = ModVersion::factory()->recycle($mod)->create([
        'version' => $versionString,
        'spt_version_constraint' => '3.11.4',
        ...$versionAttributes,
    ]);

    return [$mod->refresh(), $version];
}

describe('Mod Card Blade Component', function (): void {
    it('renders the endorsement figure with a formatted count and pluralized title', function (int $count, string $title): void {
        SptVersion::factory()->create(['version' => '3.11.4']);
        $mod = Mod::factory()->create(['name' => 'Card Fixture']);
        $version = ModVersion::factory()->recycle($mod)->create(['spt_version_constraint' => '3.11.4']);
        $mod->refresh();

        $this->blade(
            '<x-mod.card :mod="$mod" :version="$version" :endorsements-count="$count" />',
            ['mod' => $mod, 'version' => $version, 'count' => $count],
        )->assertSee($title);
    })->with([
        [1234, '1,234 Endorsements'],
        [1, '1 Endorsement'],
        [0, '0 Endorsements'],
    ]);

    it('renders no endorsement figure when the count is omitted', function (): void {
        SptVersion::factory()->create(['version' => '3.11.4']);
        $mod = Mod::factory()->create(['name' => 'Card Fixture']);
        $version = ModVersion::factory()->recycle($mod)->create(['spt_version_constraint' => '3.11.4']);
        $mod->refresh();

        $this->blade(
            '<x-mod.card :mod="$mod" :version="$version" />',
            ['mod' => $mod, 'version' => $version],
        )->assertDontSee('Endorsement');
    });
});

describe('Mod Card last download pill', function (): void {
    it('marks a mod the user has on its latest version as downloaded', function (): void {
        [$mod, $version] = cardFixtureAtVersion('2.0.0');
        $user = User::factory()->create();
        ModUserDownload::factory()->forVersion($version)->for($user)->create();

        $this->actingAs($user)
            ->blade('<x-mod.card :mod="$mod" :version="$version" />', ['mod' => $mod, 'version' => $version])
            ->assertSee('Downloaded')
            ->assertSee('You have the latest version')
            ->assertDontSee('Update available');
    });

    it('flags an update when the user downloaded an older version', function (): void {
        [$mod, $version] = cardFixtureAtVersion('2.0.0');
        $user = User::factory()->create();
        ModUserDownload::factory()->for($user)->create(['mod_id' => $mod->id, 'version' => '1.0.0']);

        $this->actingAs($user)
            ->blade('<x-mod.card :mod="$mod" :version="$version" />', ['mod' => $mod, 'version' => $version])
            ->assertSee('Update available')
            ->assertSee('You have v1.0.0, v2.0.0 is out')
            ->assertDontSee('You have the latest version');
    });

    it('shows no pill to guests', function (): void {
        [$mod, $version] = cardFixtureAtVersion('2.0.0');
        ModUserDownload::factory()->forVersion($version)->create();

        $this->blade('<x-mod.card :mod="$mod" :version="$version" />', ['mod' => $mod, 'version' => $version])
            ->assertDontSee('Downloaded')
            ->assertDontSee('Update available');
    });
});

describe('Mod Card updated date', function (): void {
    it('shows when the version was uploaded, rounded', function (int $daysAgo, string $text): void {
        [$mod, $version] = cardFixtureAtVersion('2.0.0', ['created_at' => now()->subDays($daysAgo)]);

        $this->blade('<x-mod.card :mod="$mod" :version="$version" />', ['mod' => $mod, 'version' => $version])
            ->assertSee($text);
    })->with([
        [13, 'Updated 2 weeks ago'],
        [200, 'Updated 7 months ago'],
        [700, 'Updated 2 years ago'],
    ]);

    it('keeps the date beside endorsement and favourites counts', function (): void {
        [$mod, $version] = cardFixtureAtVersion('2.0.0', ['created_at' => now()->subDays(200)]);

        $this->blade(
            '<x-mod.card :mod="$mod" :version="$version" :endorsements-count="5" :favourites-count="3" />',
            ['mod' => $mod, 'version' => $version],
        )->assertSee('Updated 7 months ago');
    });

    it('puts the full upload time in the viewer timezone in the popup', function (): void {
        [$mod, $version] = cardFixtureAtVersion('2.0.0', ['created_at' => Date::parse('2026-06-15 12:30:00', 'UTC')]);

        $this->actingAs(User::factory()->create(['timezone' => 'Europe/Madrid']))
            ->blade('<x-mod.card :mod="$mod" :version="$version" />', ['mod' => $mod, 'version' => $version])
            ->assertSee('Version 2.0.0 uploaded')
            ->assertSee('Monday, June 15, 2026 at 2:30 PM CEST');
    });

    it('shows guests the popup time in the app timezone', function (): void {
        [$mod, $version] = cardFixtureAtVersion('2.0.0', ['created_at' => Date::parse('2026-06-15 12:30:00', 'UTC')]);

        $this->blade('<x-mod.card :mod="$mod" :version="$version" />', ['mod' => $mod, 'version' => $version])
            ->assertSee('Monday, June 15, 2026 at 12:30 PM UTC');
    });

    it('omits the date when the version has no upload time', function (): void {
        [$mod, $version] = cardFixtureAtVersion('2.0.0');
        ModVersion::query()->whereKey($version->id)->update(['created_at' => null, 'latest_build_at' => null]);
        $version->refresh();

        $this->blade('<x-mod.card :mod="$mod" :version="$version" />', ['mod' => $mod, 'version' => $version])
            ->assertSee('Card Fixture')
            ->assertDontSee('Updated');
    });

    it('shows Version 1.0.0 updated in the card popup after a late build', function (): void {
        [$mod, $version] = cardFixtureAtVersion('1.0.0', ['created_at' => now()->subDays(30)]);
        SptVersion::factory()->create(['version' => '3.10.0']);
        ModVersionBuild::factory()->for($version, 'modVersion')->create([
            'spt_version_constraint' => '3.10.0',
            'created_at' => now()->subDay(),
        ]);
        $version->refresh();

        $this->blade('<x-mod.card :mod="$mod" :version="$version" />', ['mod' => $mod, 'version' => $version])
            ->assertSee('Updated 1 day ago')
            ->assertSee('Version 1.0.0 updated')
            ->assertDontSee('Version 1.0.0 uploaded');
    });
});
