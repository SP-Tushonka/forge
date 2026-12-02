<?php

declare(strict_types=1);

use App\Models\Addon;
use App\Models\AddonEndorsement;
use App\Models\Mod;
use App\Models\ModEndorsement;
use App\Models\ModVersion;
use App\Models\SptVersion;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->withoutDefer();

    SptVersion::query()->firstOrCreate(['version' => '1.0.0'], SptVersion::factory()->make(['version' => '1.0.0'])->toArray());

    $this->mod = Mod::factory()->create(['published_at' => now()->subHour()]);
    ModVersion::factory()->recycle($this->mod)->create(['spt_version_constraint' => '1.0.0']);

    // Verified, old enough to endorse, and not the author.
    $this->endorser = User::factory()->create(['created_at' => now()->subDays(30)]);
});

/**
 * The text slot of the first toast the component dispatched.
 */
$toastText = fn (array $params): string => (string) ($params['slots']['text'] ?? '');

describe('EndorseButton mod toggling', function (): void {
    it('endorses the mod and moves the counter up by one', function (): void {
        Livewire::actingAs($this->endorser)
            ->test('endorse-button', ['kind' => 'mod', 'endorsableId' => $this->mod->id])
            ->call('toggle')
            ->assertSuccessful();

        expect($this->mod->fresh()->endorsements_count)->toBe(1)
            ->and(ModEndorsement::query()->active()->where('user_id', $this->endorser->id)->where('mod_id', $this->mod->id)->exists())->toBeTrue();
    });

    it('dispatches the change for the mod', function (): void {
        Livewire::actingAs($this->endorser)
            ->test('endorse-button', ['kind' => 'mod', 'endorsableId' => $this->mod->id])
            ->call('toggle')
            ->assertDispatched('endorsement-changed', kind: 'mod', id: $this->mod->id);
    });

    it('withdraws the endorsement and moves the counter back down', function (): void {
        $component = Livewire::actingAs($this->endorser)
            ->test('endorse-button', ['kind' => 'mod', 'endorsableId' => $this->mod->id]);

        $component->call('toggle');
        $component->call('toggle');

        expect($this->mod->fresh()->endorsements_count)->toBe(0);

        $row = ModEndorsement::query()->where('user_id', $this->endorser->id)->where('mod_id', $this->mod->id)->sole();
        expect($row->revoked_at)->not->toBeNull();
    });

    it('flips the rendered state between Endorse and Endorsed', function (): void {
        $component = Livewire::actingAs($this->endorser)
            ->test('endorse-button', ['kind' => 'mod', 'endorsableId' => $this->mod->id]);

        expect($component->instance()->isEndorsed)->toBeFalse();
        $component->assertSee('Endorse');

        $component->call('toggle');

        expect($component->instance()->isEndorsed)->toBeTrue();
        $component->assertSee('Endorsed');
    });

    it('keeps the original endorsed_at anchor across a withdraw and re-endorse', function (): void {
        $component = Livewire::actingAs($this->endorser)
            ->test('endorse-button', ['kind' => 'mod', 'endorsableId' => $this->mod->id]);

        $component->call('toggle');

        $anchor = ModEndorsement::query()
            ->where('user_id', $this->endorser->id)
            ->where('mod_id', $this->mod->id)
            ->sole()
            ->endorsed_at;

        $this->travel(10)->days();

        $component->call('toggle');
        $component->call('toggle');

        $row = ModEndorsement::query()
            ->where('user_id', $this->endorser->id)
            ->where('mod_id', $this->mod->id)
            ->sole();

        expect($row->endorsed_at->equalTo($anchor))->toBeTrue()
            ->and($row->revoked_at)->toBeNull()
            ->and($this->mod->fresh()->endorsements_count)->toBe(1);
    });
});

