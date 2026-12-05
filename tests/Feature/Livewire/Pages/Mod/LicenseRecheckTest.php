<?php

declare(strict_types=1);

use App\Enums\CollaboratorPermission;
use App\Enums\TrackingEventType;
use App\Models\License;
use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\SptVersion;
use App\Models\TrackingEvent;
use App\Models\User;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

const LICENSE_RECHECK_BUTTON = 'data-test="verify-license-button"';
const LICENSE_RECHECK_WARNING = 'This mod was unpublished because its LICENSE.md could not be verified. Make sure every linked repository has a non-empty LICENSE.md at its root on the main or master branch, then press Verify license & republish.';
const PLAIN_UNPUBLISHED_WARNING = 'This mod is unpublished. Users will be unable to view this mod until it is published.';

beforeEach(function (): void {
    $this->withoutDefer();

    $this->customLicense = License::query()->firstOrCreate(['name' => License::CUSTOM_NAME], ['link' => '']);
    // MFA, because uploading a version needs it and the Create Version cases must hinge on versions alone.
    $this->owner = User::factory()->withMfa()->create();
    SptVersion::factory()->create(['version' => '1.0.0']);
});

/**
 * An unpublished mod owned by the test's owner, with one GitHub source link and, unless told otherwise, one valid
 * published version, so "unpublished" is its only visibility warning.
 *
 * @param  array<string, mixed>  $attributes
 */
function flaggedMod(array $attributes = [], bool $withVersion = true): Mod
{
    $mod = Mod::factory()->create([
        'owner_id' => test()->owner->id,
        'license_id' => test()->customLicense->id,
        'published_at' => null,
        'license_unpublished_at' => now()->subDay(),
        'disabled' => false,
        ...$attributes,
    ]);

    $mod->sourceCodeLinks()->delete();
    $mod->sourceCodeLinks()->create(['url' => 'https://github.com/owner/repo', 'label' => '']);

    if ($withVersion) {
        ModVersion::factory()->recycle($mod)->create([
            'spt_version_constraint' => '1.0.0',
            'published_at' => now()->subDay(),
            'disabled' => false,
        ]);
    }

    return $mod->refresh();
}

function showPageAs(User $user, Mod $mod): TestResponse
{
    return test()->actingAs($user)->get(route('mod.show', ['modId' => $mod->id, 'slug' => $mod->slug]));
}

function recheckFromPage(User $user, Mod $mod): Testable
{
    return Livewire::actingAs($user)
        ->test('pages::mod.show', ['modId' => $mod->id, 'slug' => $mod->slug])
        ->call('verifyLicenseAndRepublish');
}

describe('the warning', function (): void {
    it('tells the owner why and offers the button', function (): void {
        showPageAs($this->owner, flaggedMod())
            ->assertOk()
            ->assertSee(LICENSE_RECHECK_WARNING)
            ->assertSee(LICENSE_RECHECK_BUTTON, false)
            ->assertDontSee(PLAIN_UNPUBLISHED_WARNING);
    });

    it('keeps the plain warning and no button on a draft that was never flagged', function (): void {
        showPageAs($this->owner, flaggedMod(['license_unpublished_at' => null]))
            ->assertSee(PLAIN_UNPUBLISHED_WARNING)
            ->assertDontSee(LICENSE_RECHECK_BUTTON, false);
    });

    it('keeps the plain warning on a flagged mod whose license is no longer custom', function (): void {
        $mod = flaggedMod(['license_id' => License::factory()->create(['name' => 'MIT'])->id]);

        showPageAs($this->owner, $mod)
            ->assertSee(PLAIN_UNPUBLISHED_WARNING)
            ->assertDontSee(LICENSE_RECHECK_BUTTON, false);
    });

    it('shows staff the message but not the button', function (): void {
        showPageAs(User::factory()->moderator()->create(), flaggedMod())
            ->assertSee(LICENSE_RECHECK_WARNING)
            ->assertDontSee(LICENSE_RECHECK_BUTTON, false);
    });
});

describe('pressing the button', function (): void {
    it('republishes when the licence file is there', function (): void {
        // A closure per request: the service reads the streamed body, and a shared response would be spent after one.
        Http::fake(['raw.githubusercontent.com/*' => fn (): PromiseInterface => Http::response('MIT License', 200)]);
        $mod = flaggedMod();

        recheckFromPage($this->owner, $mod)->assertDispatched('mod-updated.'.$mod->id);

        $mod->refresh();
        expect($mod->published_at)->not->toBeNull()
            ->and($mod->license_unpublished_at)->toBeNull()
            ->and(TrackingEvent::query()
                ->where('event_name', TrackingEventType::MOD_PUBLISH->value)
                ->where('visitable_id', $mod->id)
                ->where('is_moderation_action', false)
                ->exists())->toBeTrue();
    });

    it('stays unpublished and toasts the failure when the file is missing', function (): void {
        Http::fake(['raw.githubusercontent.com/*' => Http::response('', 404)]);
        $mod = flaggedMod();

        recheckFromPage($this->owner, $mod)->assertDispatched(
            'toast-show',
            fn (string $event, array $params): bool => ($params['slots']['heading'] ?? null) === 'License not verified',
        );

        expect($mod->fresh()->published_at)->toBeNull()
            ->and($mod->fresh()->license_unpublished_at)->not->toBeNull();
    });

    it('makes no request once the attempt limit is spent', function (): void {
        Http::fake();
        RateLimiter::increment('custom-license:'.$this->owner->id, 3600, config()->integer('custom-license.max_attempts'));
        $mod = flaggedMod();

        recheckFromPage($this->owner, $mod);

        Http::assertNothingSent();
        expect($mod->fresh()->published_at)->toBeNull();
    });

    it('does nothing for a mod that is not awaiting a recheck', function (): void {
        Http::fake();
        $mod = flaggedMod(['license_unpublished_at' => null]);

        recheckFromPage($this->owner, $mod);

        Http::assertNothingSent();
        expect($mod->fresh()->published_at)->toBeNull();
    });

    it('forbids staff from pressing it', function (): void {
        Http::fake();
        $mod = flaggedMod();

        recheckFromPage(User::factory()->moderator()->create(), $mod)->assertForbidden();

        Http::assertNothingSent();
        expect($mod->fresh()->published_at)->toBeNull();
    });
});

describe('the Create Version button', function (): void {
    // "Create Mod Version" in the page header doesn't contain "Create Version", so the text is unambiguous.
    it('shows only on a mod without versions', function (): void {
        showPageAs($this->owner, flaggedMod(['license_unpublished_at' => null]))
            ->assertSee(PLAIN_UNPUBLISHED_WARNING)
            ->assertDontSee('Create Version');

        showPageAs($this->owner, flaggedMod(['license_unpublished_at' => null], withVersion: false))
            ->assertSee('Create Version');
    });

    it('shows next to the license button on a flagged mod without versions', function (): void {
        showPageAs($this->owner, flaggedMod(withVersion: false))
            ->assertSee('Create Version')
            ->assertSee(LICENSE_RECHECK_BUTTON, false);
    });

    it('hides from a collaborator who cannot upload versions', function (): void {
        $mod = flaggedMod(['license_unpublished_at' => null], withVersion: false);
        $collaborator = User::factory()->withMfa()->create();
        $mod->addCollaborator($collaborator, [CollaboratorPermission::EditDetails]);

        showPageAs($collaborator, $mod)
            ->assertSee(PLAIN_UNPUBLISHED_WARNING)
            ->assertDontSee('Create Version');
    });
});
