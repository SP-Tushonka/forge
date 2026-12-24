<?php

declare(strict_types=1);

use App\Jobs\SendDiscordNotifications;
use App\Models\Addon;
use App\Models\AddonVersion;
use App\Models\License;
use App\Models\Mod;
use App\Models\ModCategory;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\SptVersion;
use App\Models\User;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    // Mock Discord webhook calls
    Http::fake([
        'discord.com/*' => Http::response('', 204),
        'discordapp.com/*' => Http::response('', 204),
    ]);

    // Set test webhook URL and use sync queue for testing
    config([
        'discord-alerts.webhook_urls.mods' => 'https://discord.com/api/webhooks/test-mods',
        'discord-alerts.webhook_urls.addons' => 'https://discord.com/api/webhooks/test-addons',
        'queue.default' => 'sync', // Use sync queue to execute jobs immediately
    ]);
});

/**
 * @return array<string, mixed>
 */
function firstDiscordEmbed(): array
{
    [$request] = Http::recorded()->first();

    return json_decode((string) $request->body(), true)['embeds'][0] ?? [];
}

it('sends discord notification for newly visible mods', function (): void {
    // Create SPT version
    $sptVersion = SptVersion::factory()->create();

    // Create category first
    $category = ModCategory::factory()->create();

    // Create a mod that should trigger notification
    $mod = Mod::factory()
        ->for(User::factory()->create(), 'owner')
        ->create([
            'category_id' => $category->id,
            'disabled' => false,
            'published_at' => now(),
            'discord_notification_sent' => false,
        ]);

    // Create a version with SPT support to make mod visible
    $modVersion = ModVersion::factory()
        ->for($mod)
        ->create([
            'disabled' => false,
            'published_at' => now(),
        ]);

    // Associate SPT version
    $modVersion->sptVersions()->sync($sptVersion);

    // Run the job
    $job = new SendDiscordNotifications;
    app()->call($job->handle(...));

    // Assert mod was marked as notified
    $mod->refresh();
    expect($mod->discord_notification_sent)->toBeTrue();
});

it('does not send notification for disabled mods', function (): void {
    // Create a disabled mod
    $mod = Mod::factory()
        ->for(User::factory()->create(), 'owner')
        ->create([
            'disabled' => true,
            'published_at' => now(),
            'discord_notification_sent' => false,
        ]);

    // Run the job
    $job = new SendDiscordNotifications;
    app()->call($job->handle(...));

    // Assert mod was not marked as notified
    $mod->refresh();
    expect($mod->discord_notification_sent)->toBeFalse();
});

it('does not send notification for unpublished mods', function (): void {
    // Create an unpublished mod
    $mod = Mod::factory()
        ->for(User::factory()->create(), 'owner')
        ->create([
            'disabled' => false,
            'published_at' => null,
            'discord_notification_sent' => false,
        ]);

    // Run the job
    $job = new SendDiscordNotifications;
    app()->call($job->handle(...));

    // Assert mod was not marked as notified
    $mod->refresh();
    expect($mod->discord_notification_sent)->toBeFalse();
});

it('does not send notification for mods without valid SPT versions', function (): void {
    // Create a mod without any versions
    $mod = Mod::factory()
        ->for(User::factory()->create(), 'owner')
        ->create([
            'disabled' => false,
            'published_at' => now(),
            'discord_notification_sent' => false,
        ]);

    // Run the job
    $job = new SendDiscordNotifications;
    app()->call($job->handle(...));

    // Assert mod was not marked as notified
    $mod->refresh();
    expect($mod->discord_notification_sent)->toBeFalse();
});

it('does not send notification for already notified mods', function (): void {
    // Create SPT version
    $sptVersion = SptVersion::factory()->create();

    // Create a mod that was already notified
    $mod = Mod::factory()
        ->for(User::factory()->create(), 'owner')
        ->create([
            'disabled' => false,
            'published_at' => now(),
            'discord_notification_sent' => true,
        ]);

    // Create a version with SPT support
    $modVersion = ModVersion::factory()
        ->for($mod)
        ->create([
            'disabled' => false,
            'published_at' => now(),
        ]);

    $modVersion->sptVersions()->sync($sptVersion);

    // Run the job
    $job = new SendDiscordNotifications;
    app()->call($job->handle(...));

    // Assert mod still has the sent flag as true
    $mod->refresh();
    expect($mod->discord_notification_sent)->toBeTrue();
});

it('includes all mod details in discord embed', function (): void {
    // Create SPT version
    $sptVersion = SptVersion::factory()->create(['version' => '3.10.0']);

    // Create supporting data
    $category = ModCategory::factory()->create(['title' => 'Weapons']);
    $license = License::factory()->create(['name' => 'MIT']);

    // Create a fully featured mod
    $mod = Mod::factory()
        ->for(User::factory()->create(['name' => 'Test Author']), 'owner')
        ->create([
            'category_id' => $category->id,
            'license_id' => $license->id,
            'name' => 'Amazing Mod',
            'teaser' => 'This is an amazing mod for SPT',
            'thumbnail' => 'https://example.com/thumb.jpg',
            'featured' => true,
            'contains_ads' => false,
            'disabled' => false,
            'published_at' => now(),
            'discord_notification_sent' => false,
        ]);

    // Create a version with SPT support
    $modVersion = ModVersion::factory()
        ->for($mod)
        ->create([
            'disabled' => false,
            'published_at' => now(),
        ]);

    $modVersion->sptVersions()->sync($sptVersion);

    // Run the job
    $job = new SendDiscordNotifications;
    app()->call($job->handle(...));

    // Verify the mod was marked as notified
    $mod->refresh();
    expect($mod->discord_notification_sent)->toBeTrue();
});

