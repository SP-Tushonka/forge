<?php

declare(strict_types=1);

use App\Enums\ReportNoteKind;
use App\Enums\ReportReason;
use App\Enums\ReportStatus;
use App\Enums\TrackingEventType;
use App\Models\Addon;
use App\Models\Comment;
use App\Models\Mod;
use App\Models\ModList;
use App\Models\Report;
use App\Models\TrackingEvent;
use App\Models\User;
use App\Services\ReportActionService;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->adminUser = User::factory()->admin()->create();

    $this->regularUser = User::factory()->create();
});

it('requires moderator or admin access', function (): void {
    $this->actingAs($this->regularUser);

    Livewire::test('pages::admin.report-centre')
        ->assertStatus(403);
});

it('displays reports with user avatars', function (): void {
    $reporter = User::factory()->create([
        'name' => 'Test Reporter',
        'profile_photo_path' => 'avatars/test.jpg',
    ]);

    $reportedMod = Mod::factory()->create(['name' => 'Test Mod']);

    $report = Report::factory()->create([
        'reporter_id' => $reporter->id,
        'reportable_type' => Mod::class,
        'reportable_id' => $reportedMod->id,
        'reason' => ReportReason::SPAM,
        'status' => ReportStatus::PENDING,
    ]);

    $this->actingAs($this->adminUser);

    Livewire::test('pages::admin.report-centre')
        ->assertSee('Test Reporter')
        ->assertSee('reports')
        ->assertSee('Spam')
        ->assertSee('Test Mod');
});

it('shows deleted content message when reportable is null', function (): void {
    $reporter = User::factory()->create();
    $mod = Mod::factory()->create();

    // Create a report for the mod
    $report = Report::factory()->create([
        'reporter_id' => $reporter->id,
        'reportable_type' => Mod::class,
        'reportable_id' => $mod->id,
        'reason' => ReportReason::SPAM,
    ]);

    // Delete the mod to simulate deleted content
    $mod->delete();

    $this->actingAs($this->adminUser);

    Livewire::test('pages::admin.report-centre')
        ->assertSee('Content has been deleted');
});

it('displays mod content preview correctly', function (): void {
    $reporter = User::factory()->create();
    $mod = Mod::factory()->create([
        'name' => 'Awesome Mod',
        'teaser' => 'This is a really long teaser that should be truncated when displayed in the report center preview because it exceeds the character limit',
    ]);

    Report::factory()->create([
        'reporter_id' => $reporter->id,
        'reportable_type' => Mod::class,
        'reportable_id' => $mod->id,
        'reason' => ReportReason::COPYRIGHT_VIOLATION,
    ]);

    $this->actingAs($this->adminUser);

    Livewire::test('pages::admin.report-centre')
        ->assertSee('Awesome Mod')
        ->assertSee('Mod') // Content type label
        ->assertSee('This is a really long teaser that should be truncated');
});

it('displays user content preview correctly', function (): void {
    $reporter = User::factory()->create();
    $reportedUser = User::factory()->create([
        'name' => 'Reported User',
        'about' => 'This user has a long about section that should be properly truncated in the preview',
    ]);

    Report::factory()->create([
        'reporter_id' => $reporter->id,
        'reportable_type' => User::class,
        'reportable_id' => $reportedUser->id,
        'reason' => ReportReason::HARASSMENT,
    ]);

    $this->actingAs($this->adminUser);

    Livewire::test('pages::admin.report-centre')
        ->assertSee('Reported User')
        ->assertSee('User') // Content type label
        ->assertSee('This user has a long about section');
});

it('displays comment content preview correctly', function (): void {
    $reporter = User::factory()->create();
    $commentAuthor = User::factory()->create(['name' => 'Comment Author']);
    $mod = Mod::factory()->create();

    $comment = Comment::factory()->create([
        'user_id' => $commentAuthor->id,
        'commentable_type' => Mod::class,
        'commentable_id' => $mod->id,
        'body' => 'This is a long comment that contains HTML <strong>tags</strong> and should be properly truncated and stripped in the preview',
    ]);

    Report::factory()->create([
        'reporter_id' => $reporter->id,
        'reportable_type' => Comment::class,
        'reportable_id' => $comment->id,
        'reason' => ReportReason::SPAM,
    ]);

    $this->actingAs($this->adminUser);

    Livewire::test('pages::admin.report-centre')
        ->assertSee('Comment Author')
        ->assertSee('Comment') // Content type label
        ->assertSee('This is a long comment that contains HTML tags');
});

