<?php

declare(strict_types=1);

use App\Enums\VerificationTrigger;
use App\Models\Addon;
use App\Models\AddonVersion;
use App\Models\Mod;
use App\Models\User;
use App\Models\VerificationResult;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function (): void {
    config()->set('honeypot.enabled', false);

    Http::fake([
        '*' => Http::response('', 200, [
            'content-type' => 'application/octet-stream',
            'content-disposition' => 'attachment; filename="addon.7z"',
            'content-length' => '1048576',
        ]),
    ]);
});

describe('publication date', function (): void {
    it('allows clearing the published_at date when editing an addon version', function (): void {
        $user = User::factory()->withMfa()->create();
        $mod = Mod::factory()->create();
        $addon = Addon::factory()->create([
            'mod_id' => $mod->id,
            'owner_id' => $user->id,
        ]);
        $addonVersion = AddonVersion::factory()->create([
            'addon_id' => $addon->id,
            'published_at' => now(),
        ]);

        $this->actingAs($user);

        Livewire::test('pages::addon-version.edit', ['addon' => $addon, 'addonVersion' => $addonVersion])
            ->assertNotSet('publishedAtDate', null)
            ->set('publishedAtDate', '')
            ->set('publishedAtTime', '')
            ->set('virusTotalLinks', [
                ['url' => 'https://www.virustotal.com/gui/file/abc123', 'label' => 'Test Scan'],
            ])
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect();

        $addonVersion->refresh();
        expect($addonVersion->published_at)->toBeNull();
    });
});

describe('download link', function (): void {
    beforeEach(function (): void {
        $this->user = User::factory()->withMfa()->create();
        $this->addon = Addon::factory()->create([
            'mod_id' => Mod::factory()->create()->id,
            'owner_id' => $this->user->id,
        ]);
        $this->addonVersion = AddonVersion::factory()->create([
            'addon_id' => $this->addon->id,
            'content_length' => 123,
            'published_at' => now()->subDay(),
        ]);

        Queue::fake();
        config()->set('verification.auto_enabled', true);
        $this->actingAs($this->user);
    });

    it('keeps the stored size when the link is unchanged', function (): void {
        Livewire::test('pages::addon-version.edit', ['addon' => $this->addon, 'addonVersion' => $this->addonVersion])
            ->call('save')
            ->assertHasNoErrors();

        Http::assertNothingSent();

        expect($this->addonVersion->refresh()->content_length)->toBe(123);
    });

    it('refuses a link over 500 characters without requesting it', function (): void {
        Livewire::test('pages::addon-version.edit', ['addon' => $this->addon, 'addonVersion' => $this->addonVersion])
            ->set('link', Str::padRight('https://example.com/', 498, 'a').'.7z')
            ->call('save')
            ->assertHasErrors(['link' => 'max']);

        Http::assertNothingSent();
    });

    it('says a held version goes public once it passes', function (): void {
        Livewire::test('pages::addon-version.edit', ['addon' => $this->addon, 'addonVersion' => $this->addonVersion])
            ->set('link', 'https://example.com/replacement.7z')
            ->set('virusTotalLinks', [['url' => 'https://www.virustotal.com/gui/file/'.str_repeat('a', 64), 'label' => '']])
            ->call('save')
            ->assertHasNoErrors()
            ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? '') === 'It goes public once it passes the file check.');

        expect($this->addonVersion->refresh())
            ->content_length->toBe(1048576)
            ->and($this->addonVersion->isHeld())->toBeTrue();
    });

    it("doesn't promise a release when only the description changed", function (): void {
        $this->addonVersion->updateQuietly(['held_at' => now()]);

        Livewire::test('pages::addon-version.edit', ['addon' => $this->addon, 'addonVersion' => $this->addonVersion])
            ->set('description', 'Fixed a typo in the changelog.')
            ->call('save')
            ->assertHasNoErrors()
            ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? '') === 'Addon version has been successfully updated.');
    });

    it('refuses a link to a scan that is still running', function (): void {
        Livewire::test('pages::addon-version.edit', ['addon' => $this->addon, 'addonVersion' => $this->addonVersion])
            ->set('virusTotalLinks.0.url', 'https://www.virustotal.com/gui/file-analysis/abc123')
            ->call('save')
            ->assertHasErrors(['virusTotalLinks.0.url']);
    });

    it('hides a live version when its VirusTotal scans change', function (): void {
        Livewire::test('pages::addon-version.edit', ['addon' => $this->addon, 'addonVersion' => $this->addonVersion])
            ->set('virusTotalLinks.0.url', 'https://www.virustotal.com/gui/file/'.str_repeat('a', 64))
            ->call('save')
            ->assertHasNoErrors()
            ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['text'] ?? '') === 'It goes public once it passes the file check.');

        expect($this->addonVersion->refresh()->isHeld())->toBeTrue()
            ->and(VerificationResult::query()->sole()->trigger)->toBe(VerificationTrigger::DetailsUpdated);
    });

    it('leaves a live version alone when only a label or query changes', function (): void {
        $scan = $this->addonVersion->virusTotalLinks()->sole()->url;

        Livewire::test('pages::addon-version.edit', ['addon' => $this->addon, 'addonVersion' => $this->addonVersion])
            ->set('virusTotalLinks.0.url', $scan.'?nocache=1')
            ->set('virusTotalLinks.0.label', 'Archive')
            ->call('save')
            ->assertHasNoErrors();

        expect($this->addonVersion->refresh()->isHeld())->toBeFalse()
            ->and($this->addonVersion->virusTotalLinks()->sole()->label)->toBe('Archive')
            ->and(VerificationResult::query()->count())->toBe(0);
    });

    describe('during a check', function (): void {
        beforeEach(function (): void {
            VerificationResult::factory()->forAddonVersion($this->addonVersion)->create(['trigger' => VerificationTrigger::Upload]);
        });

        it('refuses a new link or number', function (): void {
            $link = $this->addonVersion->link;
            $number = $this->addonVersion->version;

            Livewire::test('pages::addon-version.edit', ['addon' => $this->addon, 'addonVersion' => $this->addonVersion])
                ->assertSee('Being checked, try again in a moment.')
                ->set('link', 'https://example.com/replacement.7z')
                ->set('version', '99.0.0')
                ->call('save')
                ->assertHasErrors([
                    'link' => 'Being checked, try again in a moment.',
                    'version' => 'Being checked, try again in a moment.',
                ])
                ->assertNoRedirect();

            expect($this->addonVersion->refresh())
                ->link->toBe($link)
                ->version->toBe($number);
        });

        it('refuses new VirusTotal links', function (): void {
            $scan = $this->addonVersion->virusTotalLinks()->sole()->url;

            Livewire::test('pages::addon-version.edit', ['addon' => $this->addon, 'addonVersion' => $this->addonVersion])
                ->set('virusTotalLinks.0.url', 'https://www.virustotal.com/gui/file/'.str_repeat('a', 64))
                ->call('save')
                ->assertHasErrors(['virusTotalLinks' => 'Being checked, try again in a moment.'])
                ->assertNoRedirect();

            expect($this->addonVersion->virusTotalLinks()->pluck('url')->all())->toBe([$scan]);
        });

        it('saves a new description', function (): void {
            Livewire::test('pages::addon-version.edit', ['addon' => $this->addon, 'addonVersion' => $this->addonVersion])
                ->set('description', 'Fixed a typo in the changelog.')
                ->call('save')
                ->assertHasNoErrors();

            expect($this->addonVersion->refresh()->description)->toBe('Fixed a typo in the changelog.');
        });
    });
});
