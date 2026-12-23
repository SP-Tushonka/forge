<?php

declare(strict_types=1);

use App\Enums\CollaboratorPermission;
use App\Enums\ModIssueType;
use App\Enums\VersionChange;
use App\Enums\VersionTagColor;
use App\Jobs\GenerateThumbnailVariants;
use App\Models\CollaboratorInvitation;
use App\Models\CommentSubscription;
use App\Models\License;
use App\Models\Mod;
use App\Models\ModCategory;
use App\Models\PublishingBlock;
use App\Models\User;
use App\Notifications\CollaboratorInvitationNotification;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

it('renders the mod guidelines page', function (): void {
    $this->actingAs(User::factory()->withMfa()->create())
        ->get('/mod/guidelines')
        ->assertOk();
});

it('redirects guests from mod create to login', function (): void {
    $this->get('/mod/create')->assertRedirect('/login');
});

describe('Mod Create Form', function (): void {

    beforeEach(function (): void {
        // Disable honeypot for testing
        config()->set('honeypot.enabled', false);
    });

    describe('Authentication and Authorization', function (): void {
        it('verifies MFA-enabled user has MFA enabled', function (): void {
            $user = User::factory()->withMfa()->create();
            expect($user->hasMfaEnabled())->toBeTrue();
        });

        it('verifies MFA-enabled user can create mods', function (): void {
            $user = User::factory()->withMfa()->create();
            $this->actingAs($user);
            expect($user->can('create', Mod::class))->toBeTrue();
        });
    });

    describe('Component Rendering', function (): void {
        it('renders the Livewire Create component without error', function (): void {
            $user = User::factory()->withMfa()->create();
            $this->actingAs($user);

            Livewire::test('pages::mod.create')
                ->assertStatus(200);
        });
    });

    describe('Form Validation', function (): void {
        it('requires all required fields to create a mod', function (): void {
            $user = User::factory()->withMfa()->create();
            $this->actingAs($user);

            Livewire::test('pages::mod.create')
                ->set('honeypotData.nameFieldName', 'name')
                ->set('honeypotData.validFromFieldName', 'valid_from')
                ->set('honeypotData.encryptedValidFrom', encrypt(now()->timestamp))
                ->call('save')
                ->assertHasErrors(['name', 'teaser', 'description', 'license']);
        });

        it('allows submission after removing an added source code link', function (): void {
            $license = License::factory()->create();
            $category = ModCategory::factory()->create();
            $user = User::factory()->withMfa()->create();
            $this->actingAs($user);

            Livewire::test('pages::mod.create')
                ->set('honeypotData.nameFieldName', 'name')
                ->set('honeypotData.validFromFieldName', 'valid_from')
                ->set('honeypotData.encryptedValidFrom', encrypt(now()->timestamp))
                ->set('name', 'Test Mod Remove Link')
                ->set('teaser', 'Test teaser')
                ->set('description', 'Test description')
                ->set('license', (string) $license->id)
                ->set('category', (string) $category->id)
                ->set('sourceCodeLinks.0.url', 'https://github.com/test/repo')
                ->set('sourceCodeLinks.0.label', '')
                ->set('containsAds', false)
                ->call('addSourceCodeLink')
                ->call('removeSourceCodeLink', 1)
                ->call('save')
                ->assertHasNoErrors();
        });

        it('validates GUID format', function (): void {
            $license = License::factory()->create();
            $user = User::factory()->withMfa()->create();
            $this->actingAs($user);

            Livewire::test('pages::mod.create')
                ->set('honeypotData.nameFieldName', 'name')
                ->set('honeypotData.validFromFieldName', 'valid_from')
                ->set('honeypotData.encryptedValidFrom', encrypt(now()->timestamp))
                ->set('name', 'Test Mod')
                ->set('guid', 'invalid guid!')
                ->set('teaser', 'Test teaser')
                ->set('description', 'Test description')
                ->set('license', (string) $license->id)
                ->call('save')
                ->assertHasErrors(['guid']);
        });
    });

    describe('GUID Validation', function (): void {
        it('prevents creating a mod with duplicate GUID', function (): void {
            $license = License::factory()->create();
            $user = User::factory()->withMfa()->create();

            // Create a mod with a specific GUID
            $existingMod = Mod::factory()->create(['guid' => 'com.example.existing']);

            $this->actingAs($user);

            // Attempt to create a new mod with the same GUID
            Livewire::test('pages::mod.create')
                ->set('honeypotData.nameFieldName', 'name')
                ->set('honeypotData.validFromFieldName', 'valid_from')
                ->set('honeypotData.encryptedValidFrom', encrypt(now()->timestamp))
                ->set('name', 'New Mod Name')
                ->set('guid', $existingMod->guid)
                ->set('teaser', 'New teaser')
                ->set('description', 'New description')
                ->set('license', (string) $license->id)
                ->set('sourceCodeLinks.0.url', 'https://github.com/example/new')
                ->set('sourceCodeLinks.0.label', '')
                ->set('containsAds', false)
                ->call('save')
                ->assertHasErrors(['guid']);
        });

        it('allows creating a mod with unique GUID', function (): void {
            $license = License::factory()->create();
            $category = ModCategory::factory()->create();
            $user = User::factory()->withMfa()->create();

            // Create a mod with a specific GUID to ensure uniqueness check
            Mod::factory()->create(['guid' => 'com.example.existing']);

            $this->actingAs($user);

            // Create a new mod with a unique GUID
            Livewire::test('pages::mod.create')
                ->set('honeypotData.nameFieldName', 'name')
                ->set('honeypotData.validFromFieldName', 'valid_from')
                ->set('honeypotData.encryptedValidFrom', encrypt(now()->timestamp))
                ->set('name', 'New Mod Name')
                ->set('guid', 'com.example.unique')
                ->set('teaser', 'New teaser')
                ->set('description', 'New description')
                ->set('license', (string) $license->id)
                ->set('category', (string) $category->id)
                ->set('sourceCodeLinks.0.url', 'https://github.com/example/new')
                ->set('sourceCodeLinks.0.label', '')
                ->set('containsAds', false)
                ->call('save')
                ->assertHasNoErrors()
                ->assertRedirect();
        });

        it('rejects GUIDs containing uppercase letters', function (): void {
            $license = License::factory()->create();
            $category = ModCategory::factory()->create();
            $user = User::factory()->withMfa()->create();

            $this->actingAs($user);

            // GUIDs must be lowercase; an uppercase value fails the pattern.
            Livewire::test('pages::mod.create')
                ->set('honeypotData.nameFieldName', 'name')
                ->set('honeypotData.validFromFieldName', 'valid_from')
                ->set('honeypotData.encryptedValidFrom', encrypt(now()->timestamp))
                ->set('name', 'New Mod Name')
                ->set('guid', 'com.example.UpperCase')
                ->set('teaser', 'New teaser')
                ->set('description', 'New description')
                ->set('license', (string) $license->id)
                ->set('category', (string) $category->id)
                ->set('sourceCodeLinks.0.url', 'https://github.com/example/new')
                ->set('sourceCodeLinks.0.label', '')
                ->set('containsAds', false)
                ->call('save')
                ->assertHasErrors(['guid']);
        });
    });

    describe('Subscription', function (): void {
        beforeEach(function (): void {
            $this->user = User::factory()->withMfa()->create();
            $this->actingAs($this->user);

            $this->license = License::factory()->create(['name' => 'MIT']);
            $this->category = ModCategory::factory()->create(['title' => 'Tools']);
        });

        it('subscribes user to comment notifications when checkbox is checked', function (): void {
            Livewire::test('pages::mod.create')
                ->set('honeypotData.nameFieldName', 'name')
                ->set('honeypotData.validFromFieldName', 'valid_from')
                ->set('honeypotData.encryptedValidFrom', encrypt(now()->timestamp))
                ->set('name', 'Test Mod')
                ->set('guid', 'com.test.mod')
                ->set('teaser', 'A test mod')
                ->set('description', 'This is a test mod')
                ->set('license', (string) $this->license->id)
                ->set('category', (string) $this->category->id)
                ->set('sourceCodeLinks.0.url', 'https://github.com/test/test')
                ->set('sourceCodeLinks.0.label', '')
                ->set('subscribeToComments', true)
                ->call('save');

            $mod = Mod::query()->where('name', 'Test Mod')->first();
            expect($mod)->not->toBeNull();

            // Assert that the user is subscribed
            expect(CommentSubscription::isSubscribed($this->user, $mod))->toBeTrue();
        });

        it('does not subscribe user when checkbox is unchecked', function (): void {
            Livewire::test('pages::mod.create')
                ->set('honeypotData.nameFieldName', 'name')
                ->set('honeypotData.validFromFieldName', 'valid_from')
                ->set('honeypotData.encryptedValidFrom', encrypt(now()->timestamp))
                ->set('name', 'Test Mod 2')
                ->set('guid', 'com.test.mod2')
                ->set('teaser', 'A test mod')
                ->set('description', 'This is a test mod')
                ->set('license', (string) $this->license->id)
                ->set('category', (string) $this->category->id)
                ->set('sourceCodeLinks.0.url', 'https://github.com/test/test')
                ->set('sourceCodeLinks.0.label', '')
                ->set('subscribeToComments', false)
                ->call('save');

            $mod = Mod::query()->where('name', 'Test Mod 2')->first();
            expect($mod)->not->toBeNull();

            // Assert that the user is NOT subscribed
            expect(CommentSubscription::isSubscribed($this->user, $mod))->toBeFalse();
        });

        it('defaults to subscribing the user', function (): void {
            $component = Livewire::test('pages::mod.create');

            // Assert that the default value is true
            expect($component->instance()->subscribeToComments)->toBeTrue();
        });
    });

    describe('GUID Requirements', function (): void {
        beforeEach(function (): void {
            $this->user = User::factory()->withMfa()->create();
            $this->license = License::factory()->create();
            $this->category = ModCategory::factory()->create();
        });

        it('allows creating a mod without GUID', function (): void {
            $this->actingAs($this->user);

            Livewire::test('pages::mod.create')
                ->set('honeypotData.nameFieldName', 'name')
                ->set('honeypotData.validFromFieldName', 'valid_from')
                ->set('honeypotData.encryptedValidFrom', encrypt(now()->timestamp))
                ->set('name', 'Test Mod')
                ->set('guid', '') // Empty GUID
                ->set('teaser', 'Test teaser')
                ->set('description', 'Test description')
                ->set('license', (string) $this->license->id)
                ->set('category', (string) $this->category->id)
                ->set('sourceCodeLinks.0.url', 'https://github.com/test/repo')
                ->set('sourceCodeLinks.0.label', '')
                ->set('containsAds', false)
                ->call('save')
                ->assertHasNoErrors()
                ->assertRedirect();

            // Verify the mod was created with no GUID (empty input is stored as null)
            $mod = Mod::query()->where('name', 'Test Mod')->first();
            expect($mod)->not->toBeNull()
                ->and($mod->guid)->toBeNull();
        });

        it('validates GUID format when provided', function (): void {
            $this->actingAs($this->user);

            Livewire::test('pages::mod.create')
                ->set('honeypotData.nameFieldName', 'name')
                ->set('honeypotData.validFromFieldName', 'valid_from')
                ->set('honeypotData.encryptedValidFrom', encrypt(now()->timestamp))
                ->set('name', 'Test Mod')
                ->set('guid', 'Invalid GUID Format') // Invalid format
                ->set('teaser', 'Test teaser')
                ->set('description', 'Test description')
                ->set('license', (string) $this->license->id)
                ->set('category', (string) $this->category->id)
                ->set('sourceCodeLinks.0.url', 'https://github.com/test/repo')
                ->set('sourceCodeLinks.0.label', '')
                ->set('containsAds', false)
                ->call('save')
                ->assertHasErrors(['guid']);

            // Valid format should work
            Livewire::test('pages::mod.create')
                ->set('honeypotData.nameFieldName', 'name')
                ->set('honeypotData.validFromFieldName', 'valid_from')
                ->set('honeypotData.encryptedValidFrom', encrypt(now()->timestamp))
                ->set('name', 'Test Mod 2')
                ->set('guid', 'com.test.mod') // Valid format
                ->set('teaser', 'Test teaser')
                ->set('description', 'Test description')
                ->set('license', (string) $this->license->id)
                ->set('category', (string) $this->category->id)
                ->set('sourceCodeLinks.0.url', 'https://github.com/test/repo')
                ->set('sourceCodeLinks.0.label', '')
                ->set('containsAds', false)
                ->call('save')
                ->assertHasNoErrors();
        });
    });

    describe('Settings shared with the edit page', function (): void {
        beforeEach(function (): void {
            $this->actingAs(User::factory()->withMfa()->create());

            $this->fields = [
                'name' => 'Tracked Mod',
                'teaser' => 'A teaser',
                'description' => 'A description',
                'license' => (string) License::factory()->create()->id,
                'category' => (string) ModCategory::factory()->create()->id,
                'sourceCodeLinks.0.url' => 'https://github.com/example/repo',
                'sourceCodeLinks.0.label' => '',
            ];
        });

        it('offers the issue tracker switched off, showing the type checkboxes only once it is on', function (): void {
            Livewire::test('pages::mod.create')
                ->assertSee('Enable Issues')
                ->assertSeeHtml('data-test="issue-tracker-beta-notice"')
                ->assertSet('issuesEnabled', false)
                ->assertDontSee('Issue types you accept')
                ->set('issuesEnabled', true)
                ->assertSee('Issue types you accept');
        });

        it('offers the lists toggle and the version tag colours at their defaults', function (): void {
            Livewire::test('pages::mod.create')
                ->assertSee('Disable Mod Lists')
                ->assertSee('Comment Version Tags')
                ->assertSet('listsDisabled', false)
                ->assertSet('commentVersionColors', VersionChange::defaultTagColors());
        });

        it('creates the mod on the default settings when none are changed', function (): void {
            Livewire::test('pages::mod.create')
                ->fill($this->fields)
                ->call('save')
                ->assertHasNoErrors();

            $mod = Mod::query()->where('name', 'Tracked Mod')->firstOrFail();

            expect($mod->issues_enabled)->toBeFalse()
                ->and($mod->disabled_issue_types)->toBeNull()
                ->and($mod->lists_disabled)->toBeFalse()
                ->and($mod->comment_version_colors)->toBeNull();
        });

        it('creates the mod with lists disabled, storing only the colour that was changed', function (): void {
            Livewire::test('pages::mod.create')
                ->fill($this->fields)
                ->set('listsDisabled', true)
                ->set('commentVersionColors.'.VersionChange::Minor->value, VersionTagColor::Green->value)
                ->call('save')
                ->assertHasNoErrors();

            $mod = Mod::query()->where('name', 'Tracked Mod')->firstOrFail();

            expect($mod->lists_disabled)->toBeTrue()
                ->and($mod->comment_version_colors)->toBe([VersionChange::Minor->value => VersionTagColor::Green->value]);
        });

        it('creates the mod with the issue tracker on, storing only the types left unticked', function (): void {
            Livewire::test('pages::mod.create')
                ->fill($this->fields)
                ->set('issuesEnabled', true)
                ->set('allowedIssueTypes', [ModIssueType::Bug->value, ModIssueType::Compatibility->value])
                ->call('save')
                ->assertHasNoErrors();

            $mod = Mod::query()->where('name', 'Tracked Mod')->firstOrFail();

            expect($mod->issues_enabled)->toBeTrue()
                ->and($mod->disabled_issue_types)->toBe([ModIssueType::Feature->value, ModIssueType::Question->value]);
        });

        it('refuses to create the mod with the issue tracker on and no type accepted', function (): void {
            Livewire::test('pages::mod.create')
                ->fill($this->fields)
                ->set('issuesEnabled', true)
                ->set('allowedIssueTypes', [])
                ->call('save')
                ->assertHasErrors('allowedIssueTypes');

            expect(Mod::query()->where('name', 'Tracked Mod')->exists())->toBeFalse();
        });
    });

});