it('can unresolve a resolved report as admin', function (): void {
    $reporter = User::factory()->create();
    $mod = Mod::factory()->create();

    $report = Report::factory()->create([
        'reporter_id' => $reporter->id,
        'reportable_type' => Mod::class,
        'reportable_id' => $mod->id,
        'status' => ReportStatus::RESOLVED,
    ]);

    $this->actingAs($this->adminUser);

    Livewire::test('pages::admin.report-centre')
        ->set('filterUnresolved', false)
        ->call('markAsUnresolved', $report->id);

    expect($report->fresh()->status)->toBe(ReportStatus::PENDING);
});

it('can unresolve a dismissed report as admin', function (): void {
    $reporter = User::factory()->create();
    $mod = Mod::factory()->create();

    $report = Report::factory()->create([
        'reporter_id' => $reporter->id,
        'reportable_type' => Mod::class,
        'reportable_id' => $mod->id,
        'status' => ReportStatus::DISMISSED,
    ]);

    $this->actingAs($this->adminUser);

    Livewire::test('pages::admin.report-centre')
        ->set('filterUnresolved', false)
        ->call('markAsUnresolved', $report->id);

    expect($report->fresh()->status)->toBe(ReportStatus::PENDING);
});

it('cannot unresolve a report as moderator', function (): void {
    $moderator = User::factory()->moderator()->create();
    $reporter = User::factory()->create();
    $mod = Mod::factory()->create();

    $report = Report::factory()->create([
        'reporter_id' => $reporter->id,
        'reportable_type' => Mod::class,
        'reportable_id' => $mod->id,
        'status' => ReportStatus::RESOLVED,
    ]);

    $this->actingAs($moderator);

    Livewire::test('pages::admin.report-centre')
        ->set('filterUnresolved', false)
        ->call('markAsUnresolved', $report->id)
        ->assertForbidden();
});

it('can delete reports as admin', function (): void {
    $reporter = User::factory()->create();
    $mod = Mod::factory()->create();

    $report = Report::factory()->create([
        'reporter_id' => $reporter->id,
        'reportable_type' => Mod::class,
        'reportable_id' => $mod->id,
    ]);

    $this->actingAs($this->adminUser);

    Livewire::test('pages::admin.report-centre')
        ->call('deleteReport', $report->id);

    expect(Report::query()->find($report->id))->toBeNull();
});

it('displays pending reports count in badge', function (): void {
    $reporter = User::factory()->create();

    // Create 3 pending reports and 2 resolved reports
    $pendingMods = Mod::factory()->count(3)->create();
    $resolvedMods = Mod::factory()->count(2)->create();

    foreach ($pendingMods as $mod) {
        Report::factory()->create([
            'reporter_id' => $reporter->id,
            'reportable_type' => Mod::class,
            'reportable_id' => $mod->id,
            'status' => ReportStatus::PENDING,
        ]);
    }

    foreach ($resolvedMods as $mod) {
        Report::factory()->create([
            'reporter_id' => $reporter->id,
            'reportable_type' => Mod::class,
            'reportable_id' => $mod->id,
            'status' => ReportStatus::RESOLVED,
        ]);
    }

    $this->actingAs($this->adminUser);

    $component = Livewire::test('pages::admin.report-centre');

    // Check for pending reports count - normalize whitespace
    $html = preg_replace('/\s+/', ' ', $component->html());
    expect($html)->toContain('3 Pending Reports'); // Only pending count, not total
});

it('displays singular pending report text correctly', function (): void {
    $reporter = User::factory()->create();
    $mod = Mod::factory()->create();

    Report::factory()->create([
        'reporter_id' => $reporter->id,
        'reportable_type' => Mod::class,
        'reportable_id' => $mod->id,
        'status' => ReportStatus::PENDING,
    ]);

    $this->actingAs($this->adminUser);

    $component = Livewire::test('pages::admin.report-centre');

    // Check for singular pending report - normalize whitespace
    $html = preg_replace('/\s+/', ' ', $component->html());
    expect($html)->toContain('1 Pending Report'); // Singular form
});