it('sends discord notification for new mod versions', function (): void {
    // Create SPT versions
    $sptVersion1 = SptVersion::factory()->create(['version' => '3.10.0']);
    $sptVersion2 = SptVersion::factory()->create(['version' => '3.11.0']);

    // Create a mod that has already sent notification
    $mod = Mod::factory()
        ->for(User::factory()->create(), 'owner')
        ->create([
            'disabled' => false,
            'published_at' => now(),
            'discord_notification_sent' => true, // Already notified
        ]);

    // Create first version (already notified)
    $oldVersion = ModVersion::factory()
        ->for($mod)
        ->create([
            'version' => '1.0.0',
            'disabled' => false,
            'published_at' => now()->subDay(),
            'discord_notification_sent' => true,
        ]);
    $oldVersion->sptVersions()->sync($sptVersion1);

    // Create new version that needs notification
    $newVersion = ModVersion::factory()
        ->for($mod)
        ->create([
            'version' => '2.0.0',
            'disabled' => false,
            'published_at' => now(),
            'discord_notification_sent' => false,
        ]);
    $newVersion->sptVersions()->sync($sptVersion2);

    // Capture HTTP requests
    Http::fake([
        'discord.com/*' => Http::response('', 204),
    ]);

    // Run the job
    $job = new SendDiscordNotifications;
    app()->call($job->handle(...));

    // Assert new version was marked as notified
    $newVersion->refresh();
    expect($newVersion->discord_notification_sent)->toBeTrue();

    // Assert old version still marked as notified
    $oldVersion->refresh();
    expect($oldVersion->discord_notification_sent)->toBeTrue();

    // Verify the notification was sent with the correct version (2.0.0)
    Http::assertSent(function ($request): bool {
        $body = json_decode((string) $request->body(), true);
        $embeds = $body['embeds'] ?? [];

        if (empty($embeds)) {
            return false;
        }

        $embed = $embeds[0];

        return str_contains($embed['title'] ?? '', 'Version 2.0.0');
    });
});

it('sends individual notifications for multiple new versions of same mod', function (): void {
    // Create SPT version
    $sptVersion = SptVersion::factory()->create(['version' => '3.10.0']);

    // Create a mod that has already sent notification
    $mod = Mod::factory()
        ->for(User::factory()->create(), 'owner')
        ->create([
            'disabled' => false,
            'published_at' => now(),
            'discord_notification_sent' => true,
        ]);

    // Create multiple new versions for the same mod
    $version1 = ModVersion::factory()
        ->for($mod)
        ->create([
            'version' => '2.0.0',
            'disabled' => false,
            'published_at' => now()->subHour(),
            'discord_notification_sent' => false,
        ]);
    $version1->sptVersions()->sync($sptVersion);

    $version2 = ModVersion::factory()
        ->for($mod)
        ->create([
            'version' => '2.1.0',
            'disabled' => false,
            'published_at' => now(),
            'discord_notification_sent' => false,
        ]);
    $version2->sptVersions()->sync($sptVersion);

    // Capture HTTP requests
    Http::fake([
        'discord.com/*' => Http::response('', 204),
    ]);

    // Run the job
    $job = new SendDiscordNotifications;
    app()->call($job->handle(...));

    // Assert both versions were marked as notified
    $version1->refresh();
    $version2->refresh();
    expect($version1->discord_notification_sent)->toBeTrue()
        ->and($version2->discord_notification_sent)->toBeTrue();

    // Verify TWO separate notifications were sent (one for each version)
    Http::assertSentCount(2);

    // Verify each notification contains the correct version
    Http::assertSent(function ($request): bool {
        $body = json_decode((string) $request->body(), true);
        $embeds = $body['embeds'] ?? [];

        if (empty($embeds)) {
            return false;
        }

        $embed = $embeds[0];

        return str_contains($embed['title'] ?? '', 'Version 2.0.0');
    });

    Http::assertSent(function ($request): bool {
        $body = json_decode((string) $request->body(), true);
        $embeds = $body['embeds'] ?? [];

        if (empty($embeds)) {
            return false;
        }

        $embed = $embeds[0];

        return str_contains($embed['title'] ?? '', 'Version 2.1.0');
    });
});

it('marks versions as notified when new mod notification is sent', function (): void {
    // Create SPT version
    $sptVersion = SptVersion::factory()->create();

    // Create a mod that hasn't sent notification yet
    $mod = Mod::factory()
        ->for(User::factory()->create(), 'owner')
        ->create([
            'disabled' => false,
            'published_at' => now(),
            'discord_notification_sent' => false, // Not yet notified
        ]);

    // Create version
    $version = ModVersion::factory()
        ->for($mod)
        ->create([
            'disabled' => false,
            'published_at' => now(),
            'discord_notification_sent' => false,
        ]);
    $version->sptVersions()->sync($sptVersion);

    // Run the job
    $job = new SendDiscordNotifications;
    app()->call($job->handle(...));

    // Assert mod was notified (first time)
    $mod->refresh();
    expect($mod->discord_notification_sent)->toBeTrue();

    // Assert version was marked as notified to prevent duplicate notifications
    $version->refresh();
    expect($version->discord_notification_sent)->toBeTrue();
});

