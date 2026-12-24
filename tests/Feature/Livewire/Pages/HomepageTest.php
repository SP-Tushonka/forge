<?php

declare(strict_types=1);

use App\Enums\ModSortOrder;
use App\Enums\SpamStatus;
use App\Models\Comment;
use App\Models\Mod;
use App\Models\ModVersion;
use App\Models\ModVersionBuild;
use App\Models\SptVersion;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Laravel\Fortify\Features;

afterEach(function (): void {
    Cache::clear();
});

it('renders the homepage', function (): void {
    $this->get('/')->assertOk();
});

describe('registration disabled banner', function (): void {
    it('shows the banner when registration is disabled', function (): void {
        config()->set('fortify.features', array_values(array_diff(
            config('fortify.features'),
            [Features::registration()],
        )));

        $this->get('/')->assertOk()
            ->assertSee('Registration is temporarily disabled');
    });

    it('hides the banner when registration is enabled', function (): void {
        $this->get('/')->assertOk()
            ->assertDontSee('Registration is temporarily disabled');
        // Runtime-enabling the feature cannot register Fortify's boot-time routes, so this state can only be
        // tested in an environment where registration is actually on (mirrors CreateNewUserTest).
    })->skip(fn (): bool => ! Features::enabled(Features::registration()), 'Registration support is not enabled.');
});

describe('homepage featured mods', function (): void {
    it('should only display featured mods in the featured section', function (): void {
        SptVersion::factory()->create(['version' => '1.0.0']);
        Mod::factory()->count(3)->create(['featured' => true]);
        Mod::factory()->count(3)->create(['featured' => false]);
        Mod::all()->each(function ($mod): void {
            ModVersion::factory()->recycle($mod)->create(['spt_version_constraint' => '1.0.0']);
        });

        // Assert that the featured mods are the ones that are actually featured
        $featured = Livewire::test('pages::homepage')
            ->assertViewHas('featured', fn ($featured) => $featured->every(fn ($mod) => $mod->featured));
    });
});

describe('homepage mod visibility', function (): void {
    it('should not display disabled mods', function (): void {
        SptVersion::factory()->create(['version' => '1.0.0']);
        Mod::factory()->count(3)->create(['featured' => true]);
        Mod::factory()->count(3)->disabled()->create(['featured' => false]);
        Mod::all()->each(function ($mod): void {
            ModVersion::factory()->recycle($mod)->create(['spt_version_constraint' => '1.0.0']);
        });

        $homepage = Livewire::test('pages::homepage')
            ->assertViewHas('featured', fn (Collection $featured) => $featured->every(fn (Mod $mod) => $mod->featured))
            ->assertViewHas('featured', fn (Collection $featured): bool => $featured->count() === 3)
            ->assertViewHas('newest', fn (Collection $latest) => $latest->every(fn (Mod $mod): bool => ! $mod->disabled))
            ->assertViewHas('newest', fn (Collection $latest): bool => $latest->count() === 3)
            ->assertViewHas('updated', fn (Collection $updated) => $updated->every(fn (Mod $mod): bool => ! $mod->disabled))
            ->assertViewHas('updated', fn (Collection $updated): bool => $updated->count() === 3);
    });

    it('should not display mods with no mod versions', function (): void {
        Mod::factory()->count(3)->create(['featured' => true]);

        SptVersion::factory()->create(['version' => '1.0.0']);
        $mod = Mod::factory()->create(['featured' => true]);
        ModVersion::factory()->recycle($mod)->create(['spt_version_constraint' => '1.0.0']);

        $homepage = Livewire::test('pages::homepage')
            ->assertViewHas('featured', fn (Collection $featured): bool => $featured->count() === 1)
            ->assertViewHas('newest', fn (Collection $featured): bool => $featured->count() === 1)
            ->assertViewHas('updated', fn (Collection $featured): bool => $featured->count() === 1);
    });

    it('should display disabled mods for administrators', function (): void {
        $this->actingAs(User::factory()->admin()->create());

        SptVersion::factory()->create(['version' => '1.0.0']);
        Mod::factory()->create(['featured' => true]);
        Mod::factory()->create(['featured' => true, 'disabled' => true]);
        Mod::factory()->create(['featured' => false]);
        Mod::factory()->create(['featured' => false, 'disabled' => true]);
        Mod::all()->each(function ($mod): void {
            ModVersion::factory()->recycle($mod)->create(['spt_version_constraint' => '1.0.0']);
        });

        $homepage = Livewire::test('pages::homepage')
            ->assertViewHas('featured', fn (Collection $featured): bool => $featured->count() === 2)
            ->assertViewHas('newest', fn (Collection $newest): bool => $newest->count() === 4)
            ->assertViewHas('updated', fn (Collection $updated): bool => $updated->count() === 4);
    });

    it('leaves a mod whose version only covers an unreleased SPT version out of the guest Updated section', function (): void {
        SptVersion::factory()->create(['version' => '4.0.13']);
        SptVersion::factory()->unpublished()->create(['version' => '5.0.0']);

        ModVersion::factory()->recycle(Mod::factory()->create(['name' => 'Released Mod']))->create(['spt_version_constraint' => '~4.0.0']);
        $pending = ModVersion::factory()->recycle(Mod::factory()->create(['name' => 'Pending Mod']))->create(['spt_version_constraint' => '~5.0.0']);
        expect($pending->sptVersions()->pluck('version')->all())->toBe(['5.0.0']);

        Livewire::test('pages::homepage')
            ->assertViewHas('updated', fn (Collection $updated): bool => $updated->pluck('name')->all() === ['Released Mod']);
    });
});

