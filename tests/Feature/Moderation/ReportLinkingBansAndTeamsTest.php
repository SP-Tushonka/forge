<?php

declare(strict_types=1);

use App\Enums\CollaboratorPermission as P;
use App\Enums\ReportStatus;
use App\Enums\TrackingEventType;
use App\Models\Collaborator;
use App\Models\Mod;
use App\Models\ModIssueBan;
use App\Models\User;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

beforeEach(function (): void {
    Queue::fake();
    Notification::fake();
    $this->withoutDefer();
});

it('links a staff comment ban and shows no picker to team members', function (): void {
    $mod = Mod::factory()->create();
    $member = User::factory()->create();
    $report = pendingReportOn($mod);
    $props = ['subjectType' => 'mod', 'subjectId' => $mod->id];

    Livewire::actingAs($mod->owner)
        ->test('comments.ban-modal', $props)
        ->dispatch('ban-from-commenting', userId: $member->id)
        ->assertDontSee('Related report (optional)');

    Livewire::actingAs(User::factory()->admin()->create())
        ->test('comments.ban-modal', $props)
        ->dispatch('ban-from-commenting', userId: $member->id)
        ->assertSee('Related report (optional)')
        ->set('reason', 'Trolling')
        ->set('moderationReportId', $report->id)
        ->set('moderationResolveReport', true)
        ->call('ban')
        ->assertHasNoErrors()
        ->assertSet('moderationReportId', null)
        ->assertSet('moderationResolveReport', false);

    expect($report->actions()->sole()->trackingEvent->event_name)->toBe(TrackingEventType::COMMENTING_BAN->value)
        ->and($report->fresh()->status)->toBe(ReportStatus::RESOLVED);
});

it('links a staff issue-ban lift', function (): void {
    $mod = modWithIssues();
    $ban = ModIssueBan::factory()->for($mod)->for(User::factory()->create(), 'user')->create();
    $report = pendingReportOn($mod);

    Livewire::actingAs(User::factory()->admin()->create())
        ->test('mod.issue-bans', ['modId' => $mod->id])
        ->assertSee('Related report (optional)')
        ->set('moderationReportId', $report->id)
        ->set('moderationResolveReport', true)
        ->call('unban', $ban->id)
        ->assertHasErrors(['liftReason' => 'required'])
        ->set('liftReason', 'Appeal accepted')
        ->call('unban', $ban->id)
        ->assertHasNoErrors()
        ->assertSet('moderationReportId', null);

    expect($report->actions()->sole()->trackingEvent->event_name)->toBe(TrackingEventType::ISSUE_UNBAN->value)
        ->and($report->fresh()->status)->toBe(ReportStatus::RESOLVED);
});

describe('collaborator matrix', function (): void {
    beforeEach(function (): void {
        $this->mod = Mod::factory()->create();
        $this->mira = Collaborator::factory()->for($this->mod, 'authorable')->for(User::factory()->create(), 'user')
            ->withPermissions(P::collaboratorPreset())
            ->create();
        $this->lua = Collaborator::factory()->for($this->mod, 'authorable')->for(User::factory()->create(), 'user')
            ->withPermissions(P::maintainerPreset($this->mod))
            ->create();
        $this->report = pendingReportOn($this->mod);
        $this->props = ['subjectType' => 'mod', 'subjectId' => $this->mod->id];
    });

    it('links every entry of a staff matrix save', function (): void {
        Livewire::actingAs(User::factory()->moderator()->create())
            ->test('collaborators.matrix', $this->props)
            ->set('cells.m'.$this->mira->id.'.'.P::ViewStats->value, true)
            ->set('cells.m'.$this->lua->id.'.'.P::ManageVersions->value, false)
            ->set('moderationReason', 'Settling a team dispute')
            ->set('moderationUserMessage', 'Your permissions changed.')
            ->set('moderationReportId', $this->report->id)
            ->set('moderationResolveReport', true)
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('moderationReportId', null);

        expect($this->report->actions()->count())->toBe(2)
            ->and($this->report->fresh()->status)->toBe(ReportStatus::RESOLVED);
    });

    it('warns and links nothing when a team staff member leaves the panel blank', function (): void {
        $staff = User::factory()->moderator()->create();
        Collaborator::factory()->for($this->mod, 'authorable')->for($staff, 'user')
            ->withPermissions([P::ManageCollaborators, P::EditDetails])
            ->create();

        Livewire::actingAs($staff)
            ->test('collaborators.matrix', $this->props)
            ->set('cells.m'.$this->mira->id.'.'.P::EditDetails->value, true)
            ->set('moderationReportId', $this->report->id)
            ->call('save')
            ->assertHasNoErrors()
            ->assertDispatched('toast-show', fn (string $event, array $params): bool => str_contains(
                (string) ($params['slots']['text'] ?? ''),
                'This action was not logged as a moderation action, so it was not linked to the report.',
            ));

        expect($this->mira->fresh()->holds(P::EditDetails))->toBeTrue()
            ->and($this->report->actions()->count())->toBe(0)
            ->and($this->report->fresh()->status)->toBe(ReportStatus::PENDING);
    });
});