it('displays no pending reports message', function (): void {
    $reporter = User::factory()->create();
    $mod = Mod::factory()->create();

    // Create only resolved reports
    Report::factory()->create([
        'reporter_id' => $reporter->id,
        'reportable_type' => Mod::class,
        'reportable_id' => $mod->id,
        'status' => ReportStatus::RESOLVED,
    ]);

    $this->actingAs($this->adminUser);

    Livewire::test('pages::admin.report-centre')
        ->assertSee('No Pending Reports');
});

it('paginates reports beyond the first page', function (): void {
    $reporter = User::factory()->create();

    // Distinct mods avoid the reporter/reportable unique constraint
    foreach (Mod::factory()->count(11)->create() as $mod) {
        Report::factory()->create([
            'reporter_id' => $reporter->id,
            'reportable_type' => Mod::class,
            'reportable_id' => $mod->id,
            'status' => ReportStatus::PENDING,
        ]);
    }

    $this->actingAs($this->adminUser);

    $component = Livewire::test('pages::admin.report-centre')
        ->assertSeeHtml("nextPage('reports-page')");

    expect($component->get('reports')->count())->toBe(10);

    $component->call('gotoPage', 2, 'reports-page');

    expect($component->get('reports')->count())->toBe(1);
});

it('can pick up a report', function (): void {
    $reporter = User::factory()->create();
    $mod = Mod::factory()->create();

    $report = Report::factory()->create([
        'reporter_id' => $reporter->id,
        'reportable_type' => Mod::class,
        'reportable_id' => $mod->id,
        'status' => ReportStatus::PENDING,
    ]);

    $this->actingAs($this->adminUser);

    Livewire::test('pages::admin.report-centre')
        ->call('pickUp', $report->id);

    expect($report->fresh()->assignee_id)->toBe($this->adminUser->id);
});

it('can release a picked up report', function (): void {
    $reporter = User::factory()->create();
    $mod = Mod::factory()->create();

    $report = Report::factory()->create([
        'reporter_id' => $reporter->id,
        'reportable_type' => Mod::class,
        'reportable_id' => $mod->id,
        'status' => ReportStatus::PENDING,
        'assignee_id' => $this->adminUser->id,
    ]);

    $this->actingAs($this->adminUser);

    Livewire::test('pages::admin.report-centre')
        ->call('release', $report->id);

    expect($report->fresh()->assignee_id)->toBeNull();
});

it('displays assigned moderator on report', function (): void {
    $reporter = User::factory()->create();
    $mod = Mod::factory()->create();
    $assignee = User::factory()->create(['name' => 'Assigned Moderator']);

    Report::factory()->create([
        'reporter_id' => $reporter->id,
        'reportable_type' => Mod::class,
        'reportable_id' => $mod->id,
        'status' => ReportStatus::PENDING,
        'assignee_id' => $assignee->id,
    ]);

    $this->actingAs($this->adminUser);

    Livewire::test('pages::admin.report-centre')
        ->assertSee('Assigned Moderator');
});

it('can open action modal', function (): void {
    $reporter = User::factory()->create();
    $mod = Mod::factory()->create();

    $report = Report::factory()->create([
        'reporter_id' => $reporter->id,
        'reportable_type' => Mod::class,
        'reportable_id' => $mod->id,
        'status' => ReportStatus::PENDING,
    ]);

    $this->actingAs($this->adminUser);

    Livewire::test('pages::admin.report-centre')
        ->call('openActionModal', $report->id, 'disable_mod')
        ->set('actionNote', 'Reported content')
        ->assertSet('activeReportId', $report->id)
        ->assertSet('selectedAction', 'disable_mod')
        ->assertSet('showActionModal', true);
});

it('can open link existing action modal', function (): void {
    $reporter = User::factory()->create();
    $mod = Mod::factory()->create();

    $report = Report::factory()->create([
        'reporter_id' => $reporter->id,
        'reportable_type' => Mod::class,
        'reportable_id' => $mod->id,
        'status' => ReportStatus::PENDING,
    ]);

    $this->actingAs($this->adminUser);

    Livewire::test('pages::admin.report-centre')
        ->call('openLinkActionModal', $report->id)
        ->assertSet('activeReportId', $report->id)
        ->assertSet('showLinkActionModal', true);
});