it('does not send version notification for disabled versions', function (): void {
    // Create SPT version
    $sptVersion = SptVersion::factory()->create();

    // Create a mod that has already sent notification
    $mod = Mod::factory()
        ->for(User::factory()->create(), 'owner')
        ->create([
            'disabled' => false,
            'published_at' => now(),
            'discord_notification_sent' => true,
        ]);

    // Create disabled version
    $version = ModVersion::factory()
        ->for($mod)
        ->create([
            'disabled' => true,
            'published_at' => now(),
            'discord_notification_sent' => false,
        ]);
    $version->sptVersions()->sync($sptVersion);

    // Run the job
    $job = new SendDiscordNotifications;
    app()->call($job->handle(...));

    // Assert version was not marked as notified
    $version->refresh();
    expect($version->discord_notification_sent)->toBeFalse();
});

it('does not send version notification for unpublished versions', function (): void {
    // Create SPT version
    $sptVersion = SptVersion::factory()->create();

    // Create a mod that has already sent notification
    $mod = Mod::factory()
        ->for(User::factory()->create(), 'owner')
        ->create([
            'disabled' => false,
            'published_at' => now(),
            'discord_notification_sent' => true,
        ]);

    // Create unpublished version
    $version = ModVersion::factory()
        ->for($mod)
        ->create([
            'disabled' => false,
            'published_at' => null,
            'discord_notification_sent' => false,
        ]);
    $version->sptVersions()->sync($sptVersion);

    // Run the job
    $job = new SendDiscordNotifications;
    app()->call($job->handle(...));

    // Assert version was not marked as notified
    $version->refresh();
    expect($version->discord_notification_sent)->toBeFalse();
});

it('does not duplicate spt versions in new mod notification', function (): void {
    // Create SPT versions
    $sptVersion1 = SptVersion::factory()->create(['version' => '3.10.0']);
    $sptVersion2 = SptVersion::factory()->create(['version' => '3.11.0']);

    // Create category
    $category = ModCategory::factory()->create();

    // Create a mod that should trigger notification
    $mod = Mod::factory()
        ->for(User::factory()->create(), 'owner')
        ->create([
            'category_id' => $category->id,
            'disabled' => false,
            'published_at' => now(),
            'discord_notification_sent' => false,
        ]);

    // Create multiple versions that share SPT versions
    $modVersion1 = ModVersion::factory()
        ->for($mod)
        ->create([
            'version' => '1.0.0',
            'disabled' => false,
            'published_at' => now(),
        ]);
    $modVersion1->sptVersions()->sync([$sptVersion1->id, $sptVersion2->id]);

    $modVersion2 = ModVersion::factory()
        ->for($mod)
        ->create([
            'version' => '1.1.0',
            'disabled' => false,
            'published_at' => now(),
        ]);
    $modVersion2->sptVersions()->sync([$sptVersion1->id, $sptVersion2->id]);

    // Capture HTTP requests
    Http::fake([
        'discord.com/*' => Http::response('', 204),
    ]);

    // Run the job
    $job = new SendDiscordNotifications;
    app()->call($job->handle(...));

    // Assert mod was marked as notified
    $mod->refresh();
    expect($mod->discord_notification_sent)->toBeTrue();

    // Verify HTTP request was made with unique SPT versions only
    Http::assertSent(function ($request): bool {
        $body = json_decode((string) $request->body(), true);
        $embeds = $body['embeds'] ?? [];

        if (empty($embeds)) {
            return false;
        }

        $fields = $embeds[0]['fields'] ?? [];
        $sptField = collect($fields)->firstWhere('name', 'Supported SPT Versions');

        if (! $sptField) {
            return false;
        }

        $versions = explode(', ', (string) $sptField['value']);

        // Check for duplicates
        return count($versions) === count(array_unique($versions));
    });
});

it('does not send version update notification when new mod is created', function (): void {
    // Create SPT version
    $sptVersion = SptVersion::factory()->create(['version' => '3.10.0']);

    // Create category
    $category = ModCategory::factory()->create();

    // Create a new mod that should trigger notification
    $mod = Mod::factory()
        ->for(User::factory()->create(), 'owner')
        ->create([
            'category_id' => $category->id,
            'disabled' => false,
            'published_at' => now(),
            'discord_notification_sent' => false,
        ]);

    // Create multiple versions for the new mod
    $version1 = ModVersion::factory()
        ->for($mod)
        ->create([
            'version' => '1.0.0',
            'disabled' => false,
            'published_at' => now(),
            'discord_notification_sent' => false,
        ]);
    $version1->sptVersions()->sync($sptVersion);

    $version2 = ModVersion::factory()
        ->for($mod)
        ->create([
            'version' => '1.1.0',
            'disabled' => false,
            'published_at' => now(),
            'discord_notification_sent' => false,
        ]);
    $version2->sptVersions()->sync($sptVersion);

    // Capture HTTP requests to verify only one notification is sent
    Http::fake([
        'discord.com/*' => Http::response('', 204),
    ]);

    // Run the job
    $job = new SendDiscordNotifications;
    app()->call($job->handle(...));

    // Assert mod was marked as notified
    $mod->refresh();
    expect($mod->discord_notification_sent)->toBeTrue();

    // Assert both versions were marked as notified
    $version1->refresh();
    $version2->refresh();
    expect($version1->discord_notification_sent)->toBeTrue()
        ->and($version2->discord_notification_sent)->toBeTrue();

    // Verify only ONE Discord notification was sent (for the new mod, not for version updates)
    Http::assertSentCount(1);

    // Verify it's a new mod notification, not a version update notification
    Http::assertSent(function ($request): bool {
        $body = json_decode((string) $request->body(), true);
        $content = $body['content'] ?? '';

        // Should say "new mod" not "mod has been updated"
        return str_contains($content, 'A new mod has been posted');
    });
});