describe('held versions', function (): void {
    it('keeps a mod in the Updated section while its newest version is held', function (): void {
        SptVersion::factory()->create(['version' => '4.0.13']);
        $mod = Mod::factory()->create(['name' => 'Held Mod']);
        ModVersion::factory()->recycle($mod)->create([
            'spt_version_constraint' => '~4.0.0',
            'published_at' => now()->subMonth(),
            'created_at' => now()->subMonth(),
        ]);
        ModVersion::factory()->recycle($mod)->create([
            'spt_version_constraint' => '~4.0.0',
            'published_at' => now()->subDay(),
            'created_at' => now()->subDay(),
        ])->builds()->sole()->update(['held_at' => now()]);

        Livewire::test('pages::homepage')
            ->assertViewHas('updated', fn (Collection $updated): bool => $updated->pluck('name')->all() === ['Held Mod']);
    });
});

describe('late builds', function (): void {
    it('moves a mod up the Updated sort, homepage and recently-updated when a released late build is added', function (): void {
        SptVersion::factory()->create(['version' => '3.11.4']);
        SptVersion::factory()->create(['version' => '4.0.13']);

        $older = Mod::factory()->create(['name' => 'Older Mod']);
        $olderVersion = ModVersion::factory()->recycle($older)->create([
            'spt_version_constraint' => '~4.0.0',
            'published_at' => now()->subDays(10),
            'created_at' => now()->subDays(10),
        ]);
        $newer = Mod::factory()->create(['name' => 'Newer Mod']);
        ModVersion::factory()->recycle($newer)->create([
            'spt_version_constraint' => '~4.0.0',
            'published_at' => now()->subDays(5),
            'created_at' => now()->subDays(5),
        ]);

        ModVersionBuild::factory()->for($olderVersion, 'modVersion')->create(['spt_version_constraint' => '~3.11.0']);

        expect(Mod::query()->sortedBy(ModSortOrder::Updated)->pluck('name')->all())->toBe(['Older Mod', 'Newer Mod']);

        Livewire::test('pages::homepage')
            ->assertViewHas('updated', fn (Collection $updated): bool => $updated->pluck('name')->all() === ['Older Mod', 'Newer Mod']);

        $recentlyUpdated = Livewire::actingAs(User::factory()->create(['mods_updated_viewed_at' => null]))
            ->test('pages::mod.recently-updated')
            ->viewData('mods');

        expect(collect($recentlyUpdated->items())->pluck('name')->all())->toBe(['Older Mod', 'Newer Mod']);
    });
});