it('renders without error when mod owner is deleted', function (): void {
    $reporter = User::factory()->create();
    $owner = User::factory()->create();
    $mod = Mod::factory()->create(['owner_id' => $owner->id]);

    $report = Report::factory()->create([
        'reporter_id' => $reporter->id,
        'reportable_type' => Mod::class,
        'reportable_id' => $mod->id,
        'status' => ReportStatus::PENDING,
        'assignee_id' => $this->adminUser->id,
    ]);

    // Delete the owner to simulate a deleted user
    $owner->forceDelete();

    $this->actingAs($this->adminUser);

    // The component should render without throwing "Call to member function isBanned() on null"
    Livewire::test('pages::admin.report-centre')
        ->assertSuccessful()
        ->assertSee($mod->name);
});

it('renders without error when addon owner is deleted', function (): void {
    $reporter = User::factory()->create();
    $owner = User::factory()->create();
    $mod = Mod::factory()->create();
    $addon = Addon::factory()->create([
        'owner_id' => $owner->id,
        'mod_id' => $mod->id,
    ]);

    $report = Report::factory()->create([
        'reporter_id' => $reporter->id,
        'reportable_type' => Addon::class,
        'reportable_id' => $addon->id,
        'status' => ReportStatus::PENDING,
        'assignee_id' => $this->adminUser->id,
    ]);

    // Delete the owner to simulate a deleted user
    $owner->forceDelete();

    $this->actingAs($this->adminUser);

    // The component should render without throwing "Call to member function isBanned() on null"
    Livewire::test('pages::admin.report-centre')
        ->assertSuccessful()
        ->assertSee($addon->name);
});