it('does not duplicate spt versions in mod version update notification', function (): void {
    // Create SPT versions
    $sptVersion1 = SptVersion::factory()->create(['version' => '3.11.4']);
    $sptVersion2 = SptVersion::factory()->create(['version' => '4.0.0']);

    // Create a mod that has already sent notification
    $mod = Mod::factory()
        ->for(User::factory()->create(), 'owner')
        ->create([
            'disabled' => false,
            'published_at' => now(),
            'discord_notification_sent' => true,
        ]);

    // Create first version (already notified)
    $oldVersion = ModVersion::factory()
        ->for($mod)
        ->create([
            'version' => '1.0.0',
            'disabled' => false,
            'published_at' => now()->subDay(),
            'discord_notification_sent' => true,
        ]);
    $oldVersion->sptVersions()->sync($sptVersion1);

    // Create new version with both SPT versions
    $newVersion = ModVersion::factory()
        ->for($mod)
        ->create([
            'version' => '2.0.0',
            'disabled' => false,
            'published_at' => now(),
            'discord_notification_sent' => false,
        ]);

    // Sync both SPT versions (the unique() call in the job will handle any theoretical duplicates)
    $newVersion->sptVersions()->sync([$sptVersion1->id, $sptVersion2->id]);

    // Capture HTTP requests
    Http::fake([
        'discord.com/*' => Http::response('', 204),
    ]);

    // Run the job
    $job = new SendDiscordNotifications;
    app()->call($job->handle(...));

    // Assert new version was marked as notified
    $newVersion->refresh();
    expect($newVersion->discord_notification_sent)->toBeTrue();

    // Verify HTTP request was made with unique SPT versions only
    Http::assertSent(function ($request): bool {
        $body = json_decode((string) $request->body(), true);
        $embeds = $body['embeds'] ?? [];

        if (empty($embeds)) {
            return false;
        }

        // Look for the version update notification (not the new mod notification)
        $embed = $embeds[0];
        if (! str_contains($embed['title'] ?? '', 'Version 2.0.0')) {
            return false;
        }

        $fields = $embed['fields'] ?? [];
        $sptField = collect($fields)->firstWhere('name', 'Supported SPT Versions');

        if (! $sptField) {
            return false;
        }

        $versions = explode(', ', (string) $sptField['value']);

        // Check for duplicates - should only have 2 unique versions
        return count($versions) === count(array_unique($versions)) && count($versions) === 2;
    });
});

it('sends notification for lower semantic version uploaded after higher version', function (): void {
    // Create SPT version
    $sptVersion = SptVersion::factory()->create(['version' => '3.10.0']);

    // Create a mod that has already sent notification
    $mod = Mod::factory()
        ->for(User::factory()->create(), 'owner')
        ->create([
            'disabled' => false,
            'published_at' => now(),
            'discord_notification_sent' => true,
        ]);

    // Create version 1.1.0 first (already notified - this is the latest version)
    $higherVersion = ModVersion::factory()
        ->for($mod)
        ->create([
            'version' => '1.1.0',
            'version_major' => 1,
            'version_minor' => 1,
            'version_patch' => 0,
            'disabled' => false,
            'published_at' => now()->subHour(),
            'discord_notification_sent' => true,
        ]);
    $higherVersion->sptVersions()->sync($sptVersion);

    // Now upload version 1.0.9 (lower semantic version, needs notification)
    $lowerVersion = ModVersion::factory()
        ->for($mod)
        ->create([
            'version' => '1.0.9',
            'version_major' => 1,
            'version_minor' => 0,
            'version_patch' => 9,
            'disabled' => false,
            'published_at' => now(),
            'discord_notification_sent' => false,
        ]);
    $lowerVersion->sptVersions()->sync($sptVersion);

    // Capture HTTP requests
    Http::fake([
        'discord.com/*' => Http::response('', 204),
    ]);

    // Run the job
    $job = new SendDiscordNotifications;
    app()->call($job->handle(...));

    // Assert the lower version was marked as notified
    $lowerVersion->refresh();
    expect($lowerVersion->discord_notification_sent)->toBeTrue();

    // Verify the notification was sent with the CORRECT version (1.0.9, not 1.1.0)
    Http::assertSent(function ($request): bool {
        $body = json_decode((string) $request->body(), true);
        $embeds = $body['embeds'] ?? [];

        if (empty($embeds)) {
            return false;
        }

        $embed = $embeds[0];

        // The title should contain version 1.0.9, not 1.1.0
        return str_contains($embed['title'] ?? '', 'Version 1.0.9');
    });
});

