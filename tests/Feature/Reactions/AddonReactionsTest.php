<?php

declare(strict_types=1);

use App\Enums\TrackingEventType;
use App\Models\Addon;
use App\Models\Emoji;
use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\Reaction;
use App\Models\SptVersion;
use App\Models\TrackingEvent;
use App\Models\User;
use App\Models\UserRole;
use App\Services\ReactionSummaryService;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/**
 * An addon the page will serve to anyone: published, with a published version, under a publicly visible mod.
 *
 * @param  array<string, mixed>  $attributes
 */
function reactableAddon(array $attributes = []): Addon
{
    $mod = Mod::factory()->create(['disabled' => false, 'published_at' => now()->subHour()]);

    // Creating an SptVersion re-resolves every mod version's SPT pivots from its constraint, so only a matching
    // constraint keeps this mod visible once a later fixture adds another SptVersion.
    $sptVersion = SptVersion::factory()->create();
    ModVersion::factory()->for($mod)->create([
        'disabled' => false,
        'published_at' => now()->subHour(),
        'spt_version_constraint' => $sptVersion->version,
    ]);

    return Addon::factory()
        ->hasVersions(1, ['published_at' => now()->subHour(), 'disabled' => false])
        ->create(['mod_id' => $mod->id, 'disabled' => false, 'published_at' => now()->subHour(), ...$attributes]);
}

function addonPage(?User $user, Addon $addon): Testable
{
    $params = ['addonId' => $addon->id, 'slug' => $addon->slug];

    return $user instanceof User
        ? Livewire::actingAs($user)->test('pages::addon.show', $params)
        : Livewire::test('pages::addon.show', $params);
}

function addonReactionCount(?Addon $addon = null): int
{
    return Reaction::query()
        ->where('reactable_type', Addon::class)
        ->when($addon instanceof Addon, fn ($query) => $query->where('reactable_id', $addon->id))
        ->count();
}

beforeEach(function (): void {
    $this->withoutDefer();

    $this->addon = reactableAddon();
    $this->heart = Emoji::query()->where('shortcode', 'heart')->sole();
    $this->user = User::factory()->create();
});