describe('homepage recent comment activity', function (): void {
    it('should display recent clean comments on published mods', function (): void {
        $mod = Mod::factory()->create();
        Comment::factory()->count(3)->recycle($mod)->withVersion()->create();

        Livewire::test('pages::homepage')
            ->assertViewHas('recentComments', fn (Collection $comments): bool => $comments->count() === 3);
    });

    it('should not display spam comments', function (): void {
        Queue::fake();

        $mod = Mod::factory()->create();
        Comment::factory()->count(2)->recycle($mod)->withVersion()->create();
        Comment::factory()->recycle($mod)->withVersion()->create(['spam_status' => SpamStatus::SPAM]);

        Livewire::test('pages::homepage')
            ->assertViewHas('recentComments', fn (Collection $comments): bool => $comments->count() === 2);
    });

    it('should not display deleted comments', function (): void {
        $mod = Mod::factory()->create();
        Comment::factory()->count(2)->recycle($mod)->withVersion()->create();
        Comment::factory()->recycle($mod)->withVersion()->create(['deleted_at' => now()]);

        Livewire::test('pages::homepage')
            ->assertViewHas('recentComments', fn (Collection $comments): bool => $comments->count() === 2);
    });

    it('leaves replies under a deleted comment out of the recent comments', function (): void {
        $mod = Mod::factory()->create();
        $control = Comment::factory()->recycle($mod)->withVersion('Still listed')->create();
        $deleted = Comment::factory()->recycle($mod)->withVersion('Deleted top comment')->create();
        Comment::factory()->reply($deleted)->withVersion('Reply under a deleted comment')->create();
        $deleted->update(['deleted_at' => now()]);

        Livewire::test('pages::homepage')
            ->assertViewHas('recentComments', fn (Collection $comments): bool => $comments->pluck('id')->all() === [$control->id])
            ->assertDontSee('Reply under a deleted comment');

        Livewire::actingAs(User::factory()->moderator()->create())
            ->test('pages::homepage')
            ->assertViewHas('recentComments', fn (Collection $comments): bool => $comments->pluck('id')->all() === [$control->id])
            ->assertDontSee('Reply under a deleted comment');
    });

    it('should not display comments on disabled mods', function (): void {
        $enabledMod = Mod::factory()->create();
        $disabledMod = Mod::factory()->disabled()->create();
        Comment::factory()->count(2)->recycle($enabledMod)->withVersion()->create();
        Comment::factory()->recycle($disabledMod)->withVersion()->create();

        Livewire::test('pages::homepage')
            ->assertViewHas('recentComments', fn (Collection $comments): bool => $comments->count() === 2);
    });

    it('should limit to 6 comments', function (): void {
        $mod = Mod::factory()->create();
        Comment::factory()->count(10)->recycle($mod)->withVersion()->create();

        Livewire::test('pages::homepage')
            ->assertViewHas('recentComments', fn (Collection $comments): bool => $comments->count() === 6);
    });

    it('should order comments by newest first', function (): void {
        $mod = Mod::factory()->create();
        $older = Comment::factory()->recycle($mod)->withVersion()->create(['created_at' => now()->subDays(2)]);
        $newer = Comment::factory()->recycle($mod)->withVersion()->create(['created_at' => now()->subDay()]);

        Livewire::test('pages::homepage')
            ->assertViewHas('recentComments', fn (Collection $comments): bool => $comments->first()->id === $newer->id && $comments->last()->id === $older->id);
    });
});