describe('builds', function (): void {
    beforeEach(function (): void {
        SptVersion::factory()->create(['version' => '3.11.0']);
        SptVersion::factory()->create(['version' => '3.11.4']);
        SptVersion::factory()->create(['version' => '4.0.13']);
        SptVersion::factory()->create(['version' => '4.1.2']);

        $this->mod = Mod::factory()
            ->for(User::factory()->create(['name' => 'Tosox']), 'owner')
            ->create([
                'name' => 'Black Exfil Revision',
                'disabled' => false,
                'published_at' => now()->subDay(),
                'discord_notification_sent' => true,
            ]);
    });

    it('lists every build in the version Discord embed', function (): void {
        $version = ModVersion::factory()->for($this->mod)->create([
            'version' => '1.0.0',
            'spt_version_constraint' => '~4.0.0',
            'content_length' => 7590,
            'published_at' => now()->subMinute(),
            'discord_notification_sent' => false,
        ]);
        $second = ModVersionBuild::factory()->for($version, 'modVersion')->unannounced()->create([
            'spt_version_constraint' => '~4.1.0',
            'content_length' => 7710,
        ]);

        $job = new SendDiscordNotifications;
        app()->call($job->handle(...));

        Http::assertSentCount(1);
        $fields = collect(firstDiscordEmbed()['fields'] ?? [])->pluck('value', 'name');
        expect($fields->get('Builds'))->toBe("SPT 4.1.2 (7.53 KB)\nSPT 4.0.13 (7.41 KB)")
            ->and($fields->has('Download Size'))->toBeFalse()
            ->and($second->fresh()->discord_notification_sent)->toBeTrue();
    });

    it('posts a late build to Discord once', function (): void {
        $version = ModVersion::factory()->for($this->mod)->create([
            'version' => '1.0.0',
            'spt_version_constraint' => '~4.0.0',
            'published_at' => now()->subDay(),
            'discord_notification_sent' => true,
        ]);
        $build = ModVersionBuild::factory()->for($version, 'modVersion')->unannounced()->create([
            'spt_version_constraint' => '~3.11.0',
            'content_length' => 2990,
        ]);

        $job = new SendDiscordNotifications;
        app()->call($job->handle(...));
        app()->call($job->handle(...));

        Http::assertSentCount(1);
        $embed = firstDiscordEmbed();
        expect($embed['title'] ?? null)->toBe('Black Exfil Revision 1.0.0: now available for SPT 3.11.4')
            ->and(collect($embed['fields'] ?? [])->pluck('value', 'name')->all())->toBe([
                'SPT Version' => '3.11.0 – 3.11.4',
                'Download Size' => '2.92 KB',
                'Author' => 'Tosox',
            ])
            ->and($build->fresh()->discord_notification_sent)->toBeTrue();
    });

    it('leaves unreleased SPT versions out of the version Discord embed', function (): void {
        SptVersion::factory()->unpublished()->create(['version' => '5.0.0']);
        $version = ModVersion::factory()->for($this->mod)->create([
            'spt_version_constraint' => '>=4.1.0',
            'published_at' => now()->subMinute(),
            'discord_notification_sent' => false,
        ]);
        expect($version->sptVersions()->pluck('version')->all())->toContain('5.0.0');

        $job = new SendDiscordNotifications;
        app()->call($job->handle(...));

        Http::assertSentCount(1);
        expect(collect(firstDiscordEmbed()['fields'] ?? [])->pluck('value', 'name')->get('Supported SPT Versions'))->toBe('4.1.2');
    });

    it('leaves unreleased SPT versions out of the new mod Discord embed', function (): void {
        SptVersion::factory()->unpublished()->create(['version' => '5.0.0']);
        $version = ModVersion::factory()->for($this->mod)->create([
            'spt_version_constraint' => '>=4.1.0',
            'published_at' => now()->subMinute(),
        ]);
        expect($version->sptVersions()->pluck('version')->all())->toContain('5.0.0');
        $this->mod->update(['discord_notification_sent' => false]);

        $job = new SendDiscordNotifications;
        app()->call($job->handle(...));

        Http::assertSentCount(1);
        expect(collect(firstDiscordEmbed()['fields'] ?? [])->pluck('value', 'name')->get('Supported SPT Versions'))->toBe('4.1.2');
    });

    it('posts an early SPT 5.0 build on release day even when it existed when the version was posted', function (string $versionRange, string $addedRange): void {
        $spt50 = SptVersion::factory()->unpublished()->create(['version' => '5.0.0']);
        $version = ModVersion::factory()->for($this->mod)->create([
            'version' => '1.0.0',
            'spt_version_constraint' => $versionRange,
            'published_at' => now()->subMinute(),
            'discord_notification_sent' => false,
        ]);
        ModVersionBuild::factory()->for($version, 'modVersion')->unannounced()->create(['spt_version_constraint' => $addedRange]);
        $early = $version->builds()->where('spt_version_constraint', '~5.0.0')->sole();

        $job = new SendDiscordNotifications;
        app()->call($job->handle(...));

        Http::assertSentCount(1);
        expect($early->fresh()->discord_notification_sent)->toBeFalse();

        $spt50->update(['publish_date' => now()->subMinute()]);
        app()->call($job->handle(...));

        Http::assertSentCount(2);
        Http::assertSent(fn ($request): bool => (json_decode((string) $request->body(), true)['embeds'][0]['title'] ?? null)
            === 'Black Exfil Revision 1.0.0: now available for SPT 5.0.0');
        expect($early->fresh()->discord_notification_sent)->toBeTrue();
    })->with([
        'added after the version' => ['~4.1.0', '~5.0.0'],
        'the version first build' => ['~5.0.0', '~4.1.0'],
    ]);
});

it('does not send notification for future-published mods', function (): void {
    // Create SPT version
    $sptVersion = SptVersion::factory()->create();

    // Create a mod scheduled for future publication
    $mod = Mod::factory()
        ->for(User::factory()->create(), 'owner')
        ->create([
            'disabled' => false,
            'published_at' => now()->addDay(), // Future publication
            'discord_notification_sent' => false,
        ]);

    // Create a version with SPT support
    $modVersion = ModVersion::factory()
        ->for($mod)
        ->create([
            'disabled' => false,
            'published_at' => now()->addDay(),
        ]);
    $modVersion->sptVersions()->sync($sptVersion);

    // Run the job
    $job = new SendDiscordNotifications;
    app()->call($job->handle(...));

    // Assert mod was not marked as notified (scope filters it out)
    $mod->refresh();
    expect($mod->discord_notification_sent)->toBeFalse();
});