describe('EndorseButton mod eligibility', function () use ($toastText): void {
    it('refuses the mod owner and explains why', function () use ($toastText): void {
        $this->mod->update(['owner_id' => $this->endorser->id]);

        Livewire::actingAs($this->endorser)
            ->test('endorse-button', ['kind' => 'mod', 'endorsableId' => $this->mod->id])
            ->call('toggle')
            ->assertDispatched('toast-show', fn (string $event, array $params): bool => str_contains($toastText($params), 'You cannot endorse your own mod.'));

        expect(ModEndorsement::query()->count())->toBe(0)
            ->and($this->mod->fresh()->endorsements_count)->toBe(0);
    });

    it('refuses a user with an unverified email address and explains why', function () use ($toastText): void {
        $unverified = User::factory()->unverified()->create(['created_at' => now()->subDays(30)]);

        Livewire::actingAs($unverified)
            ->test('endorse-button', ['kind' => 'mod', 'endorsableId' => $this->mod->id])
            ->call('toggle')
            ->assertDispatched('toast-show', fn (string $event, array $params): bool => str_contains($toastText($params), 'verify your email address'));

        expect(ModEndorsement::query()->count())->toBe(0)
            ->and($this->mod->fresh()->endorsements_count)->toBe(0);
    });

    it('refuses an account younger than seven days and explains why', function () use ($toastText): void {
        $fresh = User::factory()->create(['created_at' => now()->subDays(6)]);

        Livewire::actingAs($fresh)
            ->test('endorse-button', ['kind' => 'mod', 'endorsableId' => $this->mod->id])
            ->call('toggle')
            ->assertDispatched('toast-show', fn (string $event, array $params): bool => str_contains($toastText($params), 'at least 7 days old'));

        expect(ModEndorsement::query()->count())->toBe(0)
            ->and($this->mod->fresh()->endorsements_count)->toBe(0);
    });

    it('renders a disabled control with the reason instead of a working button', function (): void {
        $fresh = User::factory()->create(['created_at' => now()->subDays(6)]);

        $component = Livewire::actingAs($fresh)
            ->test('endorse-button', ['kind' => 'mod', 'endorsableId' => $this->mod->id]);

        expect($component->instance()->denialReason)->toContain('at least 7 days old');
        $component->assertDontSee('data-test="mod-endorse-button"', escape: false);
    });

    it('does not let a guest toggle anything', function (): void {
        Livewire::test('endorse-button', ['kind' => 'mod', 'endorsableId' => $this->mod->id])
            ->call('toggle')
            ->assertSuccessful();

        expect(ModEndorsement::query()->count())->toBe(0)
            ->and($this->mod->fresh()->endorsements_count)->toBe(0);
    });

    it('offers a guest a login prompt rather than a toggle', function (): void {
        Livewire::test('endorse-button', ['kind' => 'mod', 'endorsableId' => $this->mod->id])
            ->assertSee(route('login'), escape: false)
            ->assertDontSee('data-test="mod-endorse-button"', escape: false);
    });
});

describe('EndorseButton mod rate limiting', function () use ($toastText): void {
    it('refuses further toggles once the configured attempts are spent', function () use ($toastText): void {
        config()->set('endorsements.rate_limiting.max_attempts', 1);

        $component = Livewire::actingAs($this->endorser)
            ->test('endorse-button', ['kind' => 'mod', 'endorsableId' => $this->mod->id]);

        $component->call('toggle');

        expect($this->mod->fresh()->endorsements_count)->toBe(1);

        $component->call('toggle')
            ->assertDispatched('toast-show', fn (string $event, array $params): bool => str_contains($toastText($params), 'endorsing too quickly'));

        // The withdraw never happened.
        expect($this->mod->fresh()->endorsements_count)->toBe(1)
            ->and(ModEndorsement::query()->active()->count())->toBe(1);
    });
});

describe('EndorseButton mod authorization', function (): void {
    it('forbids a guest mounting against a disabled mod', function (): void {
        $this->mod->update(['disabled' => true]);

        Livewire::test('endorse-button', ['kind' => 'mod', 'endorsableId' => $this->mod->id])
            ->assertForbidden();
    });

    // Guards the hydrate hook: a snapshot minted while the mod was visible must stop being served the
    // moment the mod is taken down.
    it('refuses a snapshot minted before the mod was disabled', function (): void {
        $component = Livewire::actingAs($this->endorser)
            ->test('endorse-button', ['kind' => 'mod', 'endorsableId' => $this->mod->id])
            ->assertSuccessful();

        $this->mod->update(['disabled' => true]);

        $component->call('toggle')->assertForbidden();

        expect(ModEndorsement::query()->count())->toBe(0)
            ->and($this->mod->fresh()->endorsements_count)->toBe(0);
    });
});

