<?php

declare(strict_types=1);

use App\Enums\VerificationStatus;
use App\Enums\VerificationTrigger;
use App\Jobs\RunVerificationJob;
use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\User;
use App\Models\VerificationResult;
use App\Models\VirusTotalLink;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    config()->set('verification.auto_enabled', false);

    $this->mod = Mod::factory()->for(User::factory(), 'owner')->create();
});

describe('legacy columns as a single-build facade', function (): void {
    it('creates the first build from the version columns', function (): void {
        $this->freezeSecond();

        $version = ModVersion::factory()->for($this->mod)->create([
            'link' => 'https://example.com/mod.7z',
            'content_length' => 4096,
            'etag' => '"abc"',
            'last_modified_header' => 'Tue, 01 Dec 2026 10:00:00 GMT',
            'spt_version_constraint' => '~4.0.0',
            'downloads' => 42,
            'created_at' => now()->subWeek(),
        ]);

        expect($version->builds()->sole())
            ->link->toBe('https://example.com/mod.7z')
            ->content_length->toBe(4096)
            ->etag->toBe('"abc"')
            ->last_modified_header->toBe('Tue, 01 Dec 2026 10:00:00 GMT')
            ->spt_version_constraint->toBe('~4.0.0')
            ->downloads->toBe(42)
            ->disabled->toBeFalse()
            ->created_at->toEqual(now()->subWeek());
    });

    it('moves a link edit on a single-build version to the build and re-verifies it', function (): void {
        $version = ModVersion::factory()->for($this->mod)->create(['spt_version_constraint' => '~4.0.0']);
        $build = $version->builds()->sole();
        $build->updateQuietly(['verification_status' => VerificationStatus::Passed, 'last_verified_at' => now()]);

        config()->set('verification.auto_enabled', true);
        Queue::fake();

        $version->update(['link' => 'https://example.com/mod-v2.7z']);

        expect($build->refresh())
            ->link->toBe('https://example.com/mod-v2.7z')
            ->verification_status->toBeNull()
            ->and($version->refresh())
            ->link->toBe('https://example.com/mod-v2.7z')
            ->verification_status->toBeNull();

        expect(VerificationResult::query()->sole())
            ->mod_version_build_id->toBe($build->id)
            ->trigger->toBe(VerificationTrigger::LinkUpdated);

        Queue::assertPushed(RunVerificationJob::class, 1);
    });

    it('does not copy legacy column edits onto a version with two builds', function (): void {
        $version = ModVersion::factory()->for($this->mod)->create([
            'spt_version_constraint' => '~3.11.0',
            'link' => 'https://example.com/spt3.7z',
        ]);
        $second = ModVersionBuild::factory()->for($version, 'modVersion')->create([
            'spt_version_constraint' => '~4.0.0',
            'link' => 'https://example.com/spt4.7z',
        ]);

        config()->set('verification.auto_enabled', true);
        Queue::fake();

        $version->update(['link' => 'https://example.com/elsewhere.7z']);

        expect($version->builds()->pluck('link')->all())->toBe(['https://example.com/spt3.7z', $second->link])
            ->and($version->refresh()->link)->toBe('https://example.com/spt3.7z');

        Queue::assertNotPushed(RunVerificationJob::class);
    });
});

it('deletes its builds VirusTotal links with the version', function (): void {
    $version = ModVersion::factory()->for($this->mod)->create();
    $second = ModVersionBuild::factory()->for($version, 'modVersion')->create();
    $second->virusTotalLinks()->create(['url' => 'https://www.virustotal.com/gui/file/abc', 'label' => '']);

    expect(VirusTotalLink::query()->where('linkable_type', ModVersionBuild::class)->count())->toBe(2);

    $version->delete();

    expect(VirusTotalLink::query()->where('linkable_type', ModVersionBuild::class)->exists())->toBeFalse()
        ->and(ModVersionBuild::query()->where('mod_version_id', $version->id)->exists())->toBeFalse();
});