it('does not send notification for future-published mod versions', function (): void {
    // Create SPT version
    $sptVersion = SptVersion::factory()->create();

    // Create a mod that has already sent notification
    $mod = Mod::factory()
        ->for(User::factory()->create(), 'owner')
        ->create([
            'disabled' => false,
            'published_at' => now(),
            'discord_notification_sent' => true,
        ]);

    // Create future-published version
    $version = ModVersion::factory()
        ->for($mod)
        ->create([
            'disabled' => false,
            'published_at' => now()->addDay(), // Future publication
            'discord_notification_sent' => false,
        ]);
    $version->sptVersions()->sync($sptVersion);

    // Run the job
    $job = new SendDiscordNotifications;
    app()->call($job->handle(...));

    // Assert version was not marked as notified (scope filters it out)
    $version->refresh();
    expect($version->discord_notification_sent)->toBeFalse();
});

it('sends mod notifications to the mods webhook url', function (): void {
    // Create SPT version
    $sptVersion = SptVersion::factory()->create();

    // Create a mod that should trigger notification
    $mod = Mod::factory()
        ->for(User::factory()->create(), 'owner')
        ->create([
            'disabled' => false,
            'published_at' => now(),
            'discord_notification_sent' => false,
        ]);

    // Create a version with SPT support
    $modVersion = ModVersion::factory()
        ->for($mod)
        ->create([
            'disabled' => false,
            'published_at' => now(),
        ]);
    $modVersion->sptVersions()->sync($sptVersion);

    // Capture HTTP requests
    Http::fake([
        'discord.com/*' => Http::response('', 204),
    ]);

    // Run the job
    $job = new SendDiscordNotifications;
    app()->call($job->handle(...));

    // Verify notification was sent to the mods webhook URL
    Http::assertSent(fn ($request): bool => str_contains((string) $request->url(), 'test-mods'));
});

it('sends discord notification for newly published addons', function (): void {
    // Create SPT version for mod visibility
    $sptVersion = SptVersion::factory()->create();

    // Create supporting data
    $mod = Mod::factory()
        ->for(User::factory()->create(), 'owner')
        ->create([
            'disabled' => false,
            'published_at' => now(),
        ]);

    // Create a mod version with SPT support (required for mod visibility)
    $modVersion = ModVersion::factory()
        ->for($mod)
        ->create([
            'disabled' => false,
            'published_at' => now(),
        ]);
    $modVersion->sptVersions()->sync($sptVersion);

    // Create an addon that should trigger notification
    $addon = Addon::factory()
        ->for(User::factory()->create(), 'owner')
        ->for($mod, 'mod')
        ->create([
            'disabled' => false,
            'published_at' => now(),
            'discord_notification_sent' => false,
        ]);

    // Create a published version
    AddonVersion::factory()
        ->for($addon)
        ->create([
            'disabled' => false,
            'published_at' => now(),
        ]);

    // Run the job
    $job = new SendDiscordNotifications;
    app()->call($job->handle(...));

    // Assert addon was marked as notified
    $addon->refresh();
    expect($addon->discord_notification_sent)->toBeTrue();
});

it('does not send notification for unpublished addons', function (): void {
    // Create an unpublished addon
    $addon = Addon::factory()
        ->for(User::factory()->create(), 'owner')
        ->create([
            'disabled' => false,
            'published_at' => null,
            'discord_notification_sent' => false,
        ]);

    // Run the job
    $job = new SendDiscordNotifications;
    app()->call($job->handle(...));

    // Assert addon was not marked as notified
    $addon->refresh();
    expect($addon->discord_notification_sent)->toBeFalse();
});

it('does not send notification for future-published addons', function (): void {
    // Create a mod
    $mod = Mod::factory()
        ->for(User::factory()->create(), 'owner')
        ->create([
            'disabled' => false,
            'published_at' => now(),
        ]);

    // Create an addon scheduled for future publication
    $addon = Addon::factory()
        ->for(User::factory()->create(), 'owner')
        ->for($mod, 'mod')
        ->create([
            'disabled' => false,
            'published_at' => now()->addDay(), // Future publication
            'discord_notification_sent' => false,
        ]);

    // Refresh to ensure relationships are loaded
    $addon->refresh();

    // Create a version
    AddonVersion::factory()
        ->for($addon)
        ->create([
            'disabled' => false,
            'published_at' => now()->addDay(),
        ]);

    // Run the job
    $job = new SendDiscordNotifications;
    app()->call($job->handle(...));

    // Assert addon was not marked as notified (scope filters it out)
    $addon->refresh();
    expect($addon->discord_notification_sent)->toBeFalse();
});

it('sends discord notification for new addon versions', function (): void {
    // Create SPT version for mod visibility
    $sptVersion = SptVersion::factory()->create();

    // Create a mod
    $mod = Mod::factory()
        ->for(User::factory()->create(), 'owner')
        ->create([
            'disabled' => false,
            'published_at' => now(),
        ]);

    // Create a mod version with SPT support (required for mod visibility)
    $modVersion = ModVersion::factory()
        ->for($mod)
        ->create([
            'disabled' => false,
            'published_at' => now(),
        ]);
    $modVersion->sptVersions()->sync($sptVersion);

    // Create an addon that has already sent notification
    $addon = Addon::factory()
        ->for(User::factory()->create(), 'owner')
        ->for($mod, 'mod')
        ->create([
            'disabled' => false,
            'published_at' => now(),
            'discord_notification_sent' => true,
        ]);

    // Create old version (already notified)
    AddonVersion::factory()
        ->for($addon)
        ->create([
            'version' => '1.0.0',
            'disabled' => false,
            'published_at' => now()->subDay(),
            'discord_notification_sent' => true,
        ]);

    // Create new version that needs notification
    $newVersion = AddonVersion::factory()
        ->for($addon)
        ->create([
            'version' => '2.0.0',
            'disabled' => false,
            'published_at' => now(),
            'discord_notification_sent' => false,
        ]);

    // Capture HTTP requests
    Http::fake([
        'discord.com/*' => Http::response('', 204),
    ]);

    // Run the job
    $job = new SendDiscordNotifications;
    app()->call($job->handle(...));

    // Assert new version was marked as notified
    $newVersion->refresh();
    expect($newVersion->discord_notification_sent)->toBeTrue();
});