describe('Mod List reports', function (): void {
    it('displays mod list content preview correctly', function (): void {
        $reporter = User::factory()->create();
        $modList = ModList::factory()->public()->create([
            'title' => 'Curated Essentials',
            'description' => 'A handpicked collection of must-have mods for every playthrough.',
        ]);

        Report::factory()->create([
            'reporter_id' => $reporter->id,
            'reportable_type' => ModList::class,
            'reportable_id' => $modList->id,
            'reason' => ReportReason::SPAM,
        ]);

        $this->actingAs($this->adminUser);

        Livewire::test('pages::admin.report-centre')
            ->assertSee('Curated Essentials')
            ->assertSee('Mod List')
            ->assertSee('A handpicked collection of must-have mods');
    });

    it('can mark a mod list report as resolved', function (): void {
        $reporter = User::factory()->create();
        $modList = ModList::factory()->public()->create();

        $report = Report::factory()->create([
            'reporter_id' => $reporter->id,
            'reportable_type' => ModList::class,
            'reportable_id' => $modList->id,
            'status' => ReportStatus::PENDING,
        ]);

        $this->actingAs($this->adminUser);

        submitReportNote($report, 'resolved', 'Spam list, removed it.');

        expect($report->fresh()->status)->toBe(ReportStatus::RESOLVED);
    });

    it('can ban the mod list owner from a report', function (): void {
        $reporter = User::factory()->create();
        $owner = User::factory()->create();
        $modList = ModList::factory()->public()->create(['owner_id' => $owner->id]);

        $report = Report::factory()->create([
            'reporter_id' => $reporter->id,
            'reportable_type' => ModList::class,
            'reportable_id' => $modList->id,
            'status' => ReportStatus::PENDING,
            'assignee_id' => $this->adminUser->id,
        ]);

        $this->actingAs($this->adminUser);

        Livewire::test('pages::admin.report-centre')
            ->call('openActionModal', $report->id, 'ban_user')
            ->set('actionNote', 'Reported content')
            ->set('banDuration', '24_hours')
            ->set('resolveAfterAction', true)
            ->call('executeAction');

        expect($owner->fresh()->isBanned())->toBeTrue()
            ->and($report->fresh()->status)->toBe(ReportStatus::RESOLVED);
    });

    it('can disable a mod list from a report', function (): void {
        $reporter = User::factory()->create();
        $modList = ModList::factory()->public()->create();

        $report = Report::factory()->create([
            'reporter_id' => $reporter->id,
            'reportable_type' => ModList::class,
            'reportable_id' => $modList->id,
            'status' => ReportStatus::PENDING,
            'assignee_id' => $this->adminUser->id,
        ]);

        $this->actingAs($this->adminUser);

        Livewire::test('pages::admin.report-centre')
            ->call('openActionModal', $report->id, 'disable_mod_list')
            ->set('actionNote', 'Reported content')
            ->set('actionUserMessage', 'Please rename your list.')
            ->set('resolveAfterAction', true)
            ->call('executeAction');

        expect($modList->fresh()->disabled)->toBeTrue()
            ->and($report->fresh()->status)->toBe(ReportStatus::RESOLVED)
            ->and(TrackingEvent::query()->where('event_name', TrackingEventType::MOD_LIST_DISABLE->value)->exists())->toBeTrue();
    });

    it('can enable a disabled mod list from a report', function (): void {
        $reporter = User::factory()->create();
        $modList = ModList::factory()->public()->disabled()->create();

        $report = Report::factory()->create([
            'reporter_id' => $reporter->id,
            'reportable_type' => ModList::class,
            'reportable_id' => $modList->id,
            'status' => ReportStatus::PENDING,
            'assignee_id' => $this->adminUser->id,
        ]);

        $this->actingAs($this->adminUser);

        Livewire::test('pages::admin.report-centre')
            ->call('openActionModal', $report->id, 'enable_mod_list')
            ->set('actionNote', 'Reported content')
            ->set('actionUserMessage', 'Your list is visible again.')
            ->call('executeAction');

        expect($modList->fresh()->disabled)->toBeFalse()
            ->and(TrackingEvent::query()->where('event_name', TrackingEventType::MOD_LIST_ENABLE->value)->exists())->toBeTrue();
    });

    it('can hard delete a mod list from a report and the report stays resolvable', function (): void {
        $reporter = User::factory()->create();
        $modList = ModList::factory()->public()->create(['title' => 'Deletable List']);

        $report = Report::factory()->create([
            'reporter_id' => $reporter->id,
            'reportable_type' => ModList::class,
            'reportable_id' => $modList->id,
            'status' => ReportStatus::PENDING,
            'assignee_id' => $this->adminUser->id,
        ]);

        $this->actingAs($this->adminUser);

        Livewire::test('pages::admin.report-centre')
            ->call('openActionModal', $report->id, 'delete_mod_list')
            ->set('actionNote', 'Reported content')
            ->set('actionUserMessage', 'Your list was removed.')
            ->call('executeAction');

        expect(ModList::query()->find($modList->id))->toBeNull()
            ->and(TrackingEvent::query()->where('event_name', TrackingEventType::MOD_LIST_DELETE->value)->exists())->toBeTrue();

        // The report remains intact and can still be resolved after its content is gone.
        $report->refresh();
        expect($report->actions()->count())->toBe(1);

        Livewire::test('pages::admin.report-centre')
            ->assertSuccessful()
            ->assertSee('Content has been deleted')
            ->call('openNoteModal', $report->id, 'resolved')
            ->set('noteBody', 'List removed.')
            ->call('saveNote');

        expect($report->fresh()->status)->toBe(ReportStatus::RESOLVED);
    });

    it('does not offer a delete action for a reported default Favourites list', function (): void {
        $reporter = User::factory()->create();
        $owner = User::factory()->create();
        $favourites = $owner->favouritesList;

        $report = Report::factory()->create([
            'reporter_id' => $reporter->id,
            'reportable_type' => ModList::class,
            'reportable_id' => $favourites->id,
            'status' => ReportStatus::PENDING,
            'assignee_id' => $this->adminUser->id,
        ]);

        $this->actingAs($this->adminUser);

        Livewire::test('pages::admin.report-centre')
            ->assertSuccessful()
            ->assertDontSee('Delete List');

        // Even if the action is forced, the policy refuses to delete a default list.
        Livewire::test('pages::admin.report-centre')
            ->call('openActionModal', $report->id, 'delete_mod_list')
            ->set('actionNote', 'Reported content')
            ->set('actionUserMessage', 'Your list was removed.')
            ->call('executeAction')
            ->assertForbidden();

        expect(ModList::query()->find($favourites->id))->not->toBeNull();
    });

    it('renders without error when a reported mod list has been deleted', function (): void {
        $reporter = User::factory()->create();
        $modList = ModList::factory()->public()->create(['title' => 'Orphaned List']);

        Report::factory()->create([
            'reporter_id' => $reporter->id,
            'reportable_type' => ModList::class,
            'reportable_id' => $modList->id,
            'status' => ReportStatus::PENDING,
            'assignee_id' => $this->adminUser->id,
        ]);

        // Deleting the list (or its owner, which cascades) leaves the report with a null reportable.
        $modList->delete();

        $this->actingAs($this->adminUser);

        Livewire::test('pages::admin.report-centre')
            ->assertSuccessful()
            ->assertSee('Content has been deleted');
    });
});