describe('EndorseButton addon', function () use ($toastText): void {
    beforeEach(function (): void {
        $this->addon = Addon::factory()->for($this->mod)->published()->withVersions(1)->create();
    });

    it('offers a guest a login prompt with the addon tooltip', function (): void {
        Livewire::test('endorse-button', ['kind' => 'addon', 'endorsableId' => $this->addon->id])
            ->assertSee('Log in to endorse this addon.')
            ->assertDontSee('data-test="addon-endorse-button"', escape: false);
    });

    it('renders a disabled control for the addon owner explaining why', function (): void {
        $this->addon->update(['owner_id' => $this->endorser->id]);

        $component = Livewire::actingAs($this->endorser)
            ->test('endorse-button', ['kind' => 'addon', 'endorsableId' => $this->addon->id]);

        expect($component->instance()->denialReason)->toBe('You cannot endorse your own addon.');
        $component->assertDontSee('data-test="addon-endorse-button"', escape: false);
    });

    it('endorses and withdraws, dispatching the change each time', function (): void {
        $component = Livewire::actingAs($this->endorser)
            ->test('endorse-button', ['kind' => 'addon', 'endorsableId' => $this->addon->id])
            ->assertSeeHtml('data-test="addon-endorse-button"')
            ->call('toggle')
            ->assertDispatched('endorsement-changed', kind: 'addon', id: $this->addon->id, endorsed: true);

        expect($this->addon->fresh()->endorsements_count)->toBe(1)
            ->and(AddonEndorsement::query()->active()->where('user_id', $this->endorser->id)->where('addon_id', $this->addon->id)->exists())->toBeTrue();

        $component->call('toggle')
            ->assertDispatched('endorsement-changed', kind: 'addon', id: $this->addon->id, endorsed: false);

        expect($this->addon->fresh()->endorsements_count)->toBe(0)
            ->and(AddonEndorsement::query()->where('addon_id', $this->addon->id)->sole()->revoked_at)->not->toBeNull();
    });

    it('uses the addon copy in the toast', function () use ($toastText): void {
        Livewire::actingAs($this->endorser)
            ->test('endorse-button', ['kind' => 'addon', 'endorsableId' => $this->addon->id])
            ->call('toggle')
            ->assertDispatched('toast-show', fn (string $event, array $params): bool => str_contains($toastText($params), 'Thanks for endorsing this addon.'));
    });

    it('stops toggling once the shared attempt budget is spent', function () use ($toastText): void {
        $component = Livewire::actingAs($this->endorser)
            ->test('endorse-button', ['kind' => 'addon', 'endorsableId' => $this->addon->id]);

        foreach (range(1, 20) as $ignored) {
            $component->call('toggle');
        }

        $component->call('toggle')
            ->assertDispatched('toast-show', fn (string $event, array $params): bool => str_contains($toastText($params), 'endorsing too quickly'));

        expect($this->addon->fresh()->endorsements_count)->toBe(0);
    });

    it('shares the rate limit bucket between mods and addons', function () use ($toastText): void {
        config()->set('endorsements.rate_limiting.max_attempts', 1);

        Livewire::actingAs($this->endorser)
            ->test('endorse-button', ['kind' => 'mod', 'endorsableId' => $this->mod->id])
            ->call('toggle');

        Livewire::actingAs($this->endorser)
            ->test('endorse-button', ['kind' => 'addon', 'endorsableId' => $this->addon->id])
            ->call('toggle')
            ->assertDispatched('toast-show', fn (string $event, array $params): bool => str_contains($toastText($params), 'endorsing too quickly'));

        expect($this->addon->fresh()->endorsements_count)->toBe(0);
    });

    // A snapshot minted while the addon was visible must stop being served once its parent mod is taken down.
    it('forbids a toggle after the parent mod is unpublished', function (): void {
        $component = Livewire::actingAs($this->endorser)
            ->test('endorse-button', ['kind' => 'addon', 'endorsableId' => $this->addon->id])
            ->assertSuccessful();

        $this->mod->update(['published_at' => null]);

        $component->call('toggle')->assertForbidden();

        expect(AddonEndorsement::query()->count())->toBe(0)
            ->and($this->addon->fresh()->endorsements_count)->toBe(0);
    });

    it('forbids a guest mounting against a disabled addon', function (): void {
        $this->addon->update(['disabled' => true]);

        Livewire::test('endorse-button', ['kind' => 'addon', 'endorsableId' => $this->addon->id])
            ->assertForbidden();
    });
});

describe('EndorseButton unknown kind', function (): void {
    it('404s', function (): void {
        Livewire::actingAs($this->endorser)
            ->test('endorse-button', ['kind' => 'widget', 'endorsableId' => $this->mod->id])
            ->assertNotFound();
    });
});