it('announces a held addon version only once it is released', function (): void {
    $mod = Mod::factory()->create(['published_at' => now()->subDay()]);
    ModVersion::factory()->for($mod)->create(['published_at' => now()->subDay()])
        ->sptVersions()->sync(SptVersion::factory()->create());

    $addon = Addon::factory()->for($mod, 'mod')->create(['published_at' => now()->subDay()]);
    AddonVersion::factory()->for($addon)->create(['published_at' => now()->subDay()]);
    $held = AddonVersion::factory()->for($addon)->held()->create([
        'published_at' => now()->subMinute(),
        'discord_notification_sent' => false,
    ]);

    app()->call((new SendDiscordNotifications)->handle(...));

    Http::assertNothingSent();
    expect($held->fresh()->discord_notification_sent)->toBeFalse();

    $held->updateQuietly(['held_at' => null]);
    app()->call((new SendDiscordNotifications)->handle(...));

    Http::assertSentCount(1);
    expect($held->fresh()->discord_notification_sent)->toBeTrue();
});

it('does not send notification for future-published addon versions', function (): void {
    // Create a mod
    $mod = Mod::factory()
        ->for(User::factory()->create(), 'owner')
        ->create([
            'disabled' => false,
            'published_at' => now(),
        ]);

    // Create an addon that has already sent notification
    $addon = Addon::factory()
        ->for(User::factory()->create(), 'owner')
        ->for($mod, 'mod')
        ->create([
            'disabled' => false,
            'published_at' => now(),
            'discord_notification_sent' => true,
        ]);

    // Create future-published version
    $version = AddonVersion::factory()
        ->for($addon)
        ->create([
            'disabled' => false,
            'published_at' => now()->addDay(), // Future publication
            'discord_notification_sent' => false,
        ]);

    // Run the job
    $job = new SendDiscordNotifications;
    app()->call($job->handle(...));

    // Assert version was not marked as notified (scope filters it out)
    $version->refresh();
    expect($version->discord_notification_sent)->toBeFalse();
});

it('does not send notification for unpublished addon versions', function (): void {
    // Create a mod
    $mod = Mod::factory()
        ->for(User::factory()->create(), 'owner')
        ->create([
            'disabled' => false,
            'published_at' => now(),
        ]);

    // Create an addon that has already sent notification
    $addon = Addon::factory()
        ->for(User::factory()->create(), 'owner')
        ->for($mod, 'mod')
        ->create([
            'disabled' => false,
            'published_at' => now(),
            'discord_notification_sent' => true,
        ]);

    // Create unpublished version
    $version = AddonVersion::factory()
        ->for($addon)
        ->create([
            'disabled' => false,
            'published_at' => null,
            'discord_notification_sent' => false,
        ]);

    // Run the job
    $job = new SendDiscordNotifications;
    app()->call($job->handle(...));

    // Assert version was not marked as notified
    $version->refresh();
    expect($version->discord_notification_sent)->toBeFalse();
});

it('marks all published addon versions as notified when new addon notification is sent', function (): void {
    // Create SPT version for mod visibility
    $sptVersion = SptVersion::factory()->create();

    // Create a mod
    $mod = Mod::factory()
        ->for(User::factory()->create(), 'owner')
        ->create([
            'disabled' => false,
            'published_at' => now(),
        ]);

    // Create a mod version with SPT support (required for mod visibility)
    $modVersion = ModVersion::factory()
        ->for($mod)
        ->create([
            'disabled' => false,
            'published_at' => now(),
        ]);
    $modVersion->sptVersions()->sync($sptVersion);

    // Create an addon that hasn't sent notification yet
    $addon = Addon::factory()
        ->for(User::factory()->create(), 'owner')
        ->for($mod, 'mod')
        ->create([
            'disabled' => false,
            'published_at' => now(),
            'discord_notification_sent' => false,
        ]);

    // Create multiple published versions
    $version1 = AddonVersion::factory()
        ->for($addon)
        ->create([
            'version' => '1.0.0',
            'disabled' => false,
            'published_at' => now(),
            'discord_notification_sent' => false,
        ]);

    $version2 = AddonVersion::factory()
        ->for($addon)
        ->create([
            'version' => '1.1.0',
            'disabled' => false,
            'published_at' => now(),
            'discord_notification_sent' => false,
        ]);

    // Create an unpublished version (should not be marked)
    $unpublishedVersion = AddonVersion::factory()
        ->for($addon)
        ->create([
            'version' => '2.0.0',
            'disabled' => false,
            'published_at' => null,
            'discord_notification_sent' => false,
        ]);

    // Create a future-published version (should not be marked)
    $futureVersion = AddonVersion::factory()
        ->for($addon)
        ->create([
            'version' => '3.0.0',
            'disabled' => false,
            'published_at' => now()->addDay(),
            'discord_notification_sent' => false,
        ]);

    // Run the job
    $job = new SendDiscordNotifications;
    app()->call($job->handle(...));

    // Assert addon was marked as notified
    $addon->refresh();
    expect($addon->discord_notification_sent)->toBeTrue();

    // Assert published versions were marked as notified
    $version1->refresh();
    $version2->refresh();
    expect($version1->discord_notification_sent)->toBeTrue()
        ->and($version2->discord_notification_sent)->toBeTrue();

    // Assert unpublished/future versions were NOT marked (scope filters them)
    $unpublishedVersion->refresh();
    $futureVersion->refresh();
    expect($unpublishedVersion->discord_notification_sent)->toBeFalse()
        ->and($futureVersion->discord_notification_sent)->toBeFalse();
});