describe('Addon reactions', function (): void {
    it('adds a reaction', function (): void {
        addonPage($this->user, $this->addon)
            ->call('toggleReaction', 'addon', $this->addon->id, $this->heart->id)
            ->assertSuccessful();

        expect(addonReactionCount($this->addon))->toBe(1);
    });

    it('removes the reaction on a second call', function (): void {
        $page = addonPage($this->user, $this->addon);

        $page->call('toggleReaction', 'addon', $this->addon->id, $this->heart->id);
        $page->call('toggleReaction', 'addon', $this->addon->id, $this->heart->id);

        expect(Reaction::query()->count())->toBe(0);
    });

    it('replaces the existing reaction when a different emoji is picked', function (): void {
        $fire = Emoji::query()->where('shortcode', 'fire')->sole();
        $page = addonPage($this->user, $this->addon);

        $page->call('toggleReaction', 'addon', $this->addon->id, $this->heart->id);
        $page->call('toggleReaction', 'addon', $this->addon->id, $fire->id);

        $reaction = Reaction::query()->sole();

        expect($reaction->emoji_id)->toBe($fire->id)
            ->and($reaction->user_id)->toBe($this->user->id);
    });

    it('removes the reaction when the already-picked emoji is clicked again', function (): void {
        $fire = Emoji::query()->where('shortcode', 'fire')->sole();
        $page = addonPage($this->user, $this->addon);

        $page->call('toggleReaction', 'addon', $this->addon->id, $this->heart->id);
        $page->call('toggleReaction', 'addon', $this->addon->id, $fire->id);
        $page->call('toggleReaction', 'addon', $this->addon->id, $fire->id);

        expect(Reaction::query()->count())->toBe(0);
    });

    it('keeps one reaction per user even under rapid switching', function (): void {
        $page = addonPage($this->user, $this->addon);

        foreach (['heart', 'fire', 'tada', 'joy', 'thumbsup'] as $shortcode) {
            $page->call(
                'toggleReaction',
                'addon',
                $this->addon->id,
                Emoji::query()->where('shortcode', $shortcode)->sole()->id,
            );
        }

        expect(Reaction::query()->where('user_id', $this->user->id)->count())->toBe(1);
    });

    it('lets two users hold different reactions on the same addon', function (): void {
        $other = User::factory()->create();
        $fire = Emoji::query()->where('shortcode', 'fire')->sole();

        addonPage($this->user, $this->addon)->call('toggleReaction', 'addon', $this->addon->id, $this->heart->id);
        addonPage($other, $this->addon)->call('toggleReaction', 'addon', $this->addon->id, $fire->id);

        expect(addonReactionCount($this->addon))->toBe(2);
    });

    it('lets the parent mod owner react', function (): void {
        $modOwner = $this->addon->mod->owner;

        addonPage($modOwner, $this->addon)
            ->call('toggleReaction', 'addon', $this->addon->id, $this->heart->id);

        expect(addonReactionCount($this->addon))->toBe(1);
    });

    it('refuses a reaction on a disabled addon', function (): void {
        $admin = User::factory()->admin()->create();
        $this->addon->update(['disabled' => true]);

        addonPage($admin, $this->addon)
            ->call('toggleReaction', 'addon', $this->addon->id, $this->heart->id);

        expect(Reaction::query()->count())->toBe(0);
    });

    it('refuses a reaction on an unpublished addon', function (): void {
        $admin = User::factory()->admin()->create();
        $this->addon->update(['published_at' => null]);

        addonPage($admin, $this->addon)
            ->call('toggleReaction', 'addon', $this->addon->id, $this->heart->id);

        expect(Reaction::query()->count())->toBe(0);
    });

    it('refuses a reaction from a guest', function (): void {
        addonPage(null, $this->addon)
            ->call('toggleReaction', 'addon', $this->addon->id, $this->heart->id);

        expect(Reaction::query()->count())->toBe(0);
    });

    it('refuses to let an owner react to their own addon', function (): void {
        $owner = User::factory()->create();
        $this->addon->owner()->associate($owner)->save();

        addonPage($owner, $this->addon)
            ->call('toggleReaction', 'addon', $this->addon->id, $this->heart->id);

        expect(Reaction::query()->count())->toBe(0);
    });

    it('refuses to let a co-author react to the addon', function (): void {
        $author = User::factory()->create();
        $this->addon->additionalAuthors()->attach($author);

        addonPage($author, $this->addon)
            ->call('toggleReaction', 'addon', $this->addon->id, $this->heart->id);

        expect(Reaction::query()->count())->toBe(0);
    });

    it('refuses a reaction from a user with an unverified email', function (): void {
        $unverified = User::factory()->unverified()->create();

        addonPage($unverified, $this->addon)
            ->call('toggleReaction', 'addon', $this->addon->id, $this->heart->id);

        expect(Reaction::query()->count())->toBe(0);
    });

    it('exempts staff from the rate limit', function (): void {
        $role = UserRole::query()->firstOrCreate(
            ['name' => 'Moderator'],
            UserRole::factory()->moderator()->make()->toArray(),
        );
        $staff = User::factory()->create(['user_role_id' => $role->id]);
        $max = config()->integer('reactions.rate_limiting.max_attempts');

        for ($i = 0; $i < $max + 5; $i++) {
            RateLimiter::hit('reactions:'.$staff->id, 60);
        }

        addonPage($staff, $this->addon)
            ->call('toggleReaction', 'addon', $this->addon->id, $this->heart->id);

        expect(addonReactionCount($this->addon))->toBe(1);
    });

    it('stops accepting reactions once the rate limit is spent', function (): void {
        $max = config()->integer('reactions.rate_limiting.max_attempts');

        for ($i = 0; $i < $max; $i++) {
            RateLimiter::hit('reactions:'.$this->user->id, 60);
        }

        addonPage($this->user, $this->addon)
            ->call('toggleReaction', 'addon', $this->addon->id, $this->heart->id);

        expect(Reaction::query()->count())->toBe(0);
    });

    it('rejects a disabled emoji even when called directly', function (): void {
        $retired = Emoji::factory()->disabled()->create();

        addonPage($this->user, $this->addon)
            ->call('toggleReaction', 'addon', $this->addon->id, $retired->id);

        expect(Reaction::query()->count())->toBe(0);
    });

    it('refuses an emoji restricted on mod reactions', function (): void {
        Emoji::query()->whereKey($this->heart->id)->update(['allow_mod_reactions' => false]);
        resolve(ReactionSummaryService::class)->forgetWhitelist();

        addonPage($this->user, $this->addon)
            ->call('toggleReaction', 'addon', $this->addon->id, $this->heart->id)
            ->assertSuccessful();

        expect(Reaction::query()->count())->toBe(0);
    });

    it('refuses to react to a different addon than the one on the page', function (): void {
        $other = reactableAddon();

        addonPage($this->user, $this->addon)
            ->call('toggleReaction', 'addon', $other->id, $this->heart->id)
            ->assertStatus(404);

        expect(Reaction::query()->count())->toBe(0);
    });

    it('refuses an addon whose parent mod is hidden, even from another page using the trait', function (): void {
        $hidden = reactableAddon();
        $hidden->mod()->withoutGlobalScopes()->update(['published_at' => null]);

        Livewire::actingAs($this->user)
            ->test('pages::mod.show', ['modId' => $this->addon->mod_id, 'slug' => $this->addon->mod->slug])
            ->assertSuccessful()
            ->call('toggleReaction', 'addon', $hidden->id, $this->heart->id)
            ->assertDispatched('toast-show', fn (string $event, array $params): bool => ($params['slots']['heading'] ?? null) === 'Cannot react');

        expect(Reaction::query()->count())->toBe(0);
    });

    it('rejects a mod target from the addon page', function (): void {
        addonPage($this->user, $this->addon)
            ->call('toggleReaction', 'mod', $this->addon->mod_id, $this->heart->id)
            ->assertStatus(404);

        expect(Reaction::query()->count())->toBe(0);
    });
});

