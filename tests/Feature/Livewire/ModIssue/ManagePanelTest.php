<?php

declare(strict_types=1);

use App\Enums\CollaboratorPermission;
use App\Enums\ModIssueEventType;
use App\Enums\ModIssueStatus;
use App\Enums\ModIssueType;
use App\Models\ModIssue;
use App\Models\ModVersionBuild;
use App\Models\SptVersion;
use App\Models\User;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

beforeEach(function (): void {
    Queue::fake();
    Notification::fake();
    $this->withoutDefer();

    $this->mod = modWithIssues();
    $this->owner = $this->mod->owner;
    $this->issue = ModIssue::factory()->for($this->mod)->create();
});

it('refuses anyone but managers and staff', function (): void {
    Livewire::actingAs(User::factory()->create())
        ->test('mod-issue.manage-panel', ['issueId' => $this->issue->id])
        ->assertForbidden();
});

it('moves the issue along and tells the page', function (): void {
    Livewire::actingAs($this->owner)
        ->test('mod-issue.manage-panel', ['issueId' => $this->issue->id])
        ->set('status', ModIssueStatus::InProgress->value)
        ->call('saveStatus')
        ->assertHasNoErrors()
        ->assertDispatched('mod-issue-updated');

    expect($this->issue->fresh()?->status)->toBe(ModIssueStatus::InProgress);
});

it('asks which issue a duplicate duplicates', function (): void {
    Livewire::actingAs($this->owner)
        ->test('mod-issue.manage-panel', ['issueId' => $this->issue->id])
        ->set('status', ModIssueStatus::Duplicate->value)
        ->call('saveStatus')
        ->assertHasErrors('duplicateOfId');
});

it('saves a normalized fixed version and rejects nonsense', function (): void {
    Livewire::actingAs($this->owner)
        ->test('mod-issue.manage-panel', ['issueId' => $this->issue->id])
        ->set('fixedVersion', 'v2.0.0')
        ->call('saveDetails')
        ->assertHasNoErrors()
        ->assertSet('fixedVersion', '2.0.0')
        ->set('fixedVersion', 'next week')
        ->call('saveDetails')
        ->assertHasErrors('fixedVersion');
});

it('pre-fills the SPT line from the affected build', function (): void {
    $build = ModVersionBuild::factory()->for($this->mod->versions()->firstOrFail(), 'modVersion')->create(['spt_version_constraint' => '~4.1.0']);
    $build->sptVersions()->sync([SptVersion::factory()->create(['version' => '4.1.2'])->id]);
    SptVersion::factory()->create(['version' => '3.11.4']);
    $this->issue->update(['affected_mod_version_build_id' => $build->id]);

    $panel = Livewire::actingAs($this->owner)
        ->test('mod-issue.manage-panel', ['issueId' => $this->issue->id])
        ->assertSet('fixedSptLine', 4);

    expect($panel->instance()->sptLines)->toBe([4 => 'SPT 4.x', 3 => 'SPT 3.x']);

    $panel->set('fixedVersion', '1.0.1')
        ->set('fixedSptLine', 3)
        ->call('saveDetails')
        ->assertHasNoErrors()
        ->assertSet('fixedSptLine', 3);

    expect($this->issue->fresh()?->fixed_spt_line)->toBe(3);
});

it('keeps a cleared SPT line cleared', function (): void {
    $build = ModVersionBuild::factory()->for($this->mod->versions()->firstOrFail(), 'modVersion')->create(['spt_version_constraint' => '~3.11.0']);
    $build->sptVersions()->sync([SptVersion::factory()->create(['version' => '3.11.4'])->id]);
    $notifiedAt = now()->startOfSecond();
    $this->issue->update([
        'affected_mod_version_build_id' => $build->id,
        'fixed_version' => '1.0.1',
        'fixed_spt_line' => null,
        'fix_notified_at' => $notifiedAt,
    ]);

    Livewire::actingAs($this->owner)
        ->test('mod-issue.manage-panel', ['issueId' => $this->issue->id])
        ->assertSet('fixedSptLine', null)
        ->set('type', ModIssueType::Feature->value)
        ->call('saveDetails')
        ->assertHasNoErrors();

    $issue = $this->issue->fresh();

    expect($issue->fixed_spt_line)->toBeNull()
        ->and($issue->fix_notified_at?->equalTo($notifiedAt))->toBeTrue()
        ->and($issue->events()->where('type', ModIssueEventType::FixedSptLineChanged)->exists())->toBeFalse();
});