it('requires a reason for every report action', function (string $action): void {
    $owner = User::factory()->create();
    $mod = Mod::factory()->create(['owner_id' => $owner->id, 'disabled' => false]);

    $report = Report::factory()->create([
        'reporter_id' => User::factory()->create()->id,
        'reportable_type' => Mod::class,
        'reportable_id' => $mod->id,
        'status' => ReportStatus::PENDING,
        'assignee_id' => $this->adminUser->id,
    ]);

    $this->actingAs($this->adminUser);

    Livewire::test('pages::admin.report-centre')
        ->call('openActionModal', $report->id, $action)
        ->set('actionNote', '   ')
        ->call('executeAction')
        ->assertHasErrors(['actionNote' => 'required']);

    expect($mod->fresh()->disabled)->toBeFalse()
        ->and($owner->fresh()->isBanned())->toBeFalse()
        ->and($report->actions()->count())->toBe(0);
})->with(['ban_user', 'disable_mod']);

function submitReportNote(Report $report, string $kind, string $body): Testable
{
    return Livewire::test('pages::admin.report-centre')
        ->call('openNoteModal', $report->id, $kind)
        ->set('noteBody', $body)
        ->call('saveNote');
}

describe('case timeline', function (): void {
    beforeEach(function (): void {
        $this->report = Report::factory()->create([
            'reportable_type' => Mod::class,
            'reportable_id' => Mod::factory()->create()->id,
            'status' => ReportStatus::PENDING,
            'assignee_id' => $this->adminUser->id,
            'context' => 'Context-xyz',
        ]);

        $this->actingAs($this->adminUser);
    });

    it('adds an update as the moderator holding the report', function (): void {
        submitReportNote($this->report, 'update', 'Contacted the owner.')
            ->assertHasNoErrors()
            ->assertSet('showNoteModal', false);

        $note = $this->report->notes()->sole();

        expect($note->kind)->toBe(ReportNoteKind::UPDATE)
            ->and($note->user_id)->toBe($this->adminUser->id)
            ->and($note->body)->toBe('Contacted the owner.')
            ->and($this->report->fresh()->status)->toBe(ReportStatus::PENDING);
    });

    it('refuses an update from staff not holding the report', function (): void {
        $this->actingAs(User::factory()->moderator()->create());

        submitReportNote($this->report, 'update', 'Not mine.')->assertForbidden();

        expect($this->report->notes()->count())->toBe(0);
    });

    it('closes a report with a note', function (ReportStatus $status): void {
        submitReportNote($this->report, $status->value, 'Checked.')->assertHasNoErrors();

        $note = $this->report->notes()->sole();

        expect($this->report->fresh()->status)->toBe($status)
            ->and($note->kind)->toBe(ReportNoteKind::from($status->value))
            ->and($note->body)->toBe('Checked.');
    })->with([ReportStatus::RESOLVED, ReportStatus::DISMISSED]);

    it('refuses an empty note', function (string $kind, string $body): void {
        submitReportNote($this->report, $kind, $body)->assertHasErrors(['noteBody' => 'required']);

        expect($this->report->notes()->count())->toBe(0)
            ->and($this->report->fresh()->status)->toBe(ReportStatus::PENDING);
    })->with(['update', 'resolved', 'dismissed'])->with(['', "  \n "]);

    it('refuses a note over 1000 characters', function (): void {
        submitReportNote($this->report, 'resolved', str_repeat('a', 1001))->assertHasErrors(['noteBody' => 'max']);

        expect($this->report->fresh()->status)->toBe(ReportStatus::PENDING);
    });

    it('refuses any other kind', function (string $kind): void {
        submitReportNote($this->report, $kind, 'Sneaky.')->assertHasErrors(['noteKind']);

        expect($this->report->notes()->count())->toBe(0)
            ->and($this->report->fresh()->status)->toBe(ReportStatus::PENDING);
    })->with(['pending', 'reopened', 'nonsense']);

    it('leaves alone a report someone else closed meanwhile', function (string $kind): void {
        $component = Livewire::test('pages::admin.report-centre')
            ->call('openNoteModal', $this->report->id, $kind)
            ->set('noteBody', 'Mine');

        $this->actingAs(User::factory()->moderator()->create());
        resolve(ReportActionService::class)->closeReport($this->report, ReportStatus::DISMISSED, 'Theirs');
        $this->actingAs($this->adminUser);

        $component->call('saveNote')->assertSet('showNoteModal', false);

        expect($this->report->notes()->pluck('body')->all())->toBe(['Theirs'])
            ->and($this->report->fresh()->status)->toBe(ReportStatus::DISMISSED);
    })->with(['update', 'resolved']);

    it('records the action reason when resolving after an action', function (): void {
        Livewire::test('pages::admin.report-centre')
            ->call('openActionModal', $this->report->id, 'disable_mod')
            ->set('actionNote', 'Malware found')
            ->set('actionUserMessage', 'Your mod was disabled.')
            ->set('resolveAfterAction', true)
            ->call('executeAction')
            ->assertHasNoErrors();

        $note = $this->report->notes()->sole();

        expect($note->kind)->toBe(ReportNoteKind::RESOLVED)
            ->and($note->body)->toBe('Malware found')
            ->and($note->user_id)->toBe($this->adminUser->id);
    });

    it('adds a single reopened entry on reopen', function (): void {
        resolve(ReportActionService::class)->closeReport($this->report, ReportStatus::RESOLVED, 'Done');

        Livewire::test('pages::admin.report-centre')
            ->set('filterUnresolved', false)
            ->call('markAsUnresolved', $this->report->id)
            ->call('markAsUnresolved', $this->report->id);

        $notes = $this->report->notes()->get();

        expect($notes->pluck('kind')->all())->toBe([ReportNoteKind::RESOLVED, ReportNoteKind::REOPENED])
            ->and($notes->last()->body)->toBeNull()
            ->and($notes->last()->user_id)->toBe($this->adminUser->id)
            ->and($this->report->fresh()->status)->toBe(ReportStatus::PENDING);
    });

    it('keeps every entry across reopen and re-close', function (): void {
        submitReportNote($this->report, 'update', 'First step');
        submitReportNote($this->report, 'resolved', 'Done');
        Livewire::test('pages::admin.report-centre')->set('filterUnresolved', false)->call('markAsUnresolved', $this->report->id);
        submitReportNote($this->report, 'update', 'Second look');
        submitReportNote($this->report, 'dismissed', 'Not actionable after all');

        expect($this->report->notes()->pluck('kind')->all())->toBe([
            ReportNoteKind::UPDATE, ReportNoteKind::RESOLVED, ReportNoteKind::REOPENED, ReportNoteKind::UPDATE, ReportNoteKind::DISMISSED,
        ])->and($this->report->notes()->whereNotNull('body')->pluck('body')->all())->toBe([
            'First step', 'Done', 'Second look', 'Not actionable after all',
        ]);
    });

    it('draws the timeline below the additional context in order', function (): void {
        $name = $this->adminUser->name;
        submitReportNote($this->report, 'update', 'First step');
        submitReportNote($this->report, 'resolved', 'Done');
        Livewire::test('pages::admin.report-centre')->set('filterUnresolved', false)->call('markAsUnresolved', $this->report->id);
        submitReportNote($this->report, 'update', 'Second look');

        Livewire::test('pages::admin.report-centre')
            ->assertSeeInOrder(['Context-xyz', 'First step', "Resolved by {$name}", 'Done', "Reopened by {$name}", 'Second look']);
    });

    it('names a deleted author as a deleted account', function (): void {
        $moderator = User::factory()->moderator()->create();
        $this->report->notes()->create(['user_id' => $moderator->id, 'kind' => ReportNoteKind::UPDATE, 'body' => 'Handing over.']);
        $moderator->forceDelete();

        Livewire::test('pages::admin.report-centre')
            ->assertSee('a deleted account')
            ->assertSee('Handing over.');
    });

    it('shows Add update only to the moderator holding a pending report', function (): void {
        Livewire::test('pages::admin.report-centre')->assertSee('Add update');

        $this->actingAs(User::factory()->moderator()->create());
        Livewire::test('pages::admin.report-centre')->assertDontSee('Add update');

        $this->actingAs($this->adminUser);
        $this->report->update(['status' => ReportStatus::RESOLVED]);
        Livewire::test('pages::admin.report-centre')->set('filterUnresolved', false)->assertDontSee('Add update');
    });

    it('shows the report context only once', function (): void {
        $html = Livewire::test('pages::admin.report-centre')->html();

        expect(mb_substr_count($html, 'Context-xyz'))->toBe(1);
    });
});