describe('Addon reaction tracking', function (): void {
    it('records ADDON_REACT, never MOD_REACT, for a reaction', function (): void {
        addonPage($this->user, $this->addon)
            ->call('toggleReaction', 'addon', $this->addon->id, $this->heart->id);

        expect(TrackingEvent::query()->where('event_name', TrackingEventType::ADDON_REACT->value)->where('visitable_id', $this->addon->id)->count())->toBe(1)
            ->and(TrackingEvent::query()->where('event_name', TrackingEventType::MOD_REACT->value)->count())->toBe(0);
    });

    it('records ADDON_UNREACT, never MOD_UNREACT, for a removal', function (): void {
        $page = addonPage($this->user, $this->addon);

        $page->call('toggleReaction', 'addon', $this->addon->id, $this->heart->id);
        $page->call('toggleReaction', 'addon', $this->addon->id, $this->heart->id);

        expect(TrackingEvent::query()->where('event_name', TrackingEventType::ADDON_UNREACT->value)->where('visitable_id', $this->addon->id)->count())->toBe(1)
            ->and(TrackingEvent::query()->where('event_name', TrackingEventType::MOD_UNREACT->value)->count())->toBe(0);
    });
});

describe('Addon reaction bar', function (): void {
    $interactive = "toggleReaction('addon', %d,";

    it('is interactive for a user who may react', function () use ($interactive): void {
        addonPage($this->user, $this->addon)
            ->assertSeeHtml(sprintf($interactive, $this->addon->id));
    });

    it('is read-only for a guest', function () use ($interactive): void {
        addonPage(null, $this->addon)
            ->assertDontSeeHtml(sprintf($interactive, $this->addon->id));
    });

    it('is read-only for the addon owner', function () use ($interactive): void {
        addonPage($this->addon->owner, $this->addon)
            ->assertDontSeeHtml(sprintf($interactive, $this->addon->id));
    });
});

describe('Addon deletion', function (): void {
    it('deletes the addon reactions and leaves another addon untouched', function (): void {
        $other = reactableAddon();
        $this->addon->reactions()->create(['user_id' => $this->user->id, 'emoji_id' => $this->heart->id]);
        $other->reactions()->create(['user_id' => $this->user->id, 'emoji_id' => $this->heart->id]);

        $this->addon->delete();

        expect(addonReactionCount($this->addon))->toBe(0)
            ->and(addonReactionCount($other))->toBe(1);
    });
});