it('keeps an issue own type in the dropdown after the owner switches that type off', function (): void {
    $this->issue->update(['type' => ModIssueType::Question]);
    $this->mod->update(['disabled_issue_types' => [ModIssueType::Question->value]]);

    Livewire::actingAs($this->owner)
        ->test('mod-issue.manage-panel', ['issueId' => $this->issue->id])
        ->assertSee('Question')
        ->assertSee('Bug');
});

it('locks and deletes, and lets staff restore', function (): void {
    $panel = Livewire::actingAs($this->owner)->test('mod-issue.manage-panel', ['issueId' => $this->issue->id]);

    $panel->call('toggleLock');

    expect($this->issue->fresh()?->isLocked())->toBeTrue();

    $panel->call('deleteIssue');
    expect($this->issue->fresh()?->trashed())->toBeTrue();

    Livewire::actingAs(User::factory()->moderator()->create())
        ->test('mod-issue.manage-panel', ['issueId' => $this->issue->id])
        ->call('restoreIssue');

    expect($this->issue->fresh()?->trashed())->toBeFalse();
});

it('gates lock and delete buttons separately in the issue manage panel', function (): void {
    $triager = User::factory()->create();
    $this->mod->addCollaborator($triager, [CollaboratorPermission::TriageIssues]);

    Livewire::actingAs($triager)
        ->test('mod-issue.manage-panel', ['issueId' => $this->issue->id])
        ->assertSeeHtml('data-test="issue-status-select"')
        ->assertDontSeeHtml('data-test="issue-lock-toggle"')
        ->assertDontSeeHtml('data-test="issue-delete"')
        ->call('toggleLock')
        ->assertForbidden();

    expect($this->issue->fresh()?->isLocked())->toBeFalse();
});

it('lets a member holding only Lock issues lock without triaging', function (): void {
    $locker = User::factory()->create();
    $this->mod->addCollaborator($locker, [CollaboratorPermission::LockIssues]);

    $panel = Livewire::actingAs($locker)
        ->test('mod-issue.manage-panel', ['issueId' => $this->issue->id])
        ->assertSeeHtml('data-test="issue-lock-toggle"')
        ->assertDontSeeHtml('data-test="issue-status-select"')
        ->assertDontSeeHtml('data-test="issue-delete"');

    $panel->call('toggleLock');

    expect($this->issue->fresh()?->isLocked())->toBeTrue();

    $panel->set('status', ModIssueStatus::InProgress->value)
        ->call('saveStatus')
        ->assertForbidden();
});

it('shows a BanFromIssues-only member just the Ban reporter control', function (): void {
    $banner = User::factory()->create();
    $this->mod->addCollaborator($banner, [CollaboratorPermission::BanFromIssues]);

    Livewire::actingAs($banner)
        ->test('mod-issue.manage-panel', ['issueId' => $this->issue->id])
        ->assertOk()
        ->assertSeeHtml('data-test="issue-ban-reporter"')
        ->assertDontSeeHtml('data-test="issue-status-select"')
        ->assertDontSeeHtml('data-test="issue-lock-toggle"')
        ->assertDontSeeHtml('data-test="issue-delete"')
        ->assertDontSeeHtml('data-test="issue-manage-nothing"');
});

it('tells a BanFromIssues-only member when the reporter cannot be banned', function (): void {
    $banner = User::factory()->create();
    $reporter = User::factory()->create();
    $this->mod->addCollaborator($banner, [CollaboratorPermission::BanFromIssues]);
    $this->mod->addCollaborator($reporter, [CollaboratorPermission::PinComments]);

    $issue = ModIssue::factory()->for($this->mod)->for($reporter)->create();

    Livewire::actingAs($banner)
        ->test('mod-issue.manage-panel', ['issueId' => $issue->id])
        ->assertOk()
        ->assertSeeHtml('data-test="issue-manage-nothing"')
        ->assertDontSeeHtml('data-test="issue-ban-reporter"');
});