describe('Thumbnail Variants', function (): void {

    beforeEach(function (): void {
        config()->set('honeypot.enabled', false);
        Storage::fake(config('filesystems.asset_upload', 'public'));
    });

    it('dispatches thumbnail variant generation when a thumbnail is uploaded', function (): void {
        Queue::fake();
        $license = License::factory()->create();
        $category = ModCategory::factory()->create();
        $user = User::factory()->withMfa()->create();

        $this->actingAs($user);

        Livewire::test('pages::mod.create')
            ->set('honeypotData.nameFieldName', 'name')
            ->set('honeypotData.validFromFieldName', 'valid_from')
            ->set('honeypotData.encryptedValidFrom', encrypt(now()->timestamp))
            ->set('name', 'Thumbnail Variant Mod')
            ->set('guid', 'com.example.thumbnailvariant')
            ->set('teaser', 'Test teaser')
            ->set('description', 'Test description')
            ->set('license', (string) $license->id)
            ->set('category', (string) $category->id)
            ->set('sourceCodeLinks.0.url', 'https://github.com/test/repo')
            ->set('sourceCodeLinks.0.label', '')
            ->set('containsAds', false)
            ->set('thumbnail', UploadedFile::fake()->image('thumbnail.png', 512, 512))
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect();

        $mod = Mod::query()->where('name', 'Thumbnail Variant Mod')->firstOrFail();
        Queue::assertPushed(fn (GenerateThumbnailVariants $job): bool => $job->model->is($mod));
    });

    it('does not dispatch thumbnail variant generation without a thumbnail', function (): void {
        Queue::fake();
        $license = License::factory()->create();
        $category = ModCategory::factory()->create();
        $user = User::factory()->withMfa()->create();

        $this->actingAs($user);

        Livewire::test('pages::mod.create')
            ->set('honeypotData.nameFieldName', 'name')
            ->set('honeypotData.validFromFieldName', 'valid_from')
            ->set('honeypotData.encryptedValidFrom', encrypt(now()->timestamp))
            ->set('name', 'No Thumbnail Mod')
            ->set('teaser', 'Test teaser')
            ->set('description', 'Test description')
            ->set('license', (string) $license->id)
            ->set('category', (string) $category->id)
            ->set('sourceCodeLinks.0.url', 'https://github.com/test/repo')
            ->set('sourceCodeLinks.0.label', '')
            ->set('containsAds', false)
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect();

        Queue::assertNotPushed(GenerateThumbnailVariants::class);
    });
});

