<?php

declare(strict_types=1);

use App\Enums\NotificationColorRole;
use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\SptVersion;
use App\Models\User;
use App\Notifications\ModVersionReleasedNotification;
use Illuminate\Support\Str;

/**
 * @param  list<string>  $sptVersions
 */
function releasedNotification(?string $sptVersion = 'SPT 3.11.4', array $sptVersions = [], bool $isBuild = false): ModVersionReleasedNotification
{
    return new ModVersionReleasedNotification(
        modId: 42,
        modName: 'SAIN',
        modUrl: 'https://forge.test/mod/42/sain',
        version: '4.1.0',
        sptVersion: $sptVersion,
        sptVersions: $sptVersions,
        isBuild: $isBuild,
    );
}

describe('Channel Selection', function (): void {
    it('sends via the database channel only, whatever the mod update preference', function (): void {
        $enabled = User::factory()->create(['email_mod_update_notifications_enabled' => true]);
        $disabled = User::factory()->create(['email_mod_update_notifications_enabled' => false]);

        expect(releasedNotification()->via($enabled))->toBe(['database'])
            ->and(releasedNotification()->via($disabled))->toBe(['database']);
    });
});

describe('Release Shape', function (): void {
    it('exposes the release as a plain array for the digest to collect', function (): void {
        expect(releasedNotification(sptVersions: ['SPT 3.11.4'])->release())->toBe([
            'mod_id' => 42,
            'mod_name' => 'SAIN',
            'mod_url' => 'https://forge.test/mod/42/sain',
            'version' => '4.1.0',
            'spt_version' => 'SPT 3.11.4',
            'spt_versions' => ['SPT 3.11.4'],
            'is_build' => false,
        ]);
    });

    it('fills a version release from its visible builds and a build release from the build', function (): void {
        SptVersion::factory()->create(['version' => '3.11.4']);
        SptVersion::factory()->create(['version' => '4.1.2']);
        $mod = Mod::factory()->create();
        $version = ModVersion::factory()->recycle($mod)->create(['version' => '1.0.0', 'spt_version_constraint' => '~3.11.0']);
        $build = ModVersionBuild::factory()->for($version, 'modVersion')->create(['spt_version_constraint' => '~4.1.0']);
        ModVersionBuild::factory()->for($version, 'modVersion')->disabled()->create(['spt_version_constraint' => '~4.0.0']);
        $version->load(['latestSptVersion', 'visibleBuilds.latestSptVersion']);

        expect(ModVersionReleasedNotification::forVersion($mod, $version)->release())
            ->spt_version->toBe('SPT 4.1.2')
            ->spt_versions->toBe(['SPT 4.1.2', 'SPT 3.11.4'])
            ->is_build->toBeFalse()
            ->and(ModVersionReleasedNotification::forBuild($mod, $version, $build)->release())
            ->spt_version->toBe('SPT 4.1.2')
            ->is_build->toBeTrue();
    });

    it('still sends a notification queued before builds existed', function (): void {
        $notification = (new ReflectionClass(ModVersionReleasedNotification::class))->newInstanceWithoutConstructor();
        $notification->modId = 42;
        $notification->modName = 'SAIN';
        $notification->modUrl = 'https://forge.test/mod/42/sain';
        $notification->version = '4.1.0';
        $notification->sptVersion = 'SPT 3.11.4';

        $user = User::factory()->create();
        $user->notifyNow($notification);
        $presentation = ModVersionReleasedNotification::presentDatabaseNotification($user->notifications()->sole());

        expect($notification->release())->toBe([
            'mod_id' => 42,
            'mod_name' => 'SAIN',
            'mod_url' => 'https://forge.test/mod/42/sain',
            'version' => '4.1.0',
            'spt_version' => 'SPT 3.11.4',
            'spt_versions' => [],
            'is_build' => false,
        ])
            ->and(collect($presentation->headline)->pluck('text')->implode(''))->toBe('SAIN released v4.1.0')
            ->and($presentation->summary)->toBe('new version for SPT 3.11.4');
    });
});

describe('Presentation', function (): void {
    it('presents the release with the mod, version and SPT version', function (): void {
        $user = User::factory()->create();
        $user->notify(releasedNotification());
        $record = $user->notifications()->sole();

        $presentation = ModVersionReleasedNotification::presentDatabaseNotification($record);

        expect($presentation->iconName)->toBe('bell-alert')
            ->and($presentation->iconColorRole)->toBe(NotificationColorRole::Blue)
            ->and(collect($presentation->headline)->pluck('text')->implode(''))->toBe('SAIN released v4.1.0')
            ->and($presentation->summary)->toBe('new version for SPT 3.11.4')
            ->and($presentation->url)->toBe('https://forge.test/mod/42/sain');
    });

    it('falls back when the SPT version is unknown', function (): void {
        $user = User::factory()->create();
        $user->notify(releasedNotification(null));

        $presentation = ModVersionReleasedNotification::presentDatabaseNotification($user->notifications()->sole());

        expect($presentation->summary)->toBe('new version');
    });

    it('names every build of a version with several', function (): void {
        $user = User::factory()->create();
        $user->notify(releasedNotification('SPT 4.1.2', ['SPT 4.1.2', 'SPT 4.0.13']));

        $presentation = ModVersionReleasedNotification::presentDatabaseNotification($user->notifications()->sole());

        expect($presentation->summary)->toBe('new version for SPT 4.1.2, SPT 4.0.13');
    });

    it('presents a late build as now available for its SPT version', function (): void {
        $user = User::factory()->create();
        $user->notify(releasedNotification('SPT 3.11.4', isBuild: true));

        $presentation = ModVersionReleasedNotification::presentDatabaseNotification($user->notifications()->sole());

        expect(collect($presentation->headline)->pluck('text')->implode(''))->toBe('SAIN 4.1.0 is now available for SPT 3.11.4')
            ->and($presentation->summary)->toBe('now available for SPT 3.11.4')
            ->and($presentation->url)->toBe('https://forge.test/mod/42/sain');
    });

    it('still presents a payload stored before builds existed', function (): void {
        $user = User::factory()->create();
        $record = $user->notifications()->create([
            'id' => (string) Str::uuid(),
            'type' => ModVersionReleasedNotification::class,
            'data' => [
                'mod_id' => 42,
                'mod_name' => 'SAIN',
                'mod_url' => 'https://forge.test/mod/42/sain',
                'version' => '4.1.0',
                'spt_version' => 'SPT 3.11.4',
            ],
        ]);

        $presentation = ModVersionReleasedNotification::presentDatabaseNotification($record);

        expect(collect($presentation->headline)->pluck('text')->implode(''))->toBe('SAIN released v4.1.0')
            ->and($presentation->summary)->toBe('new version for SPT 3.11.4');
    });
});