it('sends addon notifications to the addons webhook url', function (): void {
    // Create SPT version for mod visibility
    $sptVersion = SptVersion::factory()->create();

    // Create a mod
    $mod = Mod::factory()
        ->for(User::factory()->create(), 'owner')
        ->create([
            'disabled' => false,
            'published_at' => now(),
        ]);

    // Create a mod version with SPT support
    $modVersion = ModVersion::factory()
        ->for($mod)
        ->create([
            'disabled' => false,
            'published_at' => now(),
        ]);
    $modVersion->sptVersions()->sync($sptVersion);

    // Create an addon that should trigger notification
    $addon = Addon::factory()
        ->for(User::factory()->create(), 'owner')
        ->for($mod, 'mod')
        ->create([
            'disabled' => false,
            'published_at' => now(),
            'discord_notification_sent' => false,
        ]);

    // Create a published version
    AddonVersion::factory()
        ->for($addon)
        ->create([
            'disabled' => false,
            'published_at' => now(),
        ]);

    // Capture HTTP requests
    Http::fake([
        'discord.com/*' => Http::response('', 204),
    ]);

    // Run the job
    $job = new SendDiscordNotifications;
    app()->call($job->handle(...));

    // Verify addon notification was sent to the addons webhook URL (not the mods URL)
    Http::assertSent(function ($request): bool {
        $body = json_decode((string) $request->body(), true);
        $content = $body['content'] ?? '';

        if (! str_contains($content, 'addon')) {
            return false;
        }

        return str_contains((string) $request->url(), 'test-addons');
    });
});

it('includes role mention in new mod notification when role id is configured', function (): void {
    // Set role ID
    config(['discord-alerts.mod_notifications_role_id' => '123456789']);

    // Create SPT version
    $sptVersion = SptVersion::factory()->create();

    // Create a mod that should trigger notification
    $mod = Mod::factory()
        ->for(User::factory()->create(), 'owner')
        ->create([
            'disabled' => false,
            'published_at' => now(),
            'discord_notification_sent' => false,
        ]);

    $modVersion = ModVersion::factory()
        ->for($mod)
        ->create([
            'disabled' => false,
            'published_at' => now(),
        ]);
    $modVersion->sptVersions()->sync($sptVersion);

    // Capture HTTP requests
    Http::fake([
        'discord.com/*' => Http::response('', 204),
    ]);

    // Run the job
    $job = new SendDiscordNotifications;
    app()->call($job->handle(...));

    // Verify role mention is included
    Http::assertSent(function ($request): bool {
        $body = json_decode((string) $request->body(), true);
        $content = $body['content'] ?? '';

        return str_contains($content, '<@&123456789>');
    });
});

it('includes role mention in new addon notification when role id is configured', function (): void {
    // Set addon role ID
    config(['discord-alerts.addon_notifications_role_id' => '987654321']);

    // Create SPT version for mod visibility
    $sptVersion = SptVersion::factory()->create();

    // Create a mod
    $mod = Mod::factory()
        ->for(User::factory()->create(), 'owner')
        ->create([
            'disabled' => false,
            'published_at' => now(),
        ]);

    $modVersion = ModVersion::factory()
        ->for($mod)
        ->create([
            'disabled' => false,
            'published_at' => now(),
        ]);
    $modVersion->sptVersions()->sync($sptVersion);

    // Create an addon that should trigger notification
    $addon = Addon::factory()
        ->for(User::factory()->create(), 'owner')
        ->for($mod, 'mod')
        ->create([
            'disabled' => false,
            'published_at' => now(),
            'discord_notification_sent' => false,
        ]);

    AddonVersion::factory()
        ->for($addon)
        ->create([
            'disabled' => false,
            'published_at' => now(),
        ]);

    // Capture HTTP requests
    Http::fake([
        'discord.com/*' => Http::response('', 204),
    ]);

    // Run the job
    $job = new SendDiscordNotifications;
    app()->call($job->handle(...));

    // Verify addon role mention is included (not the mod role)
    Http::assertSent(function ($request): bool {
        $body = json_decode((string) $request->body(), true);
        $content = $body['content'] ?? '';

        if (! str_contains($content, 'addon')) {
            return false;
        }

        return str_contains($content, '<@&987654321>');
    });
});

it('does not include role mention when role id is not configured', function (): void {
    // Ensure role IDs are empty
    config([
        'discord-alerts.mod_notifications_role_id' => '',
        'discord-alerts.addon_notifications_role_id' => '',
    ]);

    // Create SPT version
    $sptVersion = SptVersion::factory()->create();

    // Create a mod that should trigger notification
    $mod = Mod::factory()
        ->for(User::factory()->create(), 'owner')
        ->create([
            'disabled' => false,
            'published_at' => now(),
            'discord_notification_sent' => false,
        ]);

    $modVersion = ModVersion::factory()
        ->for($mod)
        ->create([
            'disabled' => false,
            'published_at' => now(),
        ]);
    $modVersion->sptVersions()->sync($sptVersion);

    // Capture HTTP requests
    Http::fake([
        'discord.com/*' => Http::response('', 204),
    ]);

    // Run the job
    $job = new SendDiscordNotifications;
    app()->call($job->handle(...));

    // Verify no role mention is included
    Http::assertSent(function ($request): bool {
        $body = json_decode((string) $request->body(), true);
        $content = $body['content'] ?? '';

        return ! str_contains($content, '<@&');
    });
});