describe('Invite collaborators', function (): void {
    beforeEach(function (): void {
        config()->set('honeypot.enabled', false);
        Notification::fake();
    });

    it('sends maintainer invites instead of attaching authors on create', function (): void {
        $owner = User::factory()->withMfa()->create();
        $invitee = User::factory()->create();

        Livewire::actingAs($owner)
            ->test('pages::mod.create')
            ->fill([
                'name' => 'Invite Mod',
                'teaser' => 'A teaser',
                'description' => 'A description',
                'license' => (string) License::factory()->create()->id,
                'category' => (string) ModCategory::factory()->create()->id,
                'sourceCodeLinks.0.url' => 'https://github.com/example/repo',
                'sourceCodeLinks.0.label' => '',
            ])
            ->set('authorIds', [$invitee->id])
            ->call('save')
            ->assertHasNoErrors();

        $mod = Mod::query()->where('name', 'Invite Mod')->firstOrFail();
        $invitation = CollaboratorInvitation::query()->where('user_id', $invitee->id)->sole();

        expect($mod->memberships()->count())->toBe(0)
            ->and($invitation->authorable_id)->toBe($mod->id)
            ->and($invitation->invited_by_id)->toBe($owner->id)
            ->and($invitation->permissions->all())->toBe(CollaboratorPermission::maintainerPreset($mod));

        Notification::assertSentTo($invitee, CollaboratorInvitationNotification::class);
    });
});

it('refuses the create pages with the block message', function (string $route): void {
    $user = User::factory()->withMfa()->create();
    PublishingBlock::factory()->create(['user_id' => $user->id]);

    $this->actingAs($user)->get(route($route))
        ->assertForbidden()
        ->assertSee("You're blocked from mods. Your Moderator chat has the details.");
})->with(['mod.guidelines', 'mod.create']);