describe('homepage section caching', function (): void {
    it('keeps the cached sections through updates that do not affect section membership', function (): void {
        SptVersion::factory()->create(['version' => '1.0.0']);
        $mod = Mod::factory()->create(['featured' => true]);
        ModVersion::factory()->recycle($mod)->create(['spt_version_constraint' => '1.0.0']);

        Livewire::test('pages::homepage')
            ->assertViewHas('featured', fn (Collection $featured): bool => $featured->count() === 1);

        expect(Cache::has('homepage:sections:featured'))->toBeTrue();

        $mod->update(['downloads' => 999]);

        expect(Cache::has('homepage:sections:featured'))->toBeTrue();
    });

    it('busts the cache when a new mod is published', function (): void {
        SptVersion::factory()->create(['version' => '1.0.0']);
        $mod = Mod::factory()->create(['featured' => true]);
        ModVersion::factory()->recycle($mod)->create(['spt_version_constraint' => '1.0.0']);

        Livewire::test('pages::homepage')
            ->assertViewHas('featured', fn (Collection $featured): bool => $featured->count() === 1);

        $newMod = Mod::factory()->create(['featured' => true]);
        ModVersion::factory()->recycle($newMod)->create(['spt_version_constraint' => '1.0.0']);

        Livewire::test('pages::homepage')
            ->assertViewHas('featured', fn (Collection $featured): bool => $featured->count() === 2);
    });

    it('busts the cache when a mod is disabled', function (): void {
        SptVersion::factory()->create(['version' => '1.0.0']);
        $mod = Mod::factory()->create(['featured' => true]);
        ModVersion::factory()->recycle($mod)->create(['spt_version_constraint' => '1.0.0']);

        Livewire::test('pages::homepage')
            ->assertViewHas('featured', fn (Collection $featured): bool => $featured->count() === 1);

        $mod->update(['disabled' => true]);

        expect(Cache::has('homepage:sections:featured'))->toBeFalse()
            ->and(Cache::has('homepage:sections:newest'))->toBeFalse()
            ->and(Cache::has('homepage:sections:updated'))->toBeFalse()
            ->and(Cache::has('homepage:sections:comments'))->toBeTrue();

        Livewire::test('pages::homepage')
            ->assertViewHas('featured', fn (Collection $featured): bool => $featured->isEmpty());
    });

    it('busts the cache when a comment is posted on a mod', function (): void {
        $mod = Mod::factory()->create();
        Comment::factory()->recycle($mod)->withVersion()->create();

        Livewire::test('pages::homepage')
            ->assertViewHas('recentComments', fn (Collection $comments): bool => $comments->count() === 1);

        Comment::factory()->recycle($mod)->withVersion()->create();

        expect(Cache::has('homepage:sections:comments'))->toBeFalse()
            ->and(Cache::has('homepage:sections:featured'))->toBeTrue();

        Livewire::test('pages::homepage')
            ->assertViewHas('recentComments', fn (Collection $comments): bool => $comments->count() === 2);
    });

    it('drops mods hidden without model events during hydration', function (): void {
        SptVersion::factory()->create(['version' => '1.0.0']);
        $mod = Mod::factory()->create(['featured' => true]);
        ModVersion::factory()->recycle($mod)->create(['spt_version_constraint' => '1.0.0']);

        Livewire::test('pages::homepage')
            ->assertViewHas('featured', fn (Collection $featured): bool => $featured->count() === 1);

        $mod->updateQuietly(['disabled' => true]);

        expect(Cache::has('homepage:sections:featured'))->toBeTrue();

        Livewire::test('pages::homepage')
            ->assertViewHas('featured', fn (Collection $featured): bool => $featured->isEmpty());
    });

    it('fills the cache from the public viewpoint when the requesting user owns an unpublished mod', function (): void {
        SptVersion::factory()->create(['version' => '1.0.0']);
        $owner = User::factory()->create();

        $published = Mod::factory()->create();
        ModVersion::factory()->recycle($published)->create(['spt_version_constraint' => '1.0.0']);

        $unpublished = Mod::factory()->create(['owner_id' => $owner->id, 'published_at' => null]);
        ModVersion::factory()->recycle($unpublished)->create(['spt_version_constraint' => '1.0.0']);

        Livewire::actingAs($owner)
            ->test('pages::homepage')
            ->assertViewHas('newest', fn (Collection $newest): bool => $newest->pluck('id')->doesntContain($unpublished->id));

        Livewire::test('pages::homepage')
            ->assertViewHas('newest', fn (Collection $newest): bool => $newest->pluck('id')->doesntContain($unpublished->id) && $newest->pluck('id')->contains($published->id));
    });

    it('does not cache sections for users who can view disabled mods', function (): void {
        $this->actingAs(User::factory()->admin()->create());

        SptVersion::factory()->create(['version' => '1.0.0']);
        $mod = Mod::factory()->create(['featured' => true, 'disabled' => true]);
        ModVersion::factory()->recycle($mod)->create(['spt_version_constraint' => '1.0.0']);

        Livewire::test('pages::homepage')
            ->assertViewHas('featured', fn (Collection $featured): bool => $featured->count() === 1);

        expect(Cache::has('homepage:sections:featured'))->toBeFalse();
    });
});
